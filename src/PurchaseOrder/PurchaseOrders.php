<?php

declare(strict_types=1);

namespace CraftCms\Commerce\PurchaseOrder;

use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\ProjectConfig\Events\ConfigEvent;
use CraftCms\Cms\ProjectConfig\ProjectConfigHelper;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Str;
use CraftCms\Commerce\Database\Table;
use CraftCms\Commerce\Inventory\Collections\InventoryMovementCollection;
use CraftCms\Commerce\Inventory\Collections\UpdateInventoryLevelCollection;
use CraftCms\Commerce\Inventory\Data\InventoryTransferMovement;
use CraftCms\Commerce\Inventory\Data\UpdateInventoryLevelInTransfer;
use CraftCms\Commerce\Inventory\Enums\InventoryTransactionType;
use CraftCms\Commerce\Inventory\Enums\InventoryUpdateQuantityType;
use CraftCms\Commerce\Inventory\Inventory;
use CraftCms\Commerce\PurchaseOrder\Data\PurchaseOrderDetail;
use CraftCms\Commerce\PurchaseOrder\Elements\PurchaseOrder;
use CraftCms\Commerce\PurchaseOrder\Enums\PurchaseOrderStatusType;
use CraftCms\Commerce\PurchaseOrder\FieldLayoutElements\PurchaseOrderManagementField;
use CraftCms\Commerce\PurchaseOrder\Validation\PurchaseOrderRules;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

use function CraftCms\Cms\t;

#[Singleton]
class PurchaseOrders
{
    public const string CONFIG_FIELDLAYOUT_KEY = 'commerce.purchaseOrders.fieldLayouts';

    /**
     * @throws \Exception
     */
    public function handleChangedFieldLayout(ConfigEvent $event): void
    {
        $data = $event->newValue;

        ProjectConfigHelper::ensureAllFieldsProcessed();

        if (empty($data) || empty(reset($data))) {
            Fields::deleteLayoutsByType(PurchaseOrder::class);
            return;
        }

        $layout = FieldLayout::createFromConfig(reset($data));
        $layout->id = Fields::getLayoutByType(PurchaseOrder::class)->id;
        $layout->type = PurchaseOrder::class;
        $layout->uid = key($data);
        Fields::saveLayout($layout, false);
    }

    public function handleDeletedFieldLayout(): void
    {
        Fields::deleteLayoutsByType(PurchaseOrder::class);
    }

    public function getFieldLayout(): FieldLayout
    {
        $fieldLayout = Fields::getLayoutByType(PurchaseOrder::class);

        if (!$fieldLayout->isFieldIncluded('purchase-order-management')) {
            $layoutTabs = $fieldLayout->getTabs();
            $tabName = t('Manage', category: 'commerce');
            if (Arr::contains($layoutTabs, 'name', $tabName)) {
                $tabName .= ' ' . Str::random(10);
            }

            $contentTab = new FieldLayoutTab();
            $contentTab->setLayout($fieldLayout);
            $contentTab->name = $tabName;
            $contentTab->setElements([
                ['type' => PurchaseOrderManagementField::class],
            ]);

            $layoutTabs[] = $contentTab;
            $fieldLayout->setTabs($layoutTabs);
        }

        return $fieldLayout;
    }

    /**
     * @return PurchaseOrderDetail[]
     */
    public function getPurchaseOrderDetailsByPurchaseOrderId(int $purchaseOrderId): array
    {
        return DB::table(Table::PURCHASEORDERDETAILS)
            ->select([
                'id',
                'purchaseOrderId',
                'inventoryItemId',
                'inventoryItemDescription',
                'supplierSku',
                'quantity',
                'unitCost',
                'quantityAccepted',
                'quantityRejected',
                'uid',
            ])
            ->where('purchaseOrderId', $purchaseOrderId)
            ->orderBy('id')
            ->get()
            ->map(fn($row) => new PurchaseOrderDetail((array)$row))
            ->all();
    }

    /**
     * Sends a draft purchase order: its items become incoming stock at the destination, and it can no
     * longer be edited beyond its delivery details.
     */
    public function markAsOrdered(PurchaseOrder $purchaseOrder): bool
    {
        return DB::transaction(function() use ($purchaseOrder): bool {
            // Order the stored draft, so a copy loaded before another request ordered or edited it can't send
            // stale values. Its outcome is copied back to the given copy.
            $stored = $this->lockAndReload($purchaseOrder);

            if (!$stored->isDraft()) {
                return false;
            }

            $ordered = $this->markLockedAsOrdered($stored);

            if ($stored !== $purchaseOrder) {
                $purchaseOrder->errors()->merge($stored->errors());

                if ($ordered) {
                    $purchaseOrder->setPurchaseOrderStatus($stored->getPurchaseOrderStatus());
                    $purchaseOrder->dateOrdered = $stored->dateOrdered;
                    $purchaseOrder->paymentTerms = $stored->paymentTerms;
                }
            }

            return $ordered;
        });
    }

    private function markLockedAsOrdered(PurchaseOrder $purchaseOrder): bool
    {
        // Checked here rather than in validation, which runs once the status is already ordered
        foreach ($purchaseOrder->getDetails() as $detail) {
            if ($detail->inventoryItemId === null) {
                $purchaseOrder->errors()->add('details', t('“{name}” has been deleted.', ['name' => $detail->inventoryItemDescription], category: 'commerce'));
                return false;
            }
        }

        $purchaseOrder->setPurchaseOrderStatus(PurchaseOrderStatusType::ORDERED);
        $purchaseOrder->dateOrdered = now();
        // The editor shows the supplier's terms when none were entered, so the order is sent with them
        $purchaseOrder->paymentTerms = $purchaseOrder->paymentTerms ?: $purchaseOrder->getSupplier()?->paymentTerms;

        $saved = DB::transaction(function() use ($purchaseOrder): bool {
            // Lock the supplier's row, as deleting it does, so a supplier can't be deleted while its order is sent
            $supplier = $purchaseOrder->supplierId
                ? DB::table(Table::SUPPLIERS)->where('id', $purchaseOrder->supplierId)->lockForUpdate()->first()
                : null;

            if ($supplier !== null && $supplier->dateDeleted !== null) {
                $purchaseOrder->errors()->add('supplierId', t('The supplier has been deleted.', category: 'commerce'));
                return false;
            }

            // Lock the destination's row, as deactivating it does, so it can't be deactivated while incoming stock is added
            $destination = $purchaseOrder->destinationLocationId
                ? DB::table(Table::INVENTORYLOCATIONS)->where('id', $purchaseOrder->destinationLocationId)->lockForUpdate()->first()
                : null;

            if ($destination !== null && $destination->dateDeleted !== null) {
                $purchaseOrder->errors()->add('destinationLocationId', t('The destination has been deactivated.', category: 'commerce'));
                return false;
            }

            // Validate as a complete order whatever scenario the element was last saved in, so a blank draft can't be sent
            $saved = $purchaseOrder->ruleset->withScenario(
                PurchaseOrderRules::SCENARIO_LIVE,
                fn(): bool => $this->saveWorkflowChange($purchaseOrder, true),
            );

            if (!$saved) {
                return false;
            }

            $updates = new UpdateInventoryLevelCollection();

            foreach ($purchaseOrder->getDetails() as $detail) {
                $updates->push(new UpdateInventoryLevelInTransfer([
                    'type' => InventoryTransactionType::INCOMING->value,
                    'updateAction' => InventoryUpdateQuantityType::ADJUST,
                    'inventoryItemId' => $detail->inventoryItemId,
                    'inventoryLocationId' => $purchaseOrder->destinationLocationId,
                    'purchaseOrderId' => $purchaseOrder->id,
                    'quantity' => $detail->quantity,
                    'note' => t('Incoming from Purchase Order ID: {id}', ['id' => $purchaseOrder->id], category: 'commerce'),
                ]));
            }

            app(Inventory::class)->executeUpdateInventoryLevels($updates);

            return true;
        });

        if (!$saved) {
            $purchaseOrder->setPurchaseOrderStatus(PurchaseOrderStatusType::DRAFT);
            $purchaseOrder->dateOrdered = null;
        }

        return $saved;
    }

    /**
     * Receives a delivery against an ordered or partially received purchase order.
     *
     * Accepted quantities move from the destination's incoming stock to its available stock; rejected
     * quantities (damaged or wrong items sent back to the supplier) are removed from incoming stock.
     *
     * Quantities must be whole numbers of zero or more, and rejections can't exceed what's outstanding on each
     * item. Accepting more than is outstanding is only allowed when `$allowSurplus` is true; the surplus goes
     * straight to available stock, since it was never incoming.
     *
     * @param array<string, array{accept?: int|string|null, reject?: int|string|null}> $quantities keyed by detail UID
     * @throws InvalidArgumentException if a quantity is invalid. Nothing is changed.
     */
    public function receive(PurchaseOrder $purchaseOrder, array $quantities, bool $allowSurplus = false): void
    {
        DB::transaction(function() use ($purchaseOrder, $quantities, $allowSurplus): void {
            // Work from the stored order, so a copy loaded before another receipt can't receive the same units again
            $this->receiveLocked($this->lockAndReload($purchaseOrder), $quantities, $allowSurplus);
        });
    }

    /**
     * @param array<string, array{accept?: int|string|null, reject?: int|string|null}> $quantities
     */
    private function receiveLocked(PurchaseOrder $purchaseOrder, array $quantities, bool $allowSurplus): void
    {
        if (!$purchaseOrder->canBeReceived()) {
            throw new InvalidArgumentException(t('Only ordered or partially received purchase orders can be received.', category: 'commerce'));
        }

        $destination = $purchaseOrder->getDestinationLocation();

        if ($destination === null) {
            throw new RuntimeException('The purchase order has no destination location.');
        }

        $details = $purchaseOrder->getDetails();

        // Validate every quantity before changing anything
        $received = [];
        foreach ($details as $detail) {
            $accept = $this->normalizeReceivedQuantity($quantities[$detail->uid]['accept'] ?? null);
            $reject = $this->normalizeReceivedQuantity($quantities[$detail->uid]['reject'] ?? null);

            if ($accept === null || $reject === null) {
                throw new InvalidArgumentException(t('Received quantities must be whole numbers of zero or more.', category: 'commerce'));
            }

            if (($accept > 0 || $reject > 0) && $detail->inventoryItemId === null) {
                throw new InvalidArgumentException(t('Items whose inventory item was deleted can’t be received.', category: 'commerce'));
            }

            $outstanding = $detail->getOutstanding();

            if ($reject > $outstanding) {
                throw new InvalidArgumentException(t('Rejected quantities can’t exceed the quantity outstanding on the purchase order.', category: 'commerce'));
            }

            if (!$allowSurplus && $accept + $reject > $outstanding) {
                throw new InvalidArgumentException(t('Accepting more than the quantity outstanding on the purchase order requires the “Manage inventory stock levels” permission.', category: 'commerce'));
            }

            $fromIncoming = min($accept, $outstanding - $reject);
            $received[$detail->uid] = [$accept, $fromIncoming, $accept - $fromIncoming, $reject];
        }

        $movements = new InventoryMovementCollection();
        $updates = new UpdateInventoryLevelCollection();
        $userId = request()->craftUser()?->getCraftUserId();
        $note = t('Received from Purchase Order ID: {id}', ['id' => $purchaseOrder->id], category: 'commerce');

        foreach ($details as $detail) {
            [$accepted, $fromIncoming, $surplus, $rejected] = $received[$detail->uid];
            $detail->quantityAccepted += $accepted;
            $detail->quantityRejected += $rejected;

            if ($fromIncoming > 0) {
                $movement = new InventoryTransferMovement([
                    'quantity' => $fromIncoming,
                    'purchaseOrderId' => $purchaseOrder->id,
                    'fromInventoryLocation' => $destination,
                    'toInventoryLocation' => $destination,
                    'fromInventoryTransactionType' => InventoryTransactionType::INCOMING,
                    'toInventoryTransactionType' => InventoryTransactionType::AVAILABLE,
                    'userId' => $userId,
                    'note' => $note,
                ]);
                $movement->setInventoryItem($detail->getInventoryItem());
                $movements->push($movement);
            }

            if ($rejected > 0) {
                $updates->push($this->incomingAdjustment($purchaseOrder, $detail, InventoryTransactionType::INCOMING, -$rejected,
                    t('Rejected from Purchase Order ID: {id}', ['id' => $purchaseOrder->id], category: 'commerce')));
            }

            if ($surplus > 0) {
                $updates->push($this->incomingAdjustment($purchaseOrder, $detail, InventoryTransactionType::AVAILABLE, $surplus, $note));
            }
        }

        // The counters were updated on the purchase order's own detail objects, which it saves as they are
        $purchaseOrder->updatePurchaseOrderStatus();

        DB::transaction(function() use ($purchaseOrder, $movements, $updates): void {
            if ($movements->count() && !app(Inventory::class)->executeInventoryMovements($movements)) {
                throw new RuntimeException('The received inventory movements are invalid.');
            }

            app(Inventory::class)->executeUpdateInventoryLevels($updates);

            if (!$this->saveWorkflowChange($purchaseOrder, false)) {
                throw new RuntimeException('The purchase order could not be saved.');
            }
        });
    }

    /**
     * Closes an ordered or partially received purchase order, for when the supplier won't send the rest.
     * Whatever is still outstanding is removed from the destination's incoming stock.
     */
    public function close(PurchaseOrder $purchaseOrder): bool
    {
        return DB::transaction(fn(): bool => $this->closeLocked($this->lockAndReload($purchaseOrder)));
    }

    private function closeLocked(PurchaseOrder $purchaseOrder): bool
    {
        if (!$purchaseOrder->canBeClosed()) {
            return false;
        }

        $updates = new UpdateInventoryLevelCollection();

        foreach ($purchaseOrder->getDetails() as $detail) {
            if ($detail->getOutstanding() > 0 && $detail->inventoryItemId !== null) {
                $updates->push($this->incomingAdjustment($purchaseOrder, $detail, InventoryTransactionType::INCOMING, -$detail->getOutstanding(),
                    t('Cancelled from closed Purchase Order ID: {id}', ['id' => $purchaseOrder->id], category: 'commerce')));
            }
        }

        $purchaseOrder->setPurchaseOrderStatus(PurchaseOrderStatusType::CLOSED);
        $purchaseOrder->dateCompleted = now();

        DB::transaction(function() use ($purchaseOrder, $updates): void {
            app(Inventory::class)->executeUpdateInventoryLevels($updates);

            if (!$this->saveWorkflowChange($purchaseOrder, false)) {
                throw new RuntimeException('The purchase order could not be saved.');
            }
        });

        return true;
    }

    private function incomingAdjustment(PurchaseOrder $purchaseOrder, PurchaseOrderDetail $detail, InventoryTransactionType $type, int $quantity, string $note): UpdateInventoryLevelInTransfer
    {
        return new UpdateInventoryLevelInTransfer([
            'type' => $type->value,
            'updateAction' => InventoryUpdateQuantityType::ADJUST,
            'inventoryItemId' => $detail->inventoryItemId,
            'inventoryLocationId' => $purchaseOrder->destinationLocationId,
            'purchaseOrderId' => $purchaseOrder->id,
            'quantity' => $quantity,
            'note' => $note,
        ]);
    }

    /**
     * Returns a posted quantity as an integer, `0` when it's blank, or `null` when it isn't a whole number of zero or more.
     */
    private function normalizeReceivedQuantity(mixed $quantity): ?int
    {
        if ($quantity === null || $quantity === '') {
            return 0;
        }

        if (!is_int($quantity) && !is_string($quantity)) {
            return null;
        }

        $quantity = filter_var($quantity, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return $quantity === false ? null : $quantity;
    }

    /**
     * Locks the purchase order's stored row until the transaction ends.
     */
    private function lockStoredPurchaseOrder(PurchaseOrder $purchaseOrder): ?object
    {
        if (!$purchaseOrder->id) {
            return null;
        }

        return DB::table(Table::PURCHASEORDERS)->where('id', $purchaseOrder->getCanonicalId())->lockForUpdate()->first();
    }

    /**
     * Locks the purchase order's stored row and loads it again, with its lines, as it is now.
     */
    private function lockAndReload(PurchaseOrder $purchaseOrder): PurchaseOrder
    {
        if ($this->lockStoredPurchaseOrder($purchaseOrder) === null) {
            return $purchaseOrder;
        }

        return PurchaseOrder::find()->id($purchaseOrder->getCanonicalId())->status(null)->one() ?? $purchaseOrder;
    }

    private function saveWorkflowChange(PurchaseOrder $purchaseOrder, bool $runValidation): bool
    {
        $purchaseOrder->savingWorkflowChange = true;

        try {
            return Elements::saveElement($purchaseOrder, $runValidation);
        } finally {
            $purchaseOrder->savingWorkflowChange = false;
        }
    }
}

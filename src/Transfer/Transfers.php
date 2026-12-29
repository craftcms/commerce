<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Transfer;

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
use CraftCms\Commerce\Inventory\Data\UpdateInventoryLevel;
use CraftCms\Commerce\Inventory\Enums\InventoryTransactionType;
use CraftCms\Commerce\Inventory\Enums\InventoryUpdateQuantityType;
use CraftCms\Commerce\Inventory\Inventory;
use CraftCms\Commerce\Transfer\Data\TransferDetail;
use CraftCms\Commerce\Transfer\Elements\Transfer;
use CraftCms\Commerce\Transfer\Enums\TransferStatusType;
use CraftCms\Commerce\Transfer\FieldLayoutElements\TransferManagementField;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

use function CraftCms\Cms\t;

#[Singleton]
class Transfers
{
    public const string CONFIG_FIELDLAYOUT_KEY = 'commerce.transfers.fieldLayouts';

    /**
     * Handle field layout change
     *
     * @throws \Exception
     */
    public function handleChangedFieldLayout(ConfigEvent $event): void
    {
        $data = $event->newValue;

        ProjectConfigHelper::ensureAllFieldsProcessed();

        if (empty($data) || empty(reset($data))) {
            // Delete the field layout
            Fields::deleteLayoutsByType(Transfer::class);
            return;
        }

        // Save the field layout
        $layout = FieldLayout::createFromConfig(reset($data));
        $layout->id = Fields::getLayoutByType(Transfer::class)->id;
        $layout->type = Transfer::class;
        $layout->uid = key($data);
        Fields::saveLayout($layout, false);
    }

    /**
     * Handle field layout being deleted
     */
    public function handleDeletedFieldLayout(): void
    {
        Fields::deleteLayoutsByType(Transfer::class);
    }

    public function getFieldLayout(): FieldLayout
    {
        $fieldLayout = Fields::getLayoutByType(Transfer::class);

        if (!$fieldLayout->isFieldIncluded('transfer-management')) {
            $layoutTabs = $fieldLayout->getTabs();
            $transfersTabName = t('Manage', category: 'commerce');
            if (Arr::contains($layoutTabs, 'name', $transfersTabName)) {
                $transfersTabName .= ' ' . Str::random(10);
            }

            $contentTab = new FieldLayoutTab();
            $contentTab->setLayout($fieldLayout);
            $contentTab->name = $transfersTabName;
            $contentTab->setElements([
                ['type' => TransferManagementField::class],
            ]);

            $layoutTabs[] = $contentTab;
            $fieldLayout->setTabs($layoutTabs);
        }

        return $fieldLayout;
    }

    /**
     * @return TransferDetail[]
     */
    public function getTransferDetailsByTransferId(int $transferId): array
    {
        $results = DB::table(Table::TRANSFERDETAILS)
            ->select([
                'id',
                'transferId',
                'inventoryItemId',
                'inventoryItemDescription',
                'quantity',
                'quantityAccepted',
                'quantityRejected',
                'uid',
            ])
            ->where('transferId', $transferId)
            ->get();

        $transferDetails = [];

        foreach ($results as $result) {
            $transferDetails[] = new TransferDetail((array)$result);
        }

        return $transferDetails;
    }

    /**
     * Marks a draft transfer as pending, which moves its quantities into the destination's incoming stock.
     */
    public function markAsPending(Transfer $transfer): bool
    {
        if (!$transfer->isTransferDraft()) {
            return false;
        }

        $transfer->setTransferStatus(TransferStatusType::PENDING);

        if (!DB::transaction(fn(): bool => Elements::saveElement($transfer))) {
            $transfer->setTransferStatus(TransferStatusType::DRAFT);
            return false;
        }

        return true;
    }

    /**
     * Receives inventory for a pending or partially received transfer.
     *
     * Accepted quantities move from the destination's incoming stock to its available stock; rejected
     * quantities are removed from the destination's incoming stock.
     *
     * Received quantities must be whole numbers of zero or more, and can't exceed the quantity remaining on each
     * item. Accepting more than that is only allowed when `$allowSurplus` is true; the surplus goes straight to
     * the destination's available stock, since it was never incoming.
     *
     * @param array<string, array{accept?: int|string|null, reject?: int|string|null}> $quantities keyed by transfer detail UID
     * @throws InvalidArgumentException if a quantity is invalid. Nothing is changed.
     */
    public function receive(Transfer $transfer, array $quantities, bool $allowSurplus = false): void
    {
        if (!$transfer->canBeReceived()) {
            throw new InvalidArgumentException(t('Only pending or partially received transfers can be received.', category: 'commerce'));
        }

        $destinationLocation = $transfer->getDestinationLocation();

        if ($destinationLocation === null) {
            throw new RuntimeException('The transfer has no destination location.');
        }

        $details = $transfer->getDetails();

        // Validate every quantity before changing anything
        $received = [];
        foreach ($details as $detail) {
            $accept = $this->normalizeReceivedQuantity($quantities[$detail->uid]['accept'] ?? null);
            $reject = $this->normalizeReceivedQuantity($quantities[$detail->uid]['reject'] ?? null);

            if ($accept === null || $reject === null) {
                throw new InvalidArgumentException(t('Received quantities must be whole numbers of zero or more.', category: 'commerce'));
            }

            $remaining = max(0, $detail->quantity - $detail->getReceived());

            if ($reject > $remaining) {
                throw new InvalidArgumentException(t('Rejected quantities can’t exceed the quantity remaining on the transfer.', category: 'commerce'));
            }

            if (!$allowSurplus && $accept + $reject > $remaining) {
                throw new InvalidArgumentException(t('Accepting more than the quantity remaining on the transfer requires the “Manage inventory stock levels” permission.', category: 'commerce'));
            }

            // Accepted units up to what's left come out of incoming stock; any surplus beyond that was never incoming
            $fromIncoming = min($accept, $remaining - $reject);
            $received[$detail->uid] = [$accept, $fromIncoming, $accept - $fromIncoming, $reject];
        }

        $inventoryMovements = new InventoryMovementCollection();
        $inventoryUpdates = new UpdateInventoryLevelCollection();

        foreach ($details as $detail) {
            [$acceptedQuantity, $fromIncoming, $surplus, $rejectedQuantity] = $received[$detail->uid];
            $detail->quantityAccepted += $acceptedQuantity;

            if ($fromIncoming > 0) {
                $inventoryMovement = new InventoryTransferMovement([
                    'quantity' => $fromIncoming,
                    'transferId' => $transfer->id,
                    'fromInventoryLocation' => $destinationLocation,
                    'toInventoryLocation' => $destinationLocation,
                    'fromInventoryTransactionType' => InventoryTransactionType::INCOMING,
                    'toInventoryTransactionType' => InventoryTransactionType::AVAILABLE,
                ]);
                $inventoryMovement->setInventoryItem($detail->getInventoryItem());
                $inventoryMovements->push($inventoryMovement);
            }

            if ($rejectedQuantity > 0) {
                $detail->quantityRejected += $rejectedQuantity;

                $inventoryUpdate = new UpdateInventoryLevel([
                    'type' => InventoryTransactionType::INCOMING->value,
                    'updateAction' => InventoryUpdateQuantityType::ADJUST,
                    'inventoryItemId' => $detail->inventoryItemId,
                    'transferId' => $transfer->id,
                    'quantity' => $rejectedQuantity * -1,
                ]);
                $inventoryUpdate->setInventoryLocation($destinationLocation);
                $inventoryUpdates->push($inventoryUpdate);
            }

            if ($surplus > 0) {
                $inventoryUpdate = new UpdateInventoryLevel([
                    'type' => InventoryTransactionType::AVAILABLE->value,
                    'updateAction' => InventoryUpdateQuantityType::ADJUST,
                    'inventoryItemId' => $detail->inventoryItemId,
                    'transferId' => $transfer->id,
                    'quantity' => $surplus,
                ]);
                $inventoryUpdate->setInventoryLocation($destinationLocation);
                $inventoryUpdates->push($inventoryUpdate);
            }
        }

        $transfer->setDetails($details);

        DB::transaction(function() use ($transfer, $inventoryMovements, $inventoryUpdates): void {
            if ($inventoryMovements->count() && !app(Inventory::class)->executeInventoryMovements($inventoryMovements)) {
                throw new RuntimeException('The received inventory movements are invalid.');
            }

            app(Inventory::class)->executeUpdateInventoryLevels($inventoryUpdates);

            if (!Elements::saveElement($transfer, false)) {
                throw new RuntimeException('The transfer could not be saved.');
            }
        });
    }

    /**
     * Returns a posted received quantity as an integer, `0` when it's blank, or `null` when it isn't a whole number of zero or more.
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
}

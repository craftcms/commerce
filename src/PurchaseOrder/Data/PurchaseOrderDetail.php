<?php

declare(strict_types=1);

namespace CraftCms\Commerce\PurchaseOrder\Data;

use CraftCms\Cms\Component\Component;
use CraftCms\Commerce\Inventory\Data\InventoryItem;
use CraftCms\Commerce\Inventory\Inventory;
use CraftCms\Commerce\PurchaseOrder\Elements\PurchaseOrder;

/**
 * One line of a purchase order: how many of an inventory item were ordered, what each costs, and how many
 * have been accepted into stock or rejected so far.
 */
class PurchaseOrderDetail extends Component
{
    public ?int $id = null;

    public ?int $purchaseOrderId = null;

    public ?int $inventoryItemId = null;

    public string $inventoryItemDescription = '';

    /**
     * The supplier's own code for the item, printed on the order so they can match it to their catalog.
     */
    public ?string $supplierSku = null;

    public int $quantity = 0;

    /**
     * The cost of one unit, in the purchase order's currency.
     */
    public float $unitCost = 0;

    public int $quantityAccepted = 0;

    public int $quantityRejected = 0;

    public ?string $uid = null;

    private ?PurchaseOrder $_purchaseOrder = null;

    /** @var array{int, ?InventoryItem}|null The inventory item loaded for {@see $inventoryItemId} */
    private ?array $_inventoryItem = null;

    public function getReceived(): int
    {
        return $this->quantityAccepted + $this->quantityRejected;
    }

    /**
     * How many units are still expected from the supplier.
     */
    public function getOutstanding(): int
    {
        return max(0, $this->quantity - $this->getReceived());
    }

    public function getLineTotal(): float
    {
        return round($this->quantity * $this->unitCost, 4);
    }

    public function getInventoryItem(): ?InventoryItem
    {
        if ($this->inventoryItemId === null) {
            return null;
        }

        if ($this->_inventoryItem === null || $this->_inventoryItem[0] !== $this->inventoryItemId) {
            $this->_inventoryItem = [$this->inventoryItemId, app(Inventory::class)->getInventoryItemById($this->inventoryItemId)];
        }

        return $this->_inventoryItem[1];
    }

    public function getPurchaseOrder(): ?PurchaseOrder
    {
        if ($this->_purchaseOrder === null && $this->purchaseOrderId) {
            $this->_purchaseOrder = PurchaseOrder::find()->id($this->purchaseOrderId)->status(null)->one();
        }

        return $this->_purchaseOrder;
    }

    public function setPurchaseOrder(PurchaseOrder $purchaseOrder): void
    {
        $this->purchaseOrderId = $purchaseOrder->id;
        $this->_purchaseOrder = $purchaseOrder;
    }

    #[\Override]
    public function getRules(): array
    {
        return [
            'quantity' => ['integer', 'min:1', 'max:999999'],
            'unitCost' => ['numeric', 'min:0', 'max:9999999999'],
            'supplierSku' => ['nullable', 'string', 'max:255'],
        ];
    }
}

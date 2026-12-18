<?php

declare(strict_types=1);

namespace CraftCms\Commerce\PurchaseOrder\Queries;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Commerce\Database\Table;
use CraftCms\Commerce\Inventory\Data\InventoryLocation;
use CraftCms\Commerce\PurchaseOrder\Data\Supplier;
use CraftCms\Commerce\PurchaseOrder\Elements\PurchaseOrder;
use CraftCms\Commerce\PurchaseOrder\Enums\PurchaseOrderStatusType;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Override;

/**
 * @extends ElementQuery<PurchaseOrder>
 */
class PurchaseOrderQuery extends ElementQuery
{
    #[Override]
    protected string $table = Table::PURCHASEORDERS;

    /** @var array<string, int> */
    #[Override]
    protected array $defaultOrderBy = [
        'elements.dateCreated' => SORT_DESC,
        'elements.id' => SORT_DESC,
    ];

    public mixed $purchaseOrderStatus = null;

    public mixed $supplierId = null;

    public mixed $destinationLocation = null;

    public mixed $reference = null;

    /** @param array<string, mixed> $config */
    public function __construct(array $config = [])
    {
        parent::__construct(PurchaseOrder::class, $config);

        $this->query->addSelect([
            'commerce_purchaseorders.reference',
            'commerce_purchaseorders.purchaseOrderStatus',
            'commerce_purchaseorders.supplierId',
            'commerce_purchaseorders.destinationLocationId',
            'commerce_purchaseorders.currency',
            'commerce_purchaseorders.paymentTerms',
            'commerce_purchaseorders.expectedDeliveryDate',
            'commerce_purchaseorders.shippingCarrier',
            'commerce_purchaseorders.trackingNumber',
            'commerce_purchaseorders.supplierNote',
            'commerce_purchaseorders.shippingCost',
            'commerce_purchaseorders.taxTotal',
            'commerce_purchaseorders.dateOrdered',
            'commerce_purchaseorders.dateCompleted',
        ]);

        $this->beforeQuery(static function(self $query) {
            self::applyParam($query, 'commerce_purchaseorders.purchaseOrderStatus', $query->purchaseOrderStatus);
            self::applyParam($query, 'commerce_purchaseorders.supplierId', $query->supplierId);
            self::applyParam($query, 'commerce_purchaseorders.destinationLocationId', $query->destinationLocation);
            self::applyParam($query, 'commerce_purchaseorders.reference', $query->reference);
        });
    }

    /**
     * Narrows the query results based on the purchase orders' statuses.
     */
    public function purchaseOrderStatus(mixed $value): static
    {
        if ($value instanceof PurchaseOrderStatusType) {
            $value = $value->value;
        }

        $this->purchaseOrderStatus = $value;
        return $this;
    }

    /**
     * Narrows the query results based on the purchase orders' supplier.
     */
    public function supplier(mixed $value): static
    {
        if ($value instanceof Supplier) {
            $value = $value->id;
        }

        $this->supplierId = $value;
        return $this;
    }

    public function supplierId(mixed $value): static
    {
        return $this->supplier($value);
    }

    /**
     * Narrows the query results based on the inventory location the purchase orders deliver to.
     */
    public function destinationLocation(mixed $value): static
    {
        if ($value instanceof InventoryLocation) {
            $value = $value->id;
        }

        $this->destinationLocation = $value;
        return $this;
    }

    /**
     * Narrows the query results based on the purchase orders' reference.
     */
    public function reference(mixed $value): static
    {
        $this->reference = $value;
        return $this;
    }

    private static function applyParam(BuilderContract $query, string $column, mixed $value): void
    {
        if ($value === null || $value === '' || $value === []) {
            return;
        }

        $query->whereParam($column, $value);
    }

    /** @param array<string, mixed> $row */
    #[Override]
    public function createElement(array $row): ElementInterface
    {
        if (isset($row['purchaseOrderStatus']) && is_string($row['purchaseOrderStatus'])) {
            $row['purchaseOrderStatus'] = PurchaseOrderStatusType::from($row['purchaseOrderStatus']);
        }

        // The expected delivery is a calendar day stored as midnight UTC, so it stays in UTC
        if (isset($row['expectedDeliveryDate']) && is_string($row['expectedDeliveryDate'])) {
            $row['expectedDeliveryDate'] = new DateTimeImmutable($row['expectedDeliveryDate'], new DateTimeZone('UTC'));
        }

        foreach (['dateOrdered', 'dateCompleted'] as $dateColumn) {
            if (isset($row[$dateColumn]) && is_string($row[$dateColumn])) {
                $row[$dateColumn] = DateTimeHelper::toDateTime($row[$dateColumn]) ?: null;
            }
        }

        foreach (['shippingCost', 'taxTotal'] as $moneyColumn) {
            if (isset($row[$moneyColumn])) {
                $row[$moneyColumn] = (float)$row[$moneyColumn];
            }
        }

        return parent::createElement($row);
    }
}

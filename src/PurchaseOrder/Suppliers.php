<?php

declare(strict_types=1);

namespace CraftCms\Commerce\PurchaseOrder;

use CraftCms\Commerce\Database\Table;
use CraftCms\Commerce\PurchaseOrder\Data\Supplier;
use CraftCms\Commerce\PurchaseOrder\Enums\PurchaseOrderStatusType;
use CraftCms\Commerce\PurchaseOrder\Models\Supplier as SupplierRecord;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

#[Singleton]
class Suppliers
{
    /** @var Collection<int, Supplier>|null */
    private ?Collection $allSuppliers = null;

    /**
     * Returns every supplier, sorted by name.
     *
     * @return Collection<int, Supplier>
     */
    public function getAllSuppliers(bool $withTrashed = false): Collection
    {
        if ($this->allSuppliers === null) {
            $this->allSuppliers = DB::table(Table::SUPPLIERS)
                ->orderBy('name')
                ->get()
                ->map(fn($row) => new Supplier((array)$row));
        }

        if ($withTrashed) {
            return $this->allSuppliers;
        }

        return $this->allSuppliers->filter(fn(Supplier $supplier) => $supplier->dateDeleted === null)->values();
    }

    /**
     * Returns a supplier by its ID, including deleted suppliers so existing purchase orders keep showing theirs.
     */
    public function getSupplierById(int $id): ?Supplier
    {
        return $this->getAllSuppliers(withTrashed: true)->firstWhere('id', $id);
    }

    public function saveSupplier(Supplier $supplier, bool $runValidation = true): bool
    {
        if ($runValidation && !$supplier->validate()) {
            return false;
        }

        $record = $supplier->id ? SupplierRecord::find($supplier->id) : new SupplierRecord();

        if ($record === null) {
            throw new \RuntimeException("No supplier exists with the ID “{$supplier->id}”.");
        }

        $record->name = $supplier->name;
        $record->contactName = $supplier->contactName ?: null;
        $record->email = $supplier->email ?: null;
        $record->phone = $supplier->phone ?: null;
        $record->address = $supplier->address ?: null;
        $record->currency = $supplier->currency ? strtoupper($supplier->currency) : null;
        $record->paymentTerms = $supplier->paymentTerms ?: null;
        $record->shippingCarrier = $supplier->shippingCarrier ?: null;
        $record->leadTimeDays = $supplier->leadTimeDays;
        $record->notes = $supplier->notes ?: null;
        $record->save();

        $supplier->id = $record->id;
        $supplier->uid = $record->uid;
        $this->allSuppliers = null;

        return true;
    }

    /**
     * Soft-deletes a supplier. Suppliers with open purchase orders can't be deleted, since those orders
     * are still waiting on them.
     */
    public function deleteSupplierById(int $id): bool
    {
        $deleted = DB::transaction(function() use ($id): bool {
            // Ordering locks the same row, so an order can't be sent between this check and the delete
            $record = SupplierRecord::lockForUpdate()->find($id);

            if ($record === null || $this->hasOpenPurchaseOrders($id)) {
                return false;
            }

            return (bool)$record->delete();
        });

        if (!$deleted) {
            return false;
        }

        $this->allSuppliers = null;

        return true;
    }

    /**
     * The IDs of suppliers with purchase orders that are still waiting on a delivery, in one query.
     *
     * @return list<int>
     */
    public function getSupplierIdsWithOpenPurchaseOrders(): array
    {
        return DB::table(Table::PURCHASEORDERS)
            ->whereIn('purchaseOrderStatus', [PurchaseOrderStatusType::ORDERED->value, PurchaseOrderStatusType::PARTIAL->value])
            ->whereNotNull('supplierId')
            ->distinct()
            ->pluck('supplierId')
            ->map(fn($id) => (int)$id)
            ->all();
    }

    /**
     * Whether the supplier has purchase orders that are still waiting on a delivery.
     */
    public function hasOpenPurchaseOrders(int $supplierId): bool
    {
        return DB::table(Table::PURCHASEORDERS)
            ->where('supplierId', $supplierId)
            ->whereIn('purchaseOrderStatus', [PurchaseOrderStatusType::ORDERED->value, PurchaseOrderStatusType::PARTIAL->value])
            ->exists();
    }
}

<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Http\Controllers\Concerns;

use CraftCms\Commerce\Store\Data\Store;
use CraftCms\Commerce\Store\Stores;
use CraftCms\Commerce\Support\ObjectState;
use Illuminate\Support\Facades\DB;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * Resolves the store a store-management screen is for, and checks the current user can manage it.
 *
 * Every store-management controller resolves its own `Store` from a `storeHandle` route segment,
 * since there's no route binding for handle-scoped resources, so `resolveStore()` takes the handle
 * per action rather than being injected.
 */
trait HasStoreManagementScreen
{
    protected function resolveStore(?string $storeHandle): Store
    {
        if ($storeHandle === null || !$store = app(Stores::class)->getStoreByHandle($storeHandle)) {
            $store = app(Stores::class)->getPrimaryStore();
        }

        return $store;
    }

    protected function requireStoreAccess(?int $storeId): void
    {
        if (!ObjectState::has($this, 'allowableStoreIds')) {
            ObjectState::set($this, 'allowableStoreIds', app(Stores::class)->getStoresByUserId(currentUser()?->getCraftUserId())->map(fn(Store $s) => $s->id)->all());
        }

        $allowableStoreIds = ObjectState::get($this, 'allowableStoreIds');

        abort_unless($storeId !== null && in_array($storeId, $allowableStoreIds, true), 403, t('You are not permitted to perform this action for this store.', category: 'commerce'));
    }

    /**
     * Returns a 404 unless an existing record belongs to the posted store, so a save can't edit or move another store's record.
     */
    protected function requireRecordInStore(string $table, ?int $id, ?int $storeId): void
    {
        if ($id === null) {
            return;
        }

        $storedStoreId = DB::table($table)->where('id', $id)->value('storeId');
        abort_unless($storedStoreId !== null && (int)$storedStoreId === $storeId, 404);
    }

    /**
     * Requires access to the store a record belongs to, looking it up in every store rather than just the current one.
     *
     * @return bool Whether the record exists.
     */
    protected function requireStoreAccessForRecord(string $table, int $id): bool
    {
        $storeId = DB::table($table)->where('id', $id)->value('storeId');

        if ($storeId === null) {
            return false;
        }

        $this->requireStoreAccess((int)$storeId);

        return true;
    }
}

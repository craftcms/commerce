<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migration;
use CraftCms\Commerce\Database\Table;
use Illuminate\Support\Facades\Schema;

/**
 * Adds an (inventoryItemId, inventoryLocationId) index to inventory transactions, so inventory level queries
 * read only the item's rows instead of intersecting with the whole location's index range.
 *
 * Sites that ran the Commerce 5 migration already have it.
 */
return new class() extends Migration {
    public function up(): void
    {
        if (Schema::hasIndex(Table::INVENTORYTRANSACTIONS, ['inventoryItemId', 'inventoryLocationId'])) {
            return;
        }

        Schema::createIndex(Table::INVENTORYTRANSACTIONS, ['inventoryItemId', 'inventoryLocationId']);
    }
};

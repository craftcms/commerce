<?php

declare(strict_types=1);

use CraftCms\Commerce\Database\Table;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

test('the inventory transactions item and location index migration can run again', function() {
    $columns = ['inventoryItemId', 'inventoryLocationId'];
    expect(Schema::hasIndex(Table::INVENTORYTRANSACTIONS, $columns))->toBeTrue();

    Schema::table(Table::INVENTORYTRANSACTIONS, fn(Blueprint $table) => $table->dropIndex(Schema::indexName(Table::INVENTORYTRANSACTIONS, $columns)));
    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_12_04_000000_add_inventory_transactions_item_location_index.php';

    $migration->up();
    $migration->up();

    expect(Schema::hasIndex(Table::INVENTORYTRANSACTIONS, $columns))->toBeTrue();
});

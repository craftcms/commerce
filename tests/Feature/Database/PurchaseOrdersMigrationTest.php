<?php

declare(strict_types=1);

use CraftCms\Commerce\Database\Table;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

test('the purchase orders migration adds its tables and column to an existing install, and can run again', function() {
    Schema::table(Table::INVENTORYTRANSACTIONS, function(Blueprint $table) {
        $table->dropForeign(['purchaseOrderId']);
        $table->dropIndex(Schema::indexName(Table::INVENTORYTRANSACTIONS, ['purchaseOrderId']));
    });
    Schema::table(Table::INVENTORYTRANSACTIONS, fn(Blueprint $table) => $table->dropColumn('purchaseOrderId'));
    Schema::drop(Table::PURCHASEORDERDETAILS);
    Schema::drop(Table::PURCHASEORDERS);
    Schema::drop(Table::SUPPLIERS);

    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_12_18_000000_add_purchase_orders.php';

    $migration->up();
    $migration->up();

    expect(Schema::hasTable(Table::SUPPLIERS))->toBeTrue()
        ->and(Schema::hasTable(Table::PURCHASEORDERS))->toBeTrue()
        ->and(Schema::hasColumns(Table::PURCHASEORDERDETAILS, ['purchaseOrderId', 'unitCost', 'supplierSku']))->toBeTrue()
        ->and(Schema::hasColumn(Table::INVENTORYTRANSACTIONS, 'purchaseOrderId'))->toBeTrue()
        ->and(Schema::hasIndex(Table::INVENTORYTRANSACTIONS, ['purchaseOrderId']))->toBeTrue();
});

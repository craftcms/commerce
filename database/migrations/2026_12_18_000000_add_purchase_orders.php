<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migration;
use CraftCms\Cms\Database\Table as CraftTable;
use CraftCms\Commerce\Database\Table;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds suppliers and purchase orders, and links inventory transactions to the purchase order that made them.
 */
return new class() extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable(Table::SUPPLIERS)) {
            Schema::create(Table::SUPPLIERS, function(Blueprint $table) {
                $table->integer('id', true);
                $table->string('name');
                $table->string('contactName')->nullable();
                $table->string('email')->nullable();
                $table->string('phone')->nullable();
                $table->text('address')->nullable();
                $table->string('currency', 3)->nullable();
                $table->string('paymentTerms')->nullable();
                $table->string('shippingCarrier')->nullable();
                $table->smallInteger('leadTimeDays')->unsigned()->nullable();
                $table->text('notes')->nullable();
                $table->dateTime('dateDeleted')->nullable();
                $table->dateTime('dateCreated');
                $table->dateTime('dateUpdated');
                $table->char('uid', 36)->default('0');
            });
        }

        if (!Schema::hasTable(Table::PURCHASEORDERS)) {
            Schema::create(Table::PURCHASEORDERS, function(Blueprint $table) {
                $table->integer('id', true);
                $table->string('reference')->nullable();
                $table->enum('purchaseOrderStatus', [
                    'draft',
                    'ordered',
                    'partial',
                    'received',
                    'closed',
                ]);
                $table->integer('supplierId')->nullable();
                $table->integer('destinationLocationId')->nullable();
                $table->string('currency', 3)->nullable();
                $table->string('paymentTerms')->nullable();
                $table->dateTime('expectedDeliveryDate')->nullable();
                $table->string('shippingCarrier')->nullable();
                $table->string('trackingNumber')->nullable();
                $table->text('supplierNote')->nullable();
                $table->decimal('shippingCost', 14, 4)->default(0);
                $table->decimal('taxTotal', 14, 4)->default(0);
                $table->dateTime('dateOrdered')->nullable();
                $table->dateTime('dateCompleted')->nullable();
                $table->char('uid', 36)->default('0');
            });

            Schema::createIndex(Table::PURCHASEORDERS, ['supplierId']);
            Schema::createIndex(Table::PURCHASEORDERS, ['destinationLocationId']);
            Schema::createIndex(Table::PURCHASEORDERS, ['reference']);
            Schema::table(Table::PURCHASEORDERS, fn(Blueprint $table) => $table->foreign('id')->references('id')->on(CraftTable::ELEMENTS)->cascadeOnDelete()->cascadeOnUpdate());
            Schema::table(Table::PURCHASEORDERS, fn(Blueprint $table) => $table->foreign('supplierId')->references('id')->on(Table::SUPPLIERS)->nullOnDelete());
        }

        if (!Schema::hasTable(Table::PURCHASEORDERDETAILS)) {
            Schema::create(Table::PURCHASEORDERDETAILS, function(Blueprint $table) {
                $table->integer('id', true);
                $table->integer('purchaseOrderId');
                $table->integer('inventoryItemId')->nullable();
                $table->string('inventoryItemDescription');
                $table->string('supplierSku')->nullable();
                $table->integer('quantity');
                $table->decimal('unitCost', 14, 4)->default(0);
                $table->integer('quantityAccepted')->default(0);
                $table->integer('quantityRejected')->default(0);
                $table->char('uid', 36)->default('0');
            });

            Schema::createIndex(Table::PURCHASEORDERDETAILS, ['purchaseOrderId']);
            Schema::createIndex(Table::PURCHASEORDERDETAILS, ['inventoryItemId']);
            Schema::table(Table::PURCHASEORDERDETAILS, fn(Blueprint $table) => $table->foreign('purchaseOrderId')->references('id')->on(Table::PURCHASEORDERS)->cascadeOnDelete()->cascadeOnUpdate());
            Schema::table(Table::PURCHASEORDERDETAILS, fn(Blueprint $table) => $table->foreign('inventoryItemId')->references('id')->on(Table::INVENTORYITEMS)->nullOnDelete()->cascadeOnUpdate());
        }

        if (!Schema::hasColumn(Table::INVENTORYTRANSACTIONS, 'purchaseOrderId')) {
            Schema::table(Table::INVENTORYTRANSACTIONS, function(Blueprint $table) {
                $table->integer('purchaseOrderId')->nullable()->after('transferId');
            });

            Schema::createIndex(Table::INVENTORYTRANSACTIONS, ['purchaseOrderId']);
            Schema::table(Table::INVENTORYTRANSACTIONS, fn(Blueprint $table) => $table->foreign('purchaseOrderId')->references('id')->on(Table::PURCHASEORDERS)->nullOnDelete());
        }
    }
};

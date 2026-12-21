<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migration;
use CraftCms\Commerce\Database\Table;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the included tax taken out of each line item's sale price, which replaces the "{rate} Removed"
 * discount adjustments the Tax adjuster used to create.
 *
 * Existing line items get 0. Their orders keep their "Removed" discount adjustments until they recalculate.
 */
return new class() extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn(Table::LINEITEMS, 'includedTaxRemoved')) {
            return;
        }

        Schema::table(Table::LINEITEMS, function(Blueprint $table) {
            $table->decimal('includedTaxRemoved', 14, 4)->default(0)->after('promotionalAmount');
        });
    }
};

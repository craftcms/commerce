<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migration;
use CraftCms\Commerce\Database\Table;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records when a catalog pricing queue row's reservation expires, so a row whose job died can be reserved again.
 *
 * Sites that ran the Commerce 5 migration already have the column.
 *
 * @see https://github.com/craftcms/commerce/issues/4505
 */
return new class() extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn(Table::CATALOG_PRICING_QUEUE, 'reservedUntil')) {
            return;
        }

        Schema::table(Table::CATALOG_PRICING_QUEUE, function(Blueprint $table) {
            $table->dateTime('reservedUntil')->nullable()->after('reserved');
        });
    }
};

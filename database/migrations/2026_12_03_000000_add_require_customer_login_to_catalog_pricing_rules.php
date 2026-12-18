<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migration;
use CraftCms\Commerce\Database\Table;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the “Require customer to be logged in” setting to catalog pricing rules. It's off for existing rules,
 * so they keep matching guests who enter a matching customer’s email address, as they did before.
 *
 * Sites that ran the Commerce 5 migration already have the column.
 */
return new class() extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn(Table::CATALOG_PRICING_RULES, 'requireCustomerLogin')) {
            return;
        }

        Schema::table(Table::CATALOG_PRICING_RULES, function(Blueprint $table) {
            $table->boolean('requireCustomerLogin')->default(false)->after('isPromotionalPrice');
        });
    }
};

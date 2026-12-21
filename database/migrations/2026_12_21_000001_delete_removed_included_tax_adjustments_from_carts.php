<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migration;
use CraftCms\Commerce\Database\Table;
use Illuminate\Support\Facades\DB;

/**
 * Deletes the "{rate} Removed" discount adjustments the Tax adjuster used to add to carts. Line item prices now
 * have that tax taken out, so leaving them would count it twice until the cart recalculates, such as when it
 * chooses a shipping method. The Tax adjuster's adjustments are the only discounts whose snapshot is a tax rate.
 *
 * Completed orders keep theirs, since they don't recalculate.
 */
return new class() extends Migration {
    public function up(): void
    {
        DB::table(Table::ORDERADJUSTMENTS)
            ->where('type', 'discount')
            ->where('sourceSnapshot', 'like', '%"removeIncluded"%')
            ->whereIn('orderId', DB::table(Table::ORDERS)->select('id')->where('isCompleted', false))
            ->delete();
    }
};

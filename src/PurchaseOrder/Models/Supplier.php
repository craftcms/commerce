<?php

declare(strict_types=1);

namespace CraftCms\Commerce\PurchaseOrder\Models;

use CraftCms\Cms\Shared\BaseModel;
use CraftCms\Cms\Shared\Concerns\HasUid;
use CraftCms\Commerce\Database\Table;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Thin Eloquent persistence model for the `commerce_suppliers` table, used by
 * {@see \CraftCms\Commerce\PurchaseOrder\Suppliers}.
 */
class Supplier extends BaseModel
{
    use HasUid;
    use SoftDeletes;

    #[\Override]
    protected $table = Table::SUPPLIERS;
}

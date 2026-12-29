<?php

declare(strict_types=1);

namespace CraftCms\Commerce\PurchaseOrder\Models;

use CraftCms\Cms\Shared\BaseModel;
use CraftCms\Cms\Shared\Concerns\HasUid;
use CraftCms\Commerce\Database\Table;

/**
 * Thin Eloquent persistence model for the `commerce_purchaseorders` table, used by
 * {@see \CraftCms\Commerce\PurchaseOrder\Elements\PurchaseOrder}.
 */
class PurchaseOrder extends BaseModel
{
    use HasUid;

    #[\Override]
    protected $table = Table::PURCHASEORDERS;

    public $timestamps = false;

    /**
     * `id` is a foreign key to `elements.id`, not an auto-increment column.
     */
    public $incrementing = false;

    #[\Override]
    protected $casts = [
        'supplierId' => 'integer',
        'destinationLocationId' => 'integer',
    ];
}

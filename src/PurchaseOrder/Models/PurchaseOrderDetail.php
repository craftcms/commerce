<?php

declare(strict_types=1);

namespace CraftCms\Commerce\PurchaseOrder\Models;

use CraftCms\Cms\Shared\BaseModel;
use CraftCms\Cms\Shared\Concerns\HasUid;
use CraftCms\Commerce\Database\Table;

/**
 * Thin Eloquent persistence model for the `commerce_purchaseorderdetails` table, hydrated into
 * {@see \CraftCms\Commerce\PurchaseOrder\Data\PurchaseOrderDetail}.
 */
class PurchaseOrderDetail extends BaseModel
{
    use HasUid;

    #[\Override]
    protected $table = Table::PURCHASEORDERDETAILS;

    public $timestamps = false;

    #[\Override]
    protected $casts = [
        'purchaseOrderId' => 'integer',
        'inventoryItemId' => 'integer',
        'quantity' => 'integer',
        'quantityAccepted' => 'integer',
        'quantityRejected' => 'integer',
    ];
}

<?php

declare(strict_types=1);

namespace CraftCms\Commerce\PurchaseOrder\Conditions;

use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Commerce\PurchaseOrder\Elements\PurchaseOrder;
use Override;

class PurchaseOrderCondition extends ElementCondition
{
    #[Override]
    public ?string $elementType = PurchaseOrder::class;
}

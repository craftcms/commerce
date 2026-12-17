<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Customer\Conditions;

use CraftCms\Cms\User\Conditions\UserCondition;
use Override;

class ShippingMethodCustomerCondition extends UserCondition
{
    #[Override]
    protected function selectableConditionRules(): array
    {
        return array_merge(parent::selectableConditionRules(), [
            SignedInConditionRule::class,
        ]);
    }
}

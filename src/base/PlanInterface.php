<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\base;

/**
 * PlanInterface defines the common interface to be implemented by plan classes.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 2.0
 * @todo remove ignore: https://github.com/phpstan/phpstan/issues/6778
 * @mixin PlanTrait
 * @phpstan-ignore mixin.trait
 */
interface PlanInterface
{
    /**
     * Returns whether it's possible to switch to this plan from a different plan.
     * @todo rename the `$currentPlant` parameter to `$currentPlan` in Commerce 6.0
     */
    public function canSwitchFrom(PlanInterface $currentPlant): bool;
}

<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\gql\handlers;

use Craft;
use craft\gql\base\ArgumentHandler;

/**
 * Class ForCustomer
 *
 * Anyone can query the public schema, so it only returns another customer's prices to order managers.
 * Argument handlers also run on nested criteria (`hasVariant`, `hasProduct`, `relatedToVariants`).
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.7.10
 */
class ForCustomer extends ArgumentHandler
{
    protected string $argumentName = 'forCustomer';

    /**
     * @inheritdoc
     */
    protected function handleArgument(mixed $argumentValue): mixed
    {
        if (!is_int($argumentValue) || !Craft::$app->getGql()->getActiveSchema()->isPublic) {
            return $argumentValue;
        }

        $currentUser = Craft::$app->getUser()->getIdentity();
        if ($argumentValue === $currentUser?->id || $currentUser?->can('commerce-manageOrders')) {
            return $argumentValue;
        }

        // Prices for the current user (or guest prices)
        return null;
    }
}

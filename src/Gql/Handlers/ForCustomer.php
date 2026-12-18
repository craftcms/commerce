<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Gql\Handlers;

use CraftCms\Cms\Gql\Gql;
use CraftCms\Cms\Gql\Handlers\ArgumentHandler;

use function CraftCms\Cms\currentUserElement;

/**
 * Anyone can query the public schema, so it only returns another customer's prices to order managers.
 * Argument handlers also run on nested criteria (`hasVariant`, `hasProduct`, `relatedToVariants`).
 */
class ForCustomer extends ArgumentHandler
{
    #[\Override]
    protected string $argumentName = 'forCustomer';

    #[\Override]
    protected function handleArgument(mixed $argumentValue): mixed
    {
        if (!is_int($argumentValue) || !app(Gql::class)->getActiveSchema()->isPublic) {
            return $argumentValue;
        }

        $currentUser = currentUserElement();
        if ($argumentValue === $currentUser?->id || $currentUser?->can('commerce-manageOrders')) {
            return $argumentValue;
        }

        // Prices for the current user (or guest prices)
        return null;
    }
}

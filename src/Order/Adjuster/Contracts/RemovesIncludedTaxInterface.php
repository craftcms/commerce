<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Order\Adjuster\Contracts;

use CraftCms\Commerce\Order\Elements\Order;
use CraftCms\Commerce\Tax\Data\IncludedTaxRemoval;

/**
 * An adjuster that knows which included taxes in an order's prices don't apply to the order.
 *
 * {@see Order::recalculate()} calls every adjuster that implements this before any adjuster's `adjust()`,
 * then nets line item prices by the rates they added. Adjusters that don't implement it see prices as entered.
 */
interface RemovesIncludedTaxInterface
{
    /**
     * Adds the included tax rates that don't apply to the order to `$removal`.
     */
    public function removeIncludedTax(Order $order, IncludedTaxRemoval $removal): void;
}

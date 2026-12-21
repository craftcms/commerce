<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Tax\Data;

use CraftCms\Commerce\Order\LineItem\Data\LineItem;
use Money\Teller;
use WeakMap;

/**
 * The included tax rates an order's prices carry that don't apply to the order, such as home-country VAT
 * on an export order, or VAT for a customer with a valid tax ID.
 *
 * {@see \CraftCms\Commerce\Order\Elements\Order::recalculate()} collects these before any adjuster runs. Line
 * items take the price rate out of their sale price, and the shipping and discount adjusters take the
 * matching rate out of the amounts they add, so no adjuster sees tax that the order doesn't charge.
 *
 * Rates add up, so a price that includes 10% and 5% removed taxes is divided by 1.15.
 */
final class IncludedTaxRemoval
{
    /**
     * @var WeakMap<LineItem, float>
     */
    private WeakMap $priceRates;

    /**
     * @var WeakMap<LineItem, float>
     */
    private WeakMap $shippingRates;

    /**
     * The rate to remove from order-level shipping costs, such as a shipping rule's base rate.
     */
    public float $orderShippingRate = 0;

    public function __construct()
    {
        $this->priceRates = new WeakMap();
        $this->shippingRates = new WeakMap();
    }

    public function addPriceRate(LineItem $lineItem, float $rate): void
    {
        $this->priceRates[$lineItem] = $this->priceRate($lineItem) + $rate;
    }

    public function addShippingRate(LineItem $lineItem, float $rate): void
    {
        $this->shippingRates[$lineItem] = $this->shippingRate($lineItem) + $rate;
    }

    /**
     * The rate to remove from the line item's price and from flat discount amounts on it.
     */
    public function priceRate(LineItem $lineItem): float
    {
        return $this->priceRates[$lineItem] ?? 0;
    }

    /**
     * The rate to remove from the line item's shipping costs.
     */
    public function shippingRate(LineItem $lineItem): float
    {
        return $this->shippingRates[$lineItem] ?? 0;
    }

    /**
     * Returns the amount with the tax at the given rate taken out, rounded to the teller's currency.
     */
    public static function remove(float $amount, float $rate, Teller $teller): float
    {
        if ($rate == 0) {
            return $amount;
        }

        return (float)$teller->divide($amount, 1 + $rate);
    }
}

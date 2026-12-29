<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Order\Adjuster;

use CraftCms\Cms\Support\Arr;
use CraftCms\Commerce\Helpers\Currency;
use CraftCms\Commerce\Order\Adjuster\Contracts\AdjusterInterface;
use CraftCms\Commerce\Order\Data\OrderAdjustment;
use CraftCms\Commerce\Order\Elements\Order;
use CraftCms\Commerce\Promotion\Discounts;
use CraftCms\Commerce\Shipping\Contracts\ShippingMethodInterface;
use CraftCms\Commerce\Shipping\Data\ShippingRule;
use CraftCms\Commerce\Shipping\ShippingMethods;
use CraftCms\Commerce\Tax\Data\IncludedTaxRemoval;

/**
 * Shipping Adjustments
 */
class Shipping implements AdjusterInterface
{
    public const ADJUSTMENT_TYPE = 'shipping';

    private Order $_order;

    private bool $_isEstimated = false;

    /**
     * Temporary feature flag for testing
     */
    private bool $_consolidateShippingToSingleAdjustment = false;

    #[\Override]
    public function adjust(Order $order): array
    {
        $this->_order = $order;
        $this->_isEstimated = (!$order->shippingAddressId && $order->estimatedShippingAddressId);

        if (!$order->shippingMethodHandle) {
            return [];
        }

        $matchingMethods = app(ShippingMethods::class)->getMatchingShippingMethods($order);
        $shippingMethod = $matchingMethods[$order->shippingMethodHandle] ?? null;
        $lineItems = $order->getLineItems();

        if ($shippingMethod === null) {
            return [];
        }

        $nonShippableItems = [];

        foreach ($lineItems as $item) {
            if (!$item->getIsShippable()) {
                $nonShippableItems[$item->id] = $item->id;
            }
        }

        // Are all line items non shippable items? No shipping cost.
        if (count($lineItems) == count($nonShippableItems)) {
            return [];
        }

        $adjustments = [];

        $discounts = app(Discounts::class)->getAllActiveDiscounts($order);

        // Check to see if we have shipping related discounts
        $hasOrderLevelShippingRelatedDiscounts = Arr::contains($discounts, 'hasFreeShippingForOrder', true, false);
        $hasLineItemLevelShippingRelatedDiscounts = Arr::contains($discounts, 'hasFreeShippingForMatchingItems', true, false);

        /** @var ShippingRule|null $rule */
        $rule = $shippingMethod->getMatchingShippingRule($this->_order);
        if ($rule) {
            $itemTotalAmount = 0;

            // Check for order level discounts for shipping
            $hasDiscountRemoveShippingCosts = false;
            if ($hasOrderLevelShippingRelatedDiscounts) {
                foreach ($discounts as $discount) {
                    $matchedOrder = app(Discounts::class)->matchOrder($this->_order, $discount);

                    if ($discount->hasFreeShippingForOrder && $matchedOrder) {
                        $hasDiscountRemoveShippingCosts = true;
                        break;
                    }

                    if ($matchedOrder && $discount->stopProcessing) {
                        break;
                    }
                }
            }

            if (!$hasDiscountRemoveShippingCosts) {
                $currency = $order->getStore()->getCurrency();

                //checking items shipping categories
                foreach ($order->getLineItems() as $item) {
                    // Lets match the discount now for free shipped items and not even make a shipping cost for the line item.
                    $hasFreeShippingFromDiscount = false;
                    if ($hasLineItemLevelShippingRelatedDiscounts) {
                        foreach ($discounts as $discount) {
                            $matchedLineItem = app(Discounts::class)->matchLineItem($item, $discount, true);

                            if ($discount->hasFreeShippingForMatchingItems && $matchedLineItem) {
                                $hasFreeShippingFromDiscount = true;
                                break;
                            }

                            if ($matchedLineItem && $discount->stopProcessing) {
                                break;
                            }
                        }
                    }

                    $lineItemHasFreeShipping = $item->getHasFreeShipping();
                    $shippable = $item->getIsShippable();

                    if (!$lineItemHasFreeShipping && !$hasFreeShippingFromDiscount && $shippable) {
                        $adjustment = $this->_createAdjustment($shippingMethod, $rule);

                        $percentageRate = $rule->getPercentageRate($item->shippingCategoryId);
                        $perItemRate = $rule->getPerItemRate($item->shippingCategoryId);
                        $weightRate = $rule->getWeightRate($item->shippingCategoryId);

                        // Shipping rules are entered in the same terms as prices, so use the subtotal before included tax removal.
                        $subtotal = $item->qty * ($item->getSalePrice() + $item->getIncludedTaxRemoved());
                        $percentageAmount = $subtotal * $percentageRate;
                        $perItemAmount = $item->qty * $perItemRate;
                        $weightAmount = ($item->weight * $item->qty) * $weightRate;

                        $adjustment->amount = Currency::round($percentageAmount + $perItemAmount + $weightAmount, $currency);
                        $adjustment->setLineItem($item);
                        if ($adjustment->amount) {
                            $adjustments[] = $adjustment;
                        }
                        $itemTotalAmount += $adjustment->amount;
                    }
                }

                $baseAmount = Currency::round($rule->getBaseRate(), $currency);
                if ($baseAmount && $baseAmount != 0) {
                    $adjustment = $this->_createAdjustment($shippingMethod, $rule);
                    $adjustment->amount = $baseAmount;
                    $adjustments[] = $adjustment;
                }

                $adjustmentToMinimumAmount = 0;
                // Is there a minimum rate and is the total shipping cost currently below it?
                if ($rule->getMinRate() != 0 && (($itemTotalAmount + $baseAmount) < Currency::round($rule->getMinRate(), $currency))) {
                    $adjustmentToMinimumAmount = Currency::round($rule->getMinRate(), $currency) - ($itemTotalAmount + $baseAmount);
                    $adjustment = $this->_createAdjustment($shippingMethod, $rule);
                    $adjustment->amount = $adjustmentToMinimumAmount;
                    $adjustment->description .= ' Adjusted to minimum rate';
                    $adjustments[] = $adjustment;
                }

                if ($rule->getMaxRate() != 0 && (($itemTotalAmount + $baseAmount + $adjustmentToMinimumAmount) > Currency::round($rule->getMaxRate(), $currency))) {
                    $adjustmentToMaxAmount = Currency::round($rule->getMaxRate(), $currency) - ($itemTotalAmount + $baseAmount + $adjustmentToMinimumAmount);
                    $adjustment = $this->_createAdjustment($shippingMethod, $rule);
                    $adjustment->amount = $adjustmentToMaxAmount;
                    $adjustment->description .= ' Adjusted to maximum rate';
                    $adjustments[] = $adjustment;
                }
            }
        }

        // Might be a shipping method that matches but does not have any shipping rules.
        if ($rule === null) {
            $adjustment = new OrderAdjustment();
            $adjustment->type = self::ADJUSTMENT_TYPE;
            $adjustment->setOrder($this->_order);
            $adjustment->name = $shippingMethod->getName();
            $adjustment->description = '';
            $adjustment->isEstimated = $this->_isEstimated;
            $adjustment->sourceSnapshot = [
                'shippingMethodHandle' => $shippingMethod->getHandle(),
                'shippingMethodId' => $shippingMethod->getId(),
                'shippingMethodName' => $shippingMethod->getName(),
                'shippingMethodType' => $shippingMethod->getType(),
            ];
            $adjustment->amount = Currency::round($shippingMethod->getPriceForOrder($this->_order), $this->_order->getStore()->getCurrency());
            $adjustments[] = $adjustment;
        }

        // Take out included tax that doesn't apply to the order, the same way line item prices are netted.
        $includedTaxRemoval = $order->getIncludedTaxRemoval();
        $teller = $order->getTeller();
        foreach ($adjustments as $adjustment) {
            $lineItem = $adjustment->getLineItem();
            $rate = $lineItem ? $includedTaxRemoval->shippingRate($lineItem) : $includedTaxRemoval->orderShippingRate;
            $adjustment->amount = IncludedTaxRemoval::remove($adjustment->amount, $rate, $teller);
        }

        if ($this->_consolidateShippingToSingleAdjustment) {
            $amount = 0;
            foreach ($adjustments as $adjustment) {
                $amount += $adjustment->amount;
            }

            //preparing model
            $adjustment = new OrderAdjustment();
            $adjustment->type = self::ADJUSTMENT_TYPE;
            $adjustment->setOrder($this->_order);
            $adjustment->name = $shippingMethod->getName();
            $adjustment->amount = $amount;
            $adjustment->description = $rule->getDescription();
            $adjustment->isEstimated = $this->_isEstimated;
            $adjustment->setSourceSnapshot([]);

            return [$adjustment];
        }

        return $adjustments;
    }

    private function _createAdjustment(ShippingMethodInterface $shippingMethod, ShippingRule $rule): OrderAdjustment
    {
        //preparing model
        $adjustment = new OrderAdjustment();
        $adjustment->type = self::ADJUSTMENT_TYPE;
        $adjustment->setOrder($this->_order);
        $adjustment->name = $shippingMethod->getName();
        $adjustment->description = $rule->getDescription();
        $adjustment->isEstimated = $this->_isEstimated;
        $adjustment->sourceSnapshot = $rule->toArray();

        return $adjustment;
    }
}

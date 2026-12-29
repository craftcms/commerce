<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Order\Adjuster;

use CraftCms\Cms\Support\Arr;
use CraftCms\Commerce\Helpers\Currency;
use CraftCms\Commerce\Order\Adjuster\Contracts\AdjusterInterface;
use CraftCms\Commerce\Order\Data\OrderAdjustment;
use CraftCms\Commerce\Order\Elements\Order;
use CraftCms\Commerce\Order\LineItem\Data\LineItem;
use CraftCms\Commerce\Payment\Currencies;
use CraftCms\Commerce\Promotion\Data\Discount as DiscountModel;
use CraftCms\Commerce\Promotion\Discounts;
use CraftCms\Commerce\Promotion\Events\DiscountAdjustmentsCreated;
use CraftCms\Commerce\Promotion\Models\Discount as DiscountRecord;
use CraftCms\Commerce\Tax\Data\IncludedTaxRemoval;
use Money\Teller;

/**
 * Discount Adjuster
 */
class Discount implements AdjusterInterface
{
    /**
     * The discount adjustment type.
     */
    public const ADJUSTMENT_TYPE = 'discount';

    /**
     * @event DiscountAdjustmentsEvent The event that is triggered after a discount has matched the order and before it returns its adjustments.
     *
     * @deprecated 6.0.0 Use {@see \CraftCms\Commerce\Promotion\Events\DiscountAdjustmentsCreated} instead.
     */
    public const EVENT_AFTER_DISCOUNT_ADJUSTMENTS_CREATED = 'afterDiscountAdjustmentsCreated';

    private Order $_order;

    private float $_discountTotal = 0;

    /**
     * Temporary feature flag for testing
     */
    private bool $_spreadBaseOrderDiscountsToLineItems = true;

    private array $_discountUnitPricesByLineItem = [];

    /**
     * The base discount adjustments {@see _getAdjustments()} created, before DiscountAdjustmentsCreated listeners ran.
     *
     * @var OrderAdjustment[]
     */
    private array $_baseDiscountAdjustments = [];

    #[\Override]
    public function adjust(Order $order): array
    {
        $this->_order = $order;
        $this->_baseDiscountAdjustments = [];
        $teller = $this->_getTeller();

        $adjustments = [];
        $availableDiscounts = [];
        $discounts = app(Discounts::class)->getAllActiveDiscounts($order);

        foreach ($discounts as $discount) {
            if (app(Discounts::class)->matchOrder($order, $discount)) {
                $availableDiscounts[] = $discount;
            }
        }

        if (!$availableDiscounts) {
            return [];
        }

        foreach ($this->_order->getLineItems() as $lineItem) {
            $lineItemHashId = spl_object_hash($lineItem);
            $lineItemDiscountAmount = $lineItem->getDiscount();
            if ($lineItemDiscountAmount) {
                $discountedUnitPrice = (float)$teller->add(
                    $lineItem->salePrice,
                    $teller->divide($lineItemDiscountAmount, $lineItem->qty)
                );
                $this->_discountUnitPricesByLineItem[$lineItemHashId] = $discountedUnitPrice;
            }
        }

        foreach ($availableDiscounts as $discount) {
            $newAdjustments = $this->_getAdjustments($discount);
            if ($newAdjustments) {
                array_push($adjustments, ...$newAdjustments);

                if ($discount->stopProcessing) {
                    break;
                }
            }
        }

        if ($this->_spreadBaseOrderDiscountsToLineItems) {
            $priceByLineItem = [];
            foreach ($this->_order->getLineItems() as $lineItem) {
                $lineItemHashId = spl_object_hash($lineItem);
                $priceByLineItem[$lineItemHashId] = (float)$teller->add($lineItem->getSubtotal(), $lineItem->getDiscount());
            }

            $orderLevelAdjustments = [];

            // Remove other plugins previous order level discount adjustments
            $allAdjustments = $this->_order->getAdjustments();
            foreach ($allAdjustments as $key => $previousAdjustment) {
                if ($previousAdjustment->type == self::ADJUSTMENT_TYPE && !$previousAdjustment->getLineItem()) {
                    $orderLevelAdjustments[] = $previousAdjustment;
                    unset($allAdjustments[$key]);
                }
            }
            $this->_order->setAdjustments($allAdjustments);

            // Our adjustments. Our base discounts are entered in the same terms as prices; order-level adjustments
            // that DiscountAdjustmentsCreated listeners add were calculated from net prices.
            $enteredAmountAdjustments = [];
            foreach ($adjustments as $key => $adjustment) {
                if ($adjustment->getLineItem()) {
                    $lineItemHashId = spl_object_hash($adjustment->getLineItem());
                    // Reduce the price of the line item by the amount of discount from the adjuster
                    $priceByLineItem[$lineItemHashId] = (float)$teller->add($priceByLineItem[$lineItemHashId] ?? 0, $adjustment->amount);
                } else {
                    // If it's an order level adjustment lets track it, but remove it from the standard adjustments.
                    $orderLevelAdjustments[] = $adjustment;
                    if (in_array($adjustment, $this->_baseDiscountAdjustments, true)) {
                        $enteredAmountAdjustments[] = $adjustment;
                    }
                    unset($adjustments[$key]);
                }
            }

            // Base discounts are entered in the same terms as prices, so they're spent against each line item's balance
            // at its entered price, which includes any included tax taken out of it. Other plugins' order-level
            // adjustments were calculated from the net prices, so they're spent against the net balance.
            $includedTaxRemoval = $this->_order->getIncludedTaxRemoval();
            $enteredPriceByLineItem = [];
            foreach ($this->_order->getLineItems() as $lineItem) {
                $lineItemHashId = spl_object_hash($lineItem);
                $enteredSubtotal = $lineItem->qty * ($lineItem->getSalePrice() + $lineItem->getIncludedTaxRemoved());
                $discountsSoFar = $priceByLineItem[$lineItemHashId] - $lineItem->getSubtotal();
                $enteredPriceByLineItem[$lineItemHashId] = (float)$teller->add($enteredSubtotal, $teller->multiply($discountsSoFar, 1 + $includedTaxRemoval->priceRate($lineItem)));
            }

            // Order-level discounts go to the line items with the highest entered price first, as they did before
            // included tax was taken out of prices.
            $lineItemsByPrice = $this->_order->getLineItems();
            usort($lineItemsByPrice, static fn(LineItem $a, LineItem $b) => $enteredPriceByLineItem[spl_object_hash($b)] <=> $enteredPriceByLineItem[spl_object_hash($a)]);

            // Remove non-promotable line items
            $lineItemsByPrice = Arr::where($lineItemsByPrice, fn(LineItem $lineItem) => $lineItem->getIsPromotable());

            // Loop over each order level adjustment and add an adjustment to each line item until it runs out.
            foreach ($orderLevelAdjustments as $orderLevelAdjustment) {
                $isEnteredAmount = in_array($orderLevelAdjustment, $enteredAmountAdjustments, true);

                // Track the amount of discount (as a positive number), as we are going to deduct it as we use it up on line items.
                $currentDiscountAmountRemaining = -$orderLevelAdjustment->amount;

                // Lets loop over the line items and apply some or all of the discount amount
                foreach ($lineItemsByPrice as $lineItem) {

                    // We need to know the hash ID of the line item since some line items do not have an ID yet
                    $lineItemHashId = spl_object_hash($lineItem);

                    // Do we have any discount left to use, and can the line item still be discounted?
                    if ($currentDiscountAmountRemaining > 0 && $priceByLineItem[$lineItemHashId] > 0) {
                        $rate = $isEnteredAmount ? $includedTaxRemoval->priceRate($lineItem) : 0;
                        $balance = $isEnteredAmount ? $enteredPriceByLineItem[$lineItemHashId] : $priceByLineItem[$lineItemHashId];

                        // Without the included tax its price had removed, rounded, the remainder can cover the net balance.
                        $netRemaining = IncludedTaxRemoval::remove($currentDiscountAmountRemaining, $rate, $teller);

                        if ($currentDiscountAmountRemaining >= $balance || $netRemaining >= $priceByLineItem[$lineItemHashId]) {
                            // Take the full price of the item off, and use up its balance.
                            $amount = (float)$teller->multiply($priceByLineItem[$lineItemHashId], -1);
                            $currentDiscountAmountRemaining = max(0, (float)$teller->subtract($currentDiscountAmountRemaining, $balance));
                            $priceByLineItem[$lineItemHashId] = 0;
                            $enteredPriceByLineItem[$lineItemHashId] = 0;
                        } else {
                            // Take the whole discount remainder off the item, without the included tax its price had removed.
                            $amount = -$netRemaining;
                            $priceByLineItem[$lineItemHashId] = (float)$teller->add($priceByLineItem[$lineItemHashId], $amount);
                            $enteredPriceByLineItem[$lineItemHashId] = (float)$teller->add(
                                $enteredPriceByLineItem[$lineItemHashId],
                                $isEnteredAmount ? -$currentDiscountAmountRemaining : $teller->multiply($amount, 1 + $includedTaxRemoval->priceRate($lineItem)),
                            );
                            $currentDiscountAmountRemaining = 0;
                        }

                        if ($amount) {
                            /** @var OrderAdjustment $adjustment */
                            $adjustment = clone $orderLevelAdjustment;
                            $adjustment->amount = $amount;
                            $adjustment->setLineItem($lineItem);
                            $adjustments[] = $adjustment;
                        }
                    }
                }
            }
        }

        return $adjustments;
    }

    private function _createOrderAdjustment(DiscountModel $discount): OrderAdjustment
    {
        //preparing model
        $adjustment = new OrderAdjustment();
        $adjustment->type = self::ADJUSTMENT_TYPE;
        $adjustment->name = $discount->name;
        $adjustment->setOrder($this->_order);
        $adjustment->description = $discount->description;
        $snapshot = $discount->toArray();
        $snapshot['discountUseId'] = $discount->id ?? null;
        $adjustment->sourceSnapshot = $snapshot;

        return $adjustment;
    }

    /**
     * @return OrderAdjustment[]|false
     * @phpstan-impure
     */
    private function _getAdjustments(DiscountModel $discount): array|false
    {
        $adjustments = [];
        $teller = $this->_getTeller();

        $matchingLineIds = [];
        foreach ($this->_order->getLineItems() as $item) {
            $lineItemHashId = spl_object_hash($item);
            // Order is already a match to this discount, or we wouldn't get here.
            if (app(Discounts::class)->matchLineItem($item, $discount, false)) {
                $matchingLineIds[] = $lineItemHashId;
            }
        }

        foreach ($this->_order->getLineItems() as $item) {
            $lineItemHashId = spl_object_hash($item);
            if ($matchingLineIds && in_array($lineItemHashId, $matchingLineIds, false)) {
                $adjustment = $this->_createOrderAdjustment($discount);
                $adjustment->setLineItem($item);
                $discountAmountPerItemPreDiscounts = 0;
                // Flat amounts are entered in the same terms as prices, so take out the included tax the price had removed.
                // Rounding each unit's net amount loses value on small amounts, so the line's net amount is also worked
                // out once, and the difference is added to the adjustment.
                $rate = $this->_order->getIncludedTaxRemoval()->priceRate($item);
                $enteredAmountPerItem = Currency::round($discount->perItemDiscount, $this->_order->currency);
                $amountPerItem = IncludedTaxRemoval::remove($enteredAmountPerItem, $rate, $teller);
                $perItemRoundingDifference = (float)$teller->subtract(
                    IncludedTaxRemoval::remove((float)$teller->multiply($enteredAmountPerItem, $item->qty), $rate, $teller),
                    $teller->multiply($amountPerItem, $item->qty),
                );

                if ($discount->percentageOffSubject == DiscountRecord::TYPE_ORIGINAL_SALEPRICE) {
                    $discountAmountPerItemPreDiscounts = (float)$teller->multiply($item->salePrice, $discount->percentDiscount);
                }

                $unitPrice = $this->_discountUnitPricesByLineItem[$lineItemHashId] ?? $item->salePrice;

                $lineItemSubtotal = (float)$teller->multiply($item->qty, $unitPrice);

                $unitPrice = max((float)$teller->add($unitPrice, $amountPerItem), 0);

                if ($unitPrice > 0) {
                    if ($discount->percentageOffSubject == DiscountRecord::TYPE_ORIGINAL_SALEPRICE) {
                        $discountedUnitPrice = max((float)$teller->add($unitPrice, $discountAmountPerItemPreDiscounts), 0);
                    } else {
                        $discountedUnitPrice = (float)$teller->add(
                            $unitPrice,
                            $teller->multiply($unitPrice, $discount->percentDiscount)
                        );
                    }

                    $discountedSubtotal = (float)$teller->multiply($discountedUnitPrice, $item->qty);
                    $amountOfPercentDiscount = (float)$teller->subtract($discountedSubtotal, $lineItemSubtotal);
                    $this->_discountUnitPricesByLineItem[$lineItemHashId] = $discountedUnitPrice;
                    // The rounding difference never takes more than the line's subtotal off.
                    $adjustment->amount = max((float)$teller->add($amountOfPercentDiscount, $perItemRoundingDifference), -$lineItemSubtotal);
                } else {
                    $adjustment->amount = -$lineItemSubtotal;
                    $this->_discountUnitPricesByLineItem[$lineItemHashId] = 0;
                }

                if ($adjustment->amount != 0) {
                    $this->_discountTotal = (float)$teller->add($this->_discountTotal, $adjustment->amount);
                    $adjustments[] = $adjustment;
                }
            }
        }

        if ($discount->baseDiscount != 0) {
            $baseDiscountAdjustment = $this->_createOrderAdjustment($discount);
            $baseDiscountAdjustment->amount = $discount->baseDiscount;
            $adjustments[] = $baseDiscountAdjustment;
            $this->_baseDiscountAdjustments[] = $baseDiscountAdjustment;
        }

        // only display adjustment if an amount was calculated
        if (!count($adjustments)) {
            return false;
        }

        // Raise the 'afterDiscountAdjustmentsCreated' event
        $event = new DiscountAdjustmentsCreated(
            order: $this->_order,
            discount: $discount,
            adjustments: $adjustments,
        );

        event($event);

        if (!$event->isValid) {
            return false;
        }

        return $event->adjustments;
    }

    /**
     * @throws \RuntimeException
     */
    private function _getTeller(): Teller
    {
        return app(Currencies::class)->getTeller($this->_order->currency);
    }
}

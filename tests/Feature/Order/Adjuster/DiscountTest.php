<?php

declare(strict_types=1);

use CraftCms\Commerce\Order\Adjuster\Discount;
use CraftCms\Commerce\Order\Data\OrderAdjustment;
use CraftCms\Commerce\Order\Elements\Order;
use CraftCms\Commerce\Order\LineItem\Data\LineItem;
use CraftCms\Commerce\Promotion\Data\Discount as DiscountModel;
use CraftCms\Commerce\Promotion\Discounts;
use CraftCms\Commerce\Promotion\Events\DiscountAdjustmentsCreated;
use CraftCms\Commerce\Promotion\Models\Discount as DiscountRecord;
use CraftCms\Commerce\Tax\Data\IncludedTaxRemoval;
use Illuminate\Support\Facades\Event;

/**
 * Builds a bare in-memory line item (no persisted purchasable) with a manually-set
 * promotable flag — {@see LineItem::getIsPromotable()} falls back to that flag whenever
 * the line item has no resolvable purchasable, which is all `Discount::adjust()`'s own
 * matching/spreading logic cares about here.
 */
function discountLineItem(float $price, int $qty, bool $isPromotable): LineItem
{
    $lineItem = new LineItem();
    $lineItem->qty = $qty;
    $lineItem->setPrice($price);
    $lineItem->setIsPromotable($isPromotable);

    return $lineItem;
}

/**
 * Swaps in a partial mock of the `Discounts` service so `adjust()` only ever sees the
 * given discount as "active" and "matching the order" — real matching against line items
 * (promotability, entry/purchasable restrictions) still runs for real.
 */
function mockActiveDiscount(DiscountModel $discount): void
{
    $mock = Mockery::mock(Discounts::class)->makePartial();
    $mock->shouldReceive('getAllActiveDiscounts')->andReturn([$discount]);
    $mock->shouldReceive('matchOrder')->andReturn(true);
    app()->instance(Discounts::class, $mock);
}

function orderLevelDiscount(float $baseDiscount): DiscountModel
{
    $discount = new DiscountModel();
    $discount->name = 'Order Level';
    $discount->description = 'Order level discount';
    $discount->allPurchasables = true;
    $discount->allEntries = true;
    $discount->stopProcessing = false;
    $discount->baseDiscount = $baseDiscount;

    return $discount;
}

test('a base order-level discount applies to a promotable line item', function() {
    mockActiveDiscount($discount = orderLevelDiscount(-10));

    $order = new Order();
    $order->setLineItems([discountLineItem(price: 100, qty: 1, isPromotable: true)]);

    $adjustments = app(Discount::class)->adjust($order);
    $order->setAdjustments($adjustments);

    expect($adjustments)->toHaveCount(1);
    $adjustment = collect($adjustments)->firstWhere('description', $discount->description);
    expect($adjustment)->not->toBeNull();
    expect($adjustment->amount)->toEqual(-10.0);
    expect($adjustment->type)->toBe('discount');

    expect($order->getTotalPrice())->toEqual(90.0);
    expect($order->getTotalDiscount())->toEqual(-10.0);
});

test('a base order-level discount does not apply to a non-promotable line item', function() {
    mockActiveDiscount(orderLevelDiscount(-10));

    $order = new Order();
    $order->setLineItems([discountLineItem(price: 100, qty: 1, isPromotable: false)]);

    $adjustments = app(Discount::class)->adjust($order);
    $order->setAdjustments($adjustments);

    expect($adjustments)->toHaveCount(0);
    expect($order->getTotalPrice())->toEqual(100.0);
    expect($order->getTotalDiscount())->toEqual(0.0);
});

test('a base order-level discount larger than one promotable line item spreads to it but skips the non-promotable one', function() {
    mockActiveDiscount($discount = orderLevelDiscount(-110));

    $order = new Order();
    $order->setLineItems([
        discountLineItem(price: 100, qty: 1, isPromotable: false),
        discountLineItem(price: 100, qty: 1, isPromotable: true),
    ]);

    $adjustments = app(Discount::class)->adjust($order);
    $order->setAdjustments($adjustments);

    expect($adjustments)->toHaveCount(1);
    $adjustment = collect($adjustments)->firstWhere('description', $discount->description);
    expect($adjustment)->not->toBeNull();
    // The discount is capped at the price of the only promotable line item, not the full base discount.
    expect($adjustment->amount)->toEqual(-100.0);

    expect($order->getTotalPrice())->toEqual(100.0);
    expect($order->getTotalDiscount())->toEqual(-100.0);
});

test('a per-item discount rounds in the order’s currency, not the current store’s', function() {
    // The current store uses USD
    $discount = orderLevelDiscount(0);
    $discount->perItemDiscount = -1.234;
    mockActiveDiscount($discount);
    app(Discounts::class)->shouldReceive('matchLineItem')->andReturn(true);

    $order = new Order(['currency' => 'KWD']);
    $order->setLineItems([discountLineItem(price: 10, qty: 2, isPromotable: true)]);

    $adjustments = app(Discount::class)->adjust($order);

    expect(collect($adjustments)->sum('amount'))->toEqualWithDelta(-2.468, 0.0001);
});

/**
 * Takes included tax at the given rate out of every line item's price, as the Tax adjuster does for an export order.
 */
function removeIncludedTaxFromAllItems(Order $order, float $rate): void
{
    $removal = new IncludedTaxRemoval();
    foreach ($order->getLineItems() as $lineItem) {
        $removal->addPriceRate($lineItem, $rate);
    }
    $order->setIncludedTaxRemoval($removal);
}

test('an order-level discount takes out the same included tax as the prices it spreads over', function() {
    mockActiveDiscount(orderLevelDiscount(-150));

    $order = new Order();
    $order->setLineItems([
        discountLineItem(price: 121, qty: 1, isPromotable: true),
        discountLineItem(price: 60.50, qty: 1, isPromotable: true),
    ]);
    removeIncludedTaxFromAllItems($order, 0.21);

    $order->setAdjustments(app(Discount::class)->adjust($order));

    // Gross, the €150 discount frees the €121 item and leaves €31.50 of the €60.50 one.
    // Without the 21% tax that's €0 and €26.03, the same total as discounting first and removing tax after.
    expect(array_map(fn(LineItem $item) => $item->getTotal(), $order->getLineItems()))->toEqual([0.0, 26.03]);
});

test('a per-item discount takes out the same included tax as the price', function() {
    $discount = orderLevelDiscount(0);
    $discount->perItemDiscount = -12.10;
    mockActiveDiscount($discount);
    app(Discounts::class)->shouldReceive('matchLineItem')->andReturn(true);

    $order = new Order();
    $order->setLineItems([discountLineItem(price: 121, qty: 2, isPromotable: true)]);
    removeIncludedTaxFromAllItems($order, 0.21);

    $order->setAdjustments(app(Discount::class)->adjust($order));

    // €121 - €12.10 = €108.90 gross, which is €90 without the 21% tax.
    expect($order->getTotalDiscount())->toEqual(-20.0);
    expect($order->getTotalPrice())->toEqual(180.0);
});

test('an order-level discount goes to the line item with the highest entered price, not net price', function() {
    mockActiveDiscount(orderLevelDiscount(-110));

    $order = new Order();
    $order->setLineItems([
        $taxed = discountLineItem(price: 121, qty: 1, isPromotable: true),
        discountLineItem(price: 110, qty: 1, isPromotable: true),
    ]);
    $removal = new IncludedTaxRemoval();
    $removal->addPriceRate($taxed, 0.21);
    $order->setIncludedTaxRemoval($removal);

    $order->setAdjustments(app(Discount::class)->adjust($order));

    // The €110 discount goes to the €121 item first, as it would before removing tax: €11 gross is €9.09 without it.
    expect(array_map(fn(LineItem $item) => $item->getTotal(), $order->getLineItems()))->toEqual([9.09, 110.0]);
});

test('an order-level discount ranks line items by entered subtotal, not a net subtotal grossed back up', function() {
    mockActiveDiscount(orderLevelDiscount(-1299.30));

    $order = new Order();
    $order->setLineItems([
        $taxed = discountLineItem(price: 12.99, qty: 100, isPromotable: true),
        discountLineItem(price: 1299.30, qty: 1, isPromotable: true),
    ]);
    $removal = new IncludedTaxRemoval();
    $removal->addPriceRate($taxed, 0.21);
    $order->setIncludedTaxRemoval($removal);

    $order->setAdjustments(app(Discount::class)->adjust($order));

    // 100 × €12.99 is €1,299 entered, less than €1,299.30, so the discount frees the second line item.
    // Grossing up the rounded net subtotal (100 × €10.74 × 1.21 = €1,299.54) would discount the first instead.
    expect(array_map(fn(LineItem $item) => $item->getTotal(), $order->getLineItems()))->toEqual([1074.0, 0.0]);
});

test('an order-level discount that covers a line item’s entered subtotal frees it and passes on the rest', function(float $baseDiscount, array $expectedTotals) {
    mockActiveDiscount(orderLevelDiscount($baseDiscount));

    $order = new Order();
    $order->setLineItems([
        $taxed = discountLineItem(price: 12.99, qty: 100, isPromotable: true),
        discountLineItem(price: 10, qty: 1, isPromotable: true),
    ]);
    $removal = new IncludedTaxRemoval();
    $removal->addPriceRate($taxed, 0.21);
    $order->setIncludedTaxRemoval($removal);

    $order->setAdjustments(app(Discount::class)->adjust($order));

    expect(array_map(fn(LineItem $item) => $item->getTotal(), $order->getLineItems()))->toEqual($expectedTotals);
})->with([
    // 100 × €12.99 = €1,299 entered, which is €1,074 net after per-unit rounding.
    'exactly the entered subtotal' => [-1299, [0.0, 10.0]],
    'the entered subtotal plus €1' => [-1300, [0.0, 9.0]],
]);

test('an order-level discount whose net amount rounds up to the net balance frees the line item, not more', function() {
    mockActiveDiscount(orderLevelDiscount(-1295.99));

    $order = new Order();
    $order->setLineItems([
        $taxed = discountLineItem(price: 12.96, qty: 100, isPromotable: true),
        discountLineItem(price: 10, qty: 1, isPromotable: true),
    ]);
    $removal = new IncludedTaxRemoval();
    $removal->addPriceRate($taxed, 0.21);
    $order->setIncludedTaxRemoval($removal);

    $order->setAdjustments(app(Discount::class)->adjust($order));

    // €1,295.99 is just under the €1,296 entered subtotal, but €1,071.07 net, more than the €1,071 net subtotal.
    expect(array_map(fn(LineItem $item) => $item->getTotal(), $order->getLineItems()))->toEqual([0.0, 10.0]);
});

test('another plugin’s order-level discount is spread as calculated, without taking out included tax', function() {
    mockActiveDiscount(orderLevelDiscount(0));

    $order = new Order();
    $order->setLineItems([$lineItem = discountLineItem(price: 121, qty: 1, isPromotable: true)]);
    $removal = new IncludedTaxRemoval();
    $removal->addPriceRate($lineItem, 0.21);
    $order->setIncludedTaxRemoval($removal);

    // A plugin's adjuster ran first and took 10% off the €100 net subtotal.
    $pluginDiscount = new OrderAdjustment();
    $pluginDiscount->type = 'discount';
    $pluginDiscount->name = 'Plugin';
    $pluginDiscount->amount = -10;
    $order->setAdjustments([$pluginDiscount]);

    $order->setAdjustments(app(Discount::class)->adjust($order));

    expect($lineItem->getTotal())->toEqual(90.0);
});

test('an order-level discount a DiscountAdjustmentsCreated listener adds is spread as calculated', function() {
    mockActiveDiscount($discount = orderLevelDiscount(-12.10));

    // The listener takes 10% off the €100 net subtotal.
    Event::listen(DiscountAdjustmentsCreated::class, function(DiscountAdjustmentsCreated $event) use ($discount) {
        $listenerDiscount = new OrderAdjustment();
        $listenerDiscount->type = 'discount';
        $listenerDiscount->name = 'Listener';
        $listenerDiscount->amount = -10;
        $event->adjustments[] = $listenerDiscount;
    });

    $order = new Order();
    $order->setLineItems([$lineItem = discountLineItem(price: 121, qty: 1, isPromotable: true)]);
    $removal = new IncludedTaxRemoval();
    $removal->addPriceRate($lineItem, 0.21);
    $order->setIncludedTaxRemoval($removal);

    $order->setAdjustments(app(Discount::class)->adjust($order));

    // The €12.10 base discount is €10 net, and the listener's €10 stays €10.
    expect($lineItem->getTotal())->toEqual(80.0);
});

test('a per-item discount takes out included tax once per line, so small amounts keep their value', function() {
    $discount = orderLevelDiscount(0);
    $discount->perItemDiscount = -0.03;
    mockActiveDiscount($discount);
    app(Discounts::class)->shouldReceive('matchLineItem')->andReturn(true);

    $order = new Order();
    $order->setLineItems([discountLineItem(price: 12.99, qty: 100, isPromotable: true)]);
    removeIncludedTaxFromAllItems($order, 0.21);

    $order->setAdjustments(app(Discount::class)->adjust($order));

    // 100 × €0.03 = €3 entered, which is €2.48 without 21% tax. Netting each €0.03 first rounds it to €0.02, or €2.
    expect($order->getTotalDiscount())->toEqual(-2.48);
});

/**
 * Makes the discounts service return a discount for each item in `$discountsData`, taking a percentage off
 * the original price by default.
 */
function mockOriginalPriceDiscounts(array $discountsData, ?Closure $matchLineItem = null): void
{
    $discounts = [];
    foreach ($discountsData as $discountData) {
        $discount = new DiscountModel();
        $discount->name = 'Original price';
        $discount->description = 'Original price discount';
        $discount->allPurchasables = true;
        $discount->allEntries = true;
        $discount->stopProcessing = false;
        $discount->percentageOffSubject = DiscountRecord::TYPE_ORIGINAL_SALEPRICE;

        foreach ($discountData as $prop => $value) {
            $discount->{$prop} = $value;
        }

        $discounts[] = $discount;
    }

    $mock = Mockery::mock(Discounts::class)->makePartial();
    $mock->shouldReceive('getAllActiveDiscounts')->andReturn($discounts);
    $mock->shouldReceive('matchOrder')->andReturn(true);
    $mock->shouldReceive('matchLineItem')->andReturnUsing($matchLineItem ?? fn() => true);
    app()->instance(Discounts::class, $mock);
}

test('original price discounts stop at zero', function(array $discountsData, float $expectedTotalDiscount, float $expectedLineItemTotal) {
    mockOriginalPriceDiscounts($discountsData);

    $order = new Order();
    $lineItem = discountLineItem(price: 100, qty: 2, isPromotable: true);
    $order->setLineItems([$lineItem]);
    $order->setAdjustments(app(Discount::class)->adjust($order));

    expect($order->getTotalDiscount())->toEqual($expectedTotalDiscount);
    expect($lineItem->getTotal())->toEqual($expectedLineItemTotal);
})->with([
    'two percentages' => [[['percentDiscount' => -0.6], ['percentDiscount' => -0.5]], -200, 0],
    'per item amount and percentage' => [[['perItemDiscount' => -60, 'percentDiscount' => -0.5]], -200, 0],
    'percentages that add up to exactly 100%' => [[['percentDiscount' => -0.5], ['percentDiscount' => -0.5]], -200, 0],
    'percentages under 100%' => [[['percentDiscount' => -0.3], ['percentDiscount' => -0.5]], -160, 40],
    'per item amount after the line item is free' => [[['percentDiscount' => -0.6], ['percentDiscount' => -0.5], ['perItemDiscount' => -10]], -200, 0],
    'discounted price percentage after the line item is free' => [[
        ['percentDiscount' => -0.6],
        ['percentDiscount' => -0.5],
        ['percentDiscount' => -0.5, 'percentageOffSubject' => DiscountRecord::TYPE_DISCOUNTED_SALEPRICE],
    ], -200, 0],
]);

test('a line item’s extra original price discount doesn’t come off the rest of the order', function() {
    $discountedLineItem = discountLineItem(price: 100, qty: 2, isPromotable: true);
    $otherLineItem = discountLineItem(price: 50, qty: 1, isPromotable: true);

    mockOriginalPriceDiscounts(
        [['percentDiscount' => -0.6], ['percentDiscount' => -0.5]],
        fn(LineItem $lineItem) => $lineItem === $discountedLineItem,
    );

    $order = new Order();
    $order->setLineItems([$discountedLineItem, $otherLineItem]);
    $order->setAdjustments(app(Discount::class)->adjust($order));

    expect($discountedLineItem->getTotal())->toEqual(0.0);
    expect($otherLineItem->getTotal())->toEqual(50.0);
    expect($order->getTotalDiscount())->toEqual(-200.0);
    expect($order->getTotalPrice())->toEqual(50.0);
});

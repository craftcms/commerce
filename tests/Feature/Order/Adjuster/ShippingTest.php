<?php

declare(strict_types=1);

use CraftCms\Commerce\Order\Adjuster\Shipping;
use CraftCms\Commerce\Order\Elements\Order;
use CraftCms\Commerce\Order\LineItem\Data\LineItem;
use CraftCms\Commerce\Shipping\Contracts\ShippingMethodInterface;
use CraftCms\Commerce\Shipping\Data\ShippingMethod;
use CraftCms\Commerce\Shipping\Data\ShippingRule;
use CraftCms\Commerce\Shipping\Events\ShippingMethodsResolving;
use CraftCms\Commerce\Shipping\ShippingMethods;
use CraftCms\Commerce\Tax\Data\IncludedTaxRemoval;
use Illuminate\Support\Facades\Event;

test('adjuster drops the shipping adjustment cleanly when a previously-matching third-party method stops matching', function() {
    // Simulates a third-party plugin registering a shipping method that re-evaluates live
    // availability on every call instead of returning a static result, so the second
    // `adjust()` call below can stop matching mid-test.
    $thirdPartyMethodMatches = true;

    $method = Mockery::mock(ShippingMethodInterface::class);
    $method->shouldReceive('getId')->andReturn(null);
    $method->shouldReceive('getType')->andReturn('Third Party');
    $method->shouldReceive('getName')->andReturn('Third Party Flat Rate');
    $method->shouldReceive('getHandle')->andReturn('thirdPartyFlatRate');
    $method->shouldReceive('getIsEnabled')->andReturn(true);
    $method->shouldReceive('getMatchingShippingRule')->andReturn(null);
    $method->shouldReceive('getPriceForOrder')->andReturn(8.99);
    $method->shouldReceive('matchOrder')->andReturnUsing(function() use (&$thirdPartyMethodMatches) {
        return $thirdPartyMethodMatches;
    });

    Event::listen(ShippingMethodsResolving::class, function(ShippingMethodsResolving $event) use ($method) {
        $event->shippingMethods->push($method);
    });

    $lineItem = new LineItem();
    $lineItem->qty = 1;
    $lineItem->setPrice(50);
    $lineItem->setIsShippable(true);

    $order = new Order();
    $order->shippingMethodHandle = 'thirdPartyFlatRate';
    $order->setLineItems([$lineItem]);

    $adjuster = new Shipping();

    $firstPass = $adjuster->adjust($order);
    expect($firstPass)->toHaveCount(1);
    expect($firstPass[0]->amount)->toEqual(8.99);

    $thirdPartyMethodMatches = false;

    $secondPass = $adjuster->adjust($order);
    expect($secondPass)->toBe([]);
});

test('order-level shipping takes out included tax that does not apply to the order', function() {
    $method = Mockery::mock(ShippingMethodInterface::class);
    $method->shouldReceive('getId')->andReturn(null);
    $method->shouldReceive('getType')->andReturn('Third Party');
    $method->shouldReceive('getName')->andReturn('Third Party Flat Rate');
    $method->shouldReceive('getHandle')->andReturn('thirdPartyFlatRate');
    $method->shouldReceive('getIsEnabled')->andReturn(true);
    $method->shouldReceive('getMatchingShippingRule')->andReturn(null);
    $method->shouldReceive('getPriceForOrder')->andReturn(12.10);
    $method->shouldReceive('matchOrder')->andReturn(true);

    Event::listen(ShippingMethodsResolving::class, function(ShippingMethodsResolving $event) use ($method) {
        $event->shippingMethods->push($method);
    });

    $lineItem = new LineItem();
    $lineItem->qty = 1;
    $lineItem->setPrice(50);
    $lineItem->setIsShippable(true);

    $order = new Order();
    $order->shippingMethodHandle = 'thirdPartyFlatRate';
    $order->setLineItems([$lineItem]);

    $removal = new IncludedTaxRemoval();
    $removal->orderShippingRate = 0.21;
    $order->setIncludedTaxRemoval($removal);

    $adjustments = (new Shipping())->adjust($order);

    expect($adjustments)->toHaveCount(1);
    expect($adjustments[0]->amount)->toEqual(10.0);
});

test('a shipping rule’s quoted price matches what the adjuster charges after included tax removal', function() {
    $rule = Mockery::mock(ShippingRule::class)->makePartial();
    $rule->shouldReceive('getBaseRate')->andReturn(12.10);
    $rule->shouldReceive('getPercentageRate')->andReturn(0.2);
    $rule->shouldReceive('getPerItemRate')->andReturn(0.0);
    $rule->shouldReceive('getWeightRate')->andReturn(0.0);
    $rule->shouldReceive('getMinRate')->andReturn(0.0);
    $rule->shouldReceive('getMaxRate')->andReturn(0.0);
    $rule->shouldReceive('getDescription')->andReturn('');

    $method = Mockery::mock(ShippingMethod::class)->makePartial();
    $method->shouldReceive('getHandle')->andReturn('ruled');
    $method->shouldReceive('getName')->andReturn('Ruled');
    $method->shouldReceive('getIsEnabled')->andReturn(true);
    $method->shouldReceive('matchOrder')->andReturn(true);
    $method->shouldReceive('getMatchingShippingRule')->andReturn($rule);

    Event::listen(ShippingMethodsResolving::class, function(ShippingMethodsResolving $event) use ($method) {
        $event->shippingMethods->push($method);
    });

    $lineItem = new LineItem();
    $lineItem->qty = 1;
    $lineItem->setPrice(121);
    $lineItem->setIsShippable(true);

    $order = new Order();
    $order->shippingMethodHandle = 'ruled';
    $order->setLineItems([$lineItem]);

    // 21% comes out of the price and the order's base shipping, but not the line item's shipping.
    $removal = new IncludedTaxRemoval();
    $removal->addPriceRate($lineItem, 0.21);
    $removal->orderShippingRate = 0.21;
    $order->setIncludedTaxRemoval($removal);

    $charged = collect((new Shipping())->adjust($order))->sum('amount');

    // €12.10 base rate is €10 net, plus 20% of the €121 entered price.
    expect($charged)->toEqualWithDelta(34.20, 0.001);
    expect(app(ShippingMethods::class)->getPriceForOrder($method, $order))->toEqualWithDelta($charged, 0.001);
});

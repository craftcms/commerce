<?php

declare(strict_types=1);

use CraftCms\Commerce\Order\Elements\Order;
use CraftCms\Commerce\Shipping\Data\ShippingMethod;
use CraftCms\Commerce\Shipping\ShippingMethods;
use CraftCms\Commerce\Tests\Support\StoresFixture;

test('an order’s shipping methods come from its own store', function() {
    $stores = StoresFixture::seed();
    $method = new ShippingMethod(['storeId' => $stores->ukStore->id, 'name' => 'Royal Mail', 'handle' => 'royalMail', 'enabled' => true]);
    expect(app(ShippingMethods::class)->saveShippingMethod($method))->toBeTrue();

    $order = new Order(['storeId' => $stores->ukStore->id, 'shippingMethodHandle' => 'royalMail']);
    expect($order->getShippingMethod()?->id)->toBe($method->id);

    // Completed orders keep offering the store’s enabled methods, even ones that no longer match
    $order->isCompleted = true;
    expect($order->getAvailableShippingMethodOptions())->toHaveKey('royalMail');
});

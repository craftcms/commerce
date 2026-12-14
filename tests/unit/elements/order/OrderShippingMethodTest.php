<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\elements\order;

use Codeception\Test\Unit;
use craft\commerce\elements\Order;
use craft\commerce\models\ShippingMethod;
use craft\commerce\models\Store;
use craft\commerce\Plugin;
use craft\commerce\services\Stores;
use UnitTester;

/**
 * OrderShippingMethodTest
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.7.10
 */
class OrderShippingMethodTest extends Unit
{
    /**
     * @var UnitTester
     */
    protected UnitTester $tester;

    public function testShippingMethodsUseOrderStore(): void
    {
        $plugin = Plugin::getInstance();
        $stores = $plugin->getStores();

        $order = new Order();
        $order->storeId = $stores->getPrimaryStore()->id;
        $order->isCompleted = true;
        $order->shippingMethodHandle = 'courier';

        // Has no rules, so it doesn't match the order and is only listed because the order is completed.
        $shippingMethod = new ShippingMethod([
            'storeId' => $order->storeId,
            'name' => 'Courier',
            'handle' => 'courier',
            'enabled' => true,
        ]);
        self::assertTrue($plugin->getShippingMethods()->saveShippingMethod($shippingMethod));

        // The current site belongs to another store.
        $currentStore = new Store();
        $currentStore->id = 999;

        try {
            $plugin->set('stores', $this->make(Stores::class, [
                'getCurrentStore' => $currentStore,
            ]));

            self::assertArrayHasKey('courier', $order->getAvailableShippingMethodOptions());
            self::assertSame($shippingMethod->id, $order->getShippingMethod()?->id);
        } finally {
            $plugin->set('stores', $stores);
        }
    }
}

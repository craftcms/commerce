<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\controllers;

use Codeception\Stub\Expected;
use Codeception\Test\Unit;
use Craft;
use craft\commerce\base\ShippingMethodInterface;
use craft\commerce\base\ShippingRuleInterface;
use craft\commerce\controllers\OrdersController;
use craft\commerce\elements\Order;
use craft\commerce\events\RegisterAvailableShippingMethodsEvent;
use craft\commerce\helpers\Currency;
use craft\commerce\models\InventoryFulfillmentLevel;
use craft\commerce\models\Store;
use craft\commerce\Plugin;
use craft\commerce\services\Inventory;
use craft\commerce\services\ShippingMethods;
use craft\commerce\services\Stores;
use craft\elements\User;
use craft\helpers\Json;
use craft\web\Request;
use craftcommercetests\fixtures\CustomerFixture;
use craftcommercetests\fixtures\OrdersFixture;
use craftcommercetests\fixtures\PaymentCurrenciesFixture;
use Illuminate\Support\Collection;
use UnitTester;
use yii\base\Event;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * OrdersControllerTest
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.2.14
 */
class OrdersControllerTest extends Unit
{
    /**
     * @var UnitTester
     */
    protected UnitTester $tester;

    /**
     * @var  OrdersController
     */
    protected OrdersController $controller;

    /**
     * @var Request
     */
    protected Request $request;

    /**
     * @var bool
     */
    private bool $_enableCsrfProtection;

    /**
     * @return array
     */
    public function _fixtures(): array
    {
        return [
            'customer' => [
                'class' => CustomerFixture::class,
            ],
            'payment-currencies' => [
                'class' => PaymentCurrenciesFixture::class,
            ],
            'orders' => [
                'class' => OrdersFixture::class,
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    protected function _before(): void
    {
        parent::_before();

        // Mock admin user
        Craft::$app->getUser()->setIdentity(
            Craft::$app->getUsers()->getUserById('1')
        );
        Craft::$app->getUser()->getIdentity()->password = '$2y$13$tAtJfYFSRrnOkIbkruGGEu7TPh0Ixvxq0r.XgWqIgNWuWpxpA7SxK';

        $this->request = Craft::$app->getRequest();
        $this->request->enableCsrfValidation = false;
        // `OrdersController::init()` requires a control panel request
        $this->request->setIsCpRequest(true);
        $this->controller = new OrdersController('orders', Plugin::getInstance());

        // Control panel JSON responses add an `X-CSRF-Token` header, which needs request cookies
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $this->_enableCsrfProtection = $generalConfig->enableCsrfProtection;
        $generalConfig->enableCsrfProtection = false;
    }

    /**
     * @inheritDoc
     */
    protected function _after(): void
    {
        $this->request->setIsCpRequest(null);
        $this->request->getHeaders()->remove('X-Http-Method-Override');
        Craft::$app->getConfig()->getGeneral()->enableCsrfProtection = $this->_enableCsrfProtection;

        parent::_after();
    }

    public function testPurchasablesTable(): void
    {
        $this->request->getHeaders()->set('Accept', 'application/json');
        Craft::$app->getRequest()->setQueryParams(['siteId' => Craft::$app->getSites()->getPrimarySite()->id]);

        $response = $this->controller->runAction('purchasables-table');

        self::assertInstanceOf(Response::class, $response);

        self::assertArrayHasKey('pagination', $response->data);
        self::assertArrayHasKey('data', $response->data);

        self::assertSame(3, $response->data['pagination']['total']);
        self::assertCount(3, $response->data['data']);

        $purchasable = array_pop($response->data['data']);

        $keys = ['id', 'price', 'priceAsCurrency', 'description', 'sku', 'priceAsCurrency', 'isAvailable', 'detail'];
        foreach ($keys as $key) {
            self::assertArrayHasKey($key, $purchasable);
        }

        self::assertEquals('hct-blue', $purchasable['sku']);
    }

    public function testPurchasablesTableSort(): void
    {
        $this->request->getHeaders()->set('Accept', 'application/json');

        Craft::$app->getRequest()->setQueryParams([
            'sort' => 'sku|desc',
            'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
        ]);

        $response = $this->controller->runAction('purchasables-table');

        self::assertInstanceOf(Response::class, $response);

        $purchasable = array_pop($response->data['data']);

        self::assertEquals('hct-blue', $purchasable['sku']);
    }

    public function testCustomerSearch(): void
    {
        $this->request->getHeaders()->set('Accept', 'application/json');

        Craft::$app->getRequest()->setQueryParams(['query' => 'customer1']);
        $response = $this->controller->runAction('customer-search');

        self::assertEquals(200, $response->statusCode);
        self::assertIsArray($response->data);
        self::assertCount(1, $response->data);
        $customer = $response->data['customers'][0] ?? [];
        $keys = [
            'cpEditUrl',
            'email',
            'id',
            'photo',
            'status',
            'totalAddresses',
        ];

        foreach ($keys as $key) {
            self::assertArrayHasKey($key, $customer);
        }

        self::assertEquals('customer1@crafttest.com', $customer['email']);
    }

    public function testGetCustomerAddresses(): void
    {
        $customer = Craft::$app->getUsers()->getUserByUsernameOrEmail('customer1');
        self::assertNotNull($customer);

        $this->request->getHeaders()->set('Accept', 'application/json');
        $this->request->setQueryParams(['id' => $customer->id]);

        $response = $this->controller->runAction('get-customer-addresses');

        self::assertEquals(200, $response->statusCode);
        self::assertArrayHasKey('addresses', $response->data);
        self::assertArrayHasKey('total', $response->data);
    }

    /**
     * The site action route doesn't enforce `accessCp`, so the order editor's actions,
     * including the customer lookups that expose user records and address books,
     * must only be reachable from the control panel.
     */
    public function testRequiresCpRequest(): void
    {
        $this->request->setIsCpRequest(false);

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('Request must be a control panel request');
        new OrdersController('orders', Plugin::getInstance());
    }

    public function testGetIndexSourcesBadgeCounts(): void
    {
        $this->request->getHeaders()->set('Accept', 'application/json');

        $response = $this->controller->runAction('get-index-sources-badge-counts');

        self::assertEquals(200, $response->statusCode);
        self::assertIsArray($response->data);
        self::assertArrayHasKey('counts', $response->data);
        self::assertArrayHasKey('total', $response->data);
        self::assertCount(4, $response->data['counts']);

        $keys = ['orderStatusId', 'handle', 'orderCount'];
        foreach ($keys as $key) {
            self::assertArrayHasKey($key, array_shift($response->data['counts']));
        }
    }

    /**
     * @dataProvider paymentAmountDataUsesOrderStoreDataProvider
     */
    public function testPaymentAmountDataUsesOrderStore(string $paymentCurrency, string $paymentAmount, float $expected): void
    {
        $plugin = Plugin::getInstance();
        $stores = $plugin->getStores();
        $order = $this->tester->grabFixture('orders')->getElement('completed-new');

        // The current site belongs to a JPY store without the order's payment currencies.
        $currentStore = new Store();
        $currentStore->id = 999;
        $currentStore->setCurrency('JPY');

        $this->request->getHeaders()->set('Accept', 'application/json');
        $_SERVER['REQUEST_METHOD'] = 'POST';
        Craft::$app->getRequest()->setBodyParams([
            'orderId' => $order->id,
            'paymentCurrency' => $paymentCurrency,
            'paymentAmount' => $paymentAmount,
            'locale' => 'en-US',
        ]);

        try {
            $plugin->set('stores', $this->make(Stores::class, [
                'getCurrentStore' => $currentStore,
            ]));

            $response = $this->controller->runAction('payment-amount-data');
        } finally {
            $plugin->set('stores', $stores);
            unset($_SERVER['REQUEST_METHOD']);
        }

        self::assertSame(200, $response->statusCode);
        self::assertSame($expected, $response->data['baseCurrencyPaymentAmount']);
    }

    public function paymentAmountDataUsesOrderStoreDataProvider(): array
    {
        return [
            'other payment currency' => ['AUD', '13.00', 10.0],
            'order currency' => ['USD', '7.50', 7.5],
        ];
    }

    public function testUpdateOrderAddressRejectsInvalidAddressType(): void
    {
        $ordersFixture = $this->tester->grabFixture('orders');
        $order = $ordersFixture->getElement('completed-new');

        $this->request->getHeaders()->set('Accept', 'application/json');
        Craft::$app->getRequest()->setQueryParams([
            'orderId' => $order->id,
            'addressId' => 1,
            'addressType' => 'id',
        ]);

        $response = $this->controller->runAction('update-order-address');

        self::assertEquals(400, $response->statusCode);
        self::assertSame('Not a valid address type', $response->data['message']);
    }

    public function testUpdateOrderAddressRejectsUnknownOrder(): void
    {
        $this->request->getHeaders()->set('Accept', 'application/json');
        Craft::$app->getRequest()->setQueryParams([
            'orderId' => 999999,
            'addressId' => 1,
            'addressType' => 'shippingAddress',
        ]);

        $response = $this->controller->runAction('update-order-address');

        self::assertEquals(400, $response->statusCode);
        self::assertSame('Bad order ID.', $response->data['message']);
    }

    /**
     * A payment above the outstanding balance is capped, even when the current store’s currency has fewer decimals.
     */
    public function testPaymentAmountDataCapsPaymentUsingOrderCurrency(): void
    {
        $ordersFixture = $this->tester->grabFixture('orders');
        /** @var Order $order */
        $order = $ordersFixture->getElement('completed-new');

        $plugin = Plugin::getInstance();
        $stores = $plugin->getStores();

        // Same store, but with a currency that has no decimals
        $currentStore = clone $stores->getCurrentStore();
        $currentStore->setCurrency('JPY');

        try {
            $plugin->set('stores', $this->make(Stores::class, [
                'getCurrentStore' => $currentStore,
            ]));

            $outstandingBalance = Order::find()->id($order->id)->one()->getOutstandingBalance();
            $paymentAmount = $outstandingBalance + 0.4;
            self::assertSame(Currency::round($outstandingBalance, 'JPY'), Currency::round($paymentAmount, 'JPY'));

            $this->request->getHeaders()->set('Accept', 'application/json');
            $this->request->getHeaders()->set('X-Http-Method-Override', 'POST');
            $this->request->setBodyParams([
                'paymentCurrency' => $order->currency,
                'paymentAmount' => (string)$paymentAmount,
                'locale' => 'en-US',
                'orderId' => $order->id,
            ]);

            $response = $this->controller->runAction('payment-amount-data');
        } finally {
            $plugin->set('stores', $stores);
        }

        self::assertEquals(200, $response->statusCode);
        self::assertEqualsWithDelta($outstandingBalance, $response->data['baseCurrencyPaymentAmount'], 0.00001);
        self::assertNotEmpty($response->data['message']);
    }

    public function testGetShippingMethodOptionsReturnsOptions(): void
    {
        $ordersFixture = $this->tester->grabFixture('orders');
        $order = $ordersFixture->getElement('completed-new');

        $this->request->getHeaders()->set('Accept', 'application/json');
        $this->request->getHeaders()->set('X-Http-Method-Override', 'POST');
        $this->request->setRawBody(Json::encode($this->_buildOrderPayload($order)));

        $response = $this->controller->runAction('get-shipping-method-options');

        self::assertEquals(200, $response->statusCode);
        self::assertArrayHasKey('shippingMethodOptions', $response->data);
        self::assertNotEmpty($response->data['shippingMethodOptions']);

        $option = reset($response->data['shippingMethodOptions']);
        self::assertArrayHasKey('handle', $option);
        self::assertArrayHasKey('name', $option);
        self::assertArrayHasKey('matchesOrder', $option);
    }

    public function testGetShippingMethodOptionsInvalidOrderId(): void
    {
        $this->request->getHeaders()->set('Accept', 'application/json');
        $this->request->getHeaders()->set('X-Http-Method-Override', 'POST');
        $this->request->setRawBody(Json::encode(['order' => ['id' => 1]]));

        $response = $this->controller->runAction('get-shipping-method-options');

        self::assertEquals(400, $response->statusCode);
    }

    public function testGetShippingMethodOptionsIncludesCustomRuntimeMethod(): void
    {
        $ordersFixture = $this->tester->grabFixture('orders');
        $order = $ordersFixture->getElement('completed-new');

        $customMethod = new class() implements ShippingMethodInterface {
            public function getType(): string
            {
                return 'Custom';
            }
            public function getId(): ?int
            {
                return null;
            }
            public function getName(): string
            {
                return 'My Custom Carrier';
            }
            public function getHandle(): string
            {
                return 'myCustomCarrier';
            }
            public function getCpEditUrl(): string
            {
                return '';
            }
            public function getShippingRules(): Collection
            {
                return collect();
            }
            public function getIsEnabled(): bool
            {
                return true;
            }
            public function getPriceForOrder(Order $order): float
            {
                return 0.0;
            }
            public function getMatchingShippingRule(Order $order): ?ShippingRuleInterface
            {
                return null;
            }
            public function matchOrder(Order $order): bool
            {
                return true;
            }
        };

        Event::on(
            ShippingMethods::class,
            ShippingMethods::EVENT_REGISTER_AVAILABLE_SHIPPING_METHODS,
            $listener = function(RegisterAvailableShippingMethodsEvent $e) use ($customMethod) {
                $e->setShippingMethods($e->getShippingMethods()->push($customMethod));
            }
        );

        $this->request->getHeaders()->set('Accept', 'application/json');
        $this->request->getHeaders()->set('X-Http-Method-Override', 'POST');
        $this->request->setRawBody(Json::encode($this->_buildOrderPayload($order)));

        try {
            $response = $this->controller->runAction('get-shipping-method-options');
        } finally {
            Event::off(ShippingMethods::class, ShippingMethods::EVENT_REGISTER_AVAILABLE_SHIPPING_METHODS, $listener);
        }

        self::assertEquals(200, $response->statusCode);

        $options = $response->data['shippingMethodOptions'];
        self::assertArrayHasKey('myCustomCarrier', $options);
        self::assertEquals('My Custom Carrier', $options['myCustomCarrier']['name']);
        self::assertEquals('myCustomCarrier', $options['myCustomCarrier']['handle']);
    }

    public function testFulfillDeniedWithoutEditOrdersPermission(): void
    {
        $this->_mockInventory(fulfilledQuantity: 0, expectExecute: false);
        $this->_setOperator(['accessCp', 'commerce-manageOrders']);

        $this->expectException(ForbiddenHttpException::class);
        $this->_runFulfill(1);
    }

    public function testFulfillRejectsUnknownLineItem(): void
    {
        $this->_mockInventory(fulfilledQuantity: 0, expectExecute: false);

        $this->expectException(BadRequestHttpException::class);
        $this->_runFulfill(1, ['lineItemId' => 999999]);
    }

    public function testFulfillRejectsInventoryItemNotOnTheOrder(): void
    {
        $this->_mockInventory(fulfilledQuantity: 0, expectExecute: false);

        $this->expectException(BadRequestHttpException::class);
        $this->_runFulfill(1, ['inventoryItemId' => 999999]);
    }

    public function testFulfillRejectsUnfulfillingMoreThanFulfilled(): void
    {
        $this->_mockInventory(fulfilledQuantity: 2, expectExecute: false);

        $this->expectException(BadRequestHttpException::class);
        $this->_runFulfill(-3);
    }

    public function testFulfillRejectsFulfillingMoreThanCommitted(): void
    {
        // 5 committed and 10 in stock, so only the line item's limit rejects this
        $this->_mockInventory(fulfilledQuantity: 0, expectExecute: false);

        $this->expectException(BadRequestHttpException::class);
        $this->_runFulfill(6);
    }

    public function testFulfillWaitsForTheOrderLock(): void
    {
        $this->_mockInventory(fulfilledQuantity: 0, expectExecute: false);
        $this->_setOperator(['accessCp', 'commerce-manageOrders', 'commerce-editOrders']);
        $lockName = 'commerceOrderFulfillment:' . $this->_fulfillmentLevelIds()['orderId'];
        $mutex = Craft::$app->getMutex();
        self::assertTrue($mutex->acquire($lockName));

        try {
            $response = $this->_runFulfill(1);
        } finally {
            $mutex->release($lockName);
        }

        self::assertNotSame(200, $response->statusCode);
    }

    public function testFulfillRejectsRepeatedFulfillmentLevel(): void
    {
        $this->_mockInventory(fulfilledQuantity: 2, expectExecute: false);
        $ids = $this->_fulfillmentLevelIds();
        $row = [
            'quantity' => -2,
            'lineItemId' => $ids['lineItemId'],
            'inventoryItemId' => $ids['inventoryItemId'],
            'inventoryLocationId' => $ids['inventoryLocationId'],
        ];

        $this->request->getHeaders()->set('Accept', 'application/json');
        $this->request->getHeaders()->set('X-Http-Method-Override', 'POST');
        $this->request->setBodyParams(['fulfillment' => [$row, $row]]);

        $this->expectException(BadRequestHttpException::class);
        $this->controller->runAction('fulfill');
    }

    public function testFulfillAllowedWithEditOrdersPermission(): void
    {
        $this->_mockInventory(fulfilledQuantity: 0, expectExecute: true);
        $this->_setOperator(['accessCp', 'commerce-manageOrders', 'commerce-editOrders']);

        $response = $this->_runFulfill(1);

        self::assertSame(200, $response->statusCode);
    }

    public function testUnfulfillAllowedUpToFulfilledQuantity(): void
    {
        $this->_mockInventory(fulfilledQuantity: 2, expectExecute: true);
        $this->_setOperator(['accessCp', 'commerce-manageOrders', 'commerce-editOrders']);

        $response = $this->_runFulfill(-2);

        self::assertSame(200, $response->statusCode);
    }

    private function _fulfillmentLevelIds(): array
    {
        /** @var Order $order */
        $order = $this->tester->grabFixture('orders')->getElement('completed-new');
        $lineItem = $order->getLineItems()[0];

        return [
            'lineItemId' => $lineItem->id,
            'orderId' => $order->id,
            'inventoryItemId' => 1,
            'inventoryLocationId' => Plugin::getInstance()->getInventoryLocations()->getAllInventoryLocations()->first()->id,
        ];
    }

    private function _mockInventory(int $fulfilledQuantity, bool $expectExecute): void
    {
        $ids = $this->_fulfillmentLevelIds();
        $level = new InventoryFulfillmentLevel([
            'lineItemId' => $ids['lineItemId'],
            'orderId' => $ids['orderId'],
            'inventoryItemId' => $ids['inventoryItemId'],
            'inventoryLocationId' => $ids['inventoryLocationId'],
            'committedQuantity' => 5,
            'outstandingCommittedQuantity' => 5 - $fulfilledQuantity,
            'fulfilledQuantity' => $fulfilledQuantity,
        ]);

        Plugin::getInstance()->set('inventory', $this->make(Inventory::class, [
            'getInventoryFulfillmentLevels' => fn() => collect([$level]),
            'getFulfillableQuantity' => fn() => 10,
            'executeInventoryMovements' => $expectExecute ? Expected::once(true) : Expected::never(),
        ]));
    }

    private function _setOperator(array $permissions): void
    {
        /** @var User $operator */
        $operator = $this->tester->grabFixture('customer')->getElement('customer2');
        Craft::$app->getUserPermissions()->saveUserPermissions($operator->id, $permissions);
        Craft::$app->getUser()->setIdentity($operator);
    }

    private function _runFulfill(int $quantity, array $overrides = []): ?Response
    {
        $ids = $this->_fulfillmentLevelIds();

        $this->request->getHeaders()->set('Accept', 'application/json');
        $this->request->getHeaders()->set('X-Http-Method-Override', 'POST');
        $this->request->setBodyParams([
            'fulfillment' => [
                array_merge([
                    'quantity' => $quantity,
                    'lineItemId' => $ids['lineItemId'],
                    'inventoryItemId' => $ids['inventoryItemId'],
                    'inventoryLocationId' => $ids['inventoryLocationId'],
                ], $overrides),
            ],
        ]);

        return $this->controller->runAction('fulfill');
    }

    private function _buildOrderPayload(Order $order, array $overrides = []): array
    {
        return [
            'order' => array_merge([
                'id' => $order->id,
                'recalculationMode' => Order::RECALCULATION_MODE_ALL,
                'reference' => $order->reference,
                'customerId' => $order->getCustomerId(),
                'couponCode' => $order->couponCode,
                'isCompleted' => $order->isCompleted,
                'orderStatusId' => $order->orderStatusId,
                'orderSiteId' => $order->orderSiteId,
                'message' => $order->message,
                'shippingMethodHandle' => $order->shippingMethodHandle,
                'shippingMethodName' => $order->shippingMethodName,
                'notices' => [],
                'dateOrdered' => null,
                'lineItems' => [],
                'orderAdjustments' => [],
            ], $overrides),
        ];
    }
}

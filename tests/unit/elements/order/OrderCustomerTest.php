<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace unit\elements\order;

use Codeception\Test\Unit;
use Craft;
use craft\commerce\elements\Order;
use craft\commerce\enums\LineItemType;
use craft\commerce\models\LineItem;
use craft\commerce\Plugin;
use craft\commerce\services\Purchasables;
use craft\elements\User;
use craft\services\Deprecator;
use craft\web\Request;
use craftcommercetests\fixtures\OrdersFixture;
use UnitTester;
use yii\base\Exception;
use yii\base\InvalidConfigException;

/**
 * OrderCustomerTest
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.3.0
 */
class OrderCustomerTest extends Unit
{
    /**
     * @var UnitTester
     */
    protected $tester;

    /**
     * @return array
     */
    public function _fixtures(): array
    {
        return [
            'orders' => [
                'class' => OrdersFixture::class,
            ],
        ];
    }

    /**
     * @param string $email
     * @return void
     * @throws Exception
     * @throws InvalidConfigException
     * @dataProvider emailDataProvider
     */
    public function testSetEmail(string $email): void
    {
        \Craft::$app->set('deprecator', $this->make(Deprecator::class, [
            'log' => function(string $key, string $message, ?string $file = null, ?int $line = null) {
                self::once();
                self::assertEquals(Order::class . '::setEmail', $key);
            },
        ]));

        $order = new Order();
        $order->setEmail($email);

        self::assertEquals($email, $order->getEmail());
        self::assertNotNull($order->getCustomer());
        self::assertEquals($email, $order->getCustomer()->email);
    }

    /**
     * @return array[]
     */
    public function emailDataProvider(): array
    {
        return [
            'existing-credentialed-user' => ['email' => 'customer1@crafttest.com'],
            'existing-inactive-user' => ['email' => 'inactive.user@crafttest.com'],
        ];
    }

    /**
     * @param string $email
     * @return void
     * @dataProvider customerDataProvider
     */
    public function testSetCustomer(string $email): void
    {
        $user = \Craft::$app->getUsers()->getUserByUsernameOrEmail($email);
        $order = new Order();
        $order->setCustomer($user);

        self::assertEquals($email, $order->getEmail());
        self::assertNotNull($order->getCustomer());
        self::assertEquals($email, $order->getCustomer()->email);
        self::assertEquals($user->id, $order->getCustomer()->id);
        self::assertEquals($user->id, $order->getCustomerId());

        // Test remove customer
        $order->setCustomer();
        self::assertNull($order->getCustomer());
        self::assertNull($order->getCustomerId());
        self::assertNull($order->getEmail());
    }

    /**
     * @return array[]
     */
    public function customerDataProvider(): array
    {
        return [
            'existing-credentialed-user' => ['email' => 'customer1@crafttest.com'],
            'existing-inactive-user' => ['email' => 'inactive.user@crafttest.com'],
        ];
    }

    /**
     * @param bool $isSiteRequest
     * @param string|null $loggedInEmail `'order-manager'` for an admin who isn't the customer, `'cp-user'` for a non-customer without order permissions, `'manager-without-cp'` for one with "commerce-manageOrders" but not "accessCp"
     * @param bool $isCompleted
     * @param bool $expectCustomer
     * @return void
     * @dataProvider pricingCustomerDataProvider
     */
    public function testGetPricingCustomer(bool $isSiteRequest, ?string $loggedInEmail, bool $isCompleted, bool $expectCustomer): void
    {
        $customer = Craft::$app->getUsers()->getUserByUsernameOrEmail('customer1@crafttest.com');
        $order = new Order();
        $order->setCustomer($customer);
        $order->isCompleted = $isCompleted;

        $originalRequest = Craft::$app->getRequest();
        $originalIdentity = Craft::$app->getUser()->getIdentity();
        Craft::$app->set('request', $this->make(Request::class, [
            'getIsConsoleRequest' => false,
            'getIsSiteRequest' => $isSiteRequest,
            'getIsCpRequest' => !$isSiteRequest,
        ]));
        if ($loggedInEmail === 'order-manager') {
            $identity = clone Craft::$app->getUsers()->getUserByUsernameOrEmail('customer2@crafttest.com');
            $identity->admin = true;
        } elseif ($loggedInEmail === 'manager-without-cp') {
            // Has "commerce-manageOrders" but not "accessCp"
            $identity = $this->make(User::class, [
                'id' => Craft::$app->getUsers()->getUserByUsernameOrEmail('customer2@crafttest.com')->id,
                'can' => fn(string $permission) => $permission === 'commerce-manageOrders',
            ]);
        } elseif ($loggedInEmail === 'cp-user') {
            // A logged-in non-customer without "commerce-manageOrders", independent of the edition
            $identity = $this->make(User::class, [
                'id' => Craft::$app->getUsers()->getUserByUsernameOrEmail('customer2@crafttest.com')->id,
                'can' => fn(string $permission) => false,
            ]);
        } else {
            $identity = $loggedInEmail ? Craft::$app->getUsers()->getUserByUsernameOrEmail($loggedInEmail) : null;
        }
        Craft::$app->getUser()->setIdentity($identity);

        try {
            self::assertSame($customer->id, $order->getCustomer()?->id);
            self::assertSame($expectCustomer ? $customer->id : null, $order->getPricingCustomer()?->id);
        } finally {
            Craft::$app->getUser()->setIdentity($originalIdentity);
            Craft::$app->set('request', $originalRequest);
        }
    }

    /**
     * @return array[]
     */
    public function pricingCustomerDataProvider(): array
    {
        return [
            'site-guest-cart' => [true, null, false, false],
            'site-other-user-cart' => [true, 'customer2@crafttest.com', false, false],
            'site-customer-logged-in' => [true, 'customer1@crafttest.com', false, true],
            'site-guest-completed-order' => [true, null, true, true],
            'cp-guest' => [false, null, false, false],
            'cp-order-manager' => [false, 'order-manager', false, true],
            'cp-user-without-manage-orders' => [false, 'cp-user', false, false],
            'cp-order-manager-without-access-cp' => [false, 'manager-without-cp', false, false],
            'cp-customer-logged-in' => [false, 'customer1@crafttest.com', false, true],
        ];
    }

    /**
     * A customer without an account can't log in, so anyone could have entered their email address.
     *
     * @return void
     */
    public function testGetPricingCustomerForUncredentialedCustomer(): void
    {
        $customer = Craft::$app->getUsers()->getUserByUsernameOrEmail('inactive.user@crafttest.com');
        $order = new Order();
        $order->setCustomer($customer);

        $originalRequest = Craft::$app->getRequest();
        Craft::$app->set('request', $this->make(Request::class, [
            'getIsConsoleRequest' => false,
            'getIsSiteRequest' => true,
            'getIsCpRequest' => false,
        ]));

        try {
            self::assertNull($order->getPricingCustomer());
        } finally {
            Craft::$app->set('request', $originalRequest);
        }
    }

    /**
     * A cart whose customer isn't eligible for customer-specific pricing must be priced for guests,
     * not for whoever is logged in.
     *
     * @param string|null $loggedInEmail
     * @param string|null $customerEmail
     * @param int|false|null|string $expected `'customer'` for the customer's ID
     * @return void
     * @dataProvider lineItemForCustomerDataProvider
     */
    public function testLineItemPurchasableForCustomer(?string $loggedInEmail, ?string $customerEmail, int|false|null|string $expected): void
    {
        $users = Craft::$app->getUsers();
        $customer = $customerEmail ? $users->getUserByUsernameOrEmail($customerEmail) : null;
        $order = new Order();
        $order->setCustomer($customer);

        $lineItem = new LineItem();
        $lineItem->type = LineItemType::Purchasable;
        $lineItem->purchasableId = 1;
        $lineItem->setOrder($order);

        $captured = 'not called';
        $plugin = Plugin::getInstance();
        $originalPurchasables = $plugin->getPurchasables();
        $plugin->set('purchasables', $this->make(Purchasables::class, [
            'getPurchasableById' => function(int $purchasableId, ?int $siteId = null, int|false|null $forCustomer = null) use (&$captured) {
                $captured = $forCustomer;
                return null;
            },
        ]));

        $originalRequest = Craft::$app->getRequest();
        $originalIdentity = Craft::$app->getUser()->getIdentity();
        Craft::$app->set('request', $this->make(Request::class, [
            'getIsConsoleRequest' => false,
            'getIsSiteRequest' => true,
            'getIsCpRequest' => false,
        ]));
        Craft::$app->getUser()->setIdentity($loggedInEmail ? $users->getUserByUsernameOrEmail($loggedInEmail) : null);

        try {
            $lineItem->getPurchasable();
            self::assertSame($expected === 'customer' ? $customer->id : $expected, $captured);
        } finally {
            Craft::$app->getUser()->setIdentity($originalIdentity);
            Craft::$app->set('request', $originalRequest);
            $plugin->set('purchasables', $originalPurchasables);
        }
    }

    /**
     * @return array[]
     */
    public function lineItemForCustomerDataProvider(): array
    {
        return [
            'other-user-logged-in' => ['customer2@crafttest.com', 'customer1@crafttest.com', false],
            'guest' => [null, 'customer1@crafttest.com', false],
            'customer-logged-in' => ['customer1@crafttest.com', 'customer1@crafttest.com', 'customer'],
            'no-customer' => [null, null, null],
        ];
    }
}

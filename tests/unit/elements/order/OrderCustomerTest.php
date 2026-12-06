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
     * @param string|null $loggedInEmail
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
        ]));
        Craft::$app->getUser()->setIdentity($loggedInEmail ? Craft::$app->getUsers()->getUserByUsernameOrEmail($loggedInEmail) : null);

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
            'cp-request' => [false, null, false, true],
        ];
    }

    /**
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
        ]));

        try {
            self::assertSame($customer->id, $order->getPricingCustomer()?->id);
        } finally {
            Craft::$app->set('request', $originalRequest);
        }
    }
}

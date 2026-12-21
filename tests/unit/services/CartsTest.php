<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\services;

use Codeception\Test\Unit;
use Craft;
use craft\commerce\db\Table;
use craft\commerce\elements\Order;
use craft\commerce\errors\OrderCompletedException;
use craft\commerce\models\Transaction;
use craft\commerce\Plugin;
use craft\commerce\records\Transaction as TransactionRecord;
use craft\commerce\services\Carts;
use craft\commerce\services\Stores;
use craft\events\ModelEvent;
use craft\web\Request;
use craftcommercetests\fixtures\CustomerAddressFixture;
use craftcommercetests\fixtures\CustomerFixture;
use UnitTester;
use yii\base\Event;

/**
 * CartsTest.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.2.2
 */
class CartsTest extends Unit
{
    /**
     * @var UnitTester
     */
    protected UnitTester $tester;

    public function _fixtures(): array
    {
        return [
            'customer' => [
                'class' => CustomerFixture::class,
            ],
            'customerAddresses' => [
                'class' => CustomerAddressFixture::class,
            ],
        ];
    }

    /**
     * @param string $email
     * @param bool $autoSet
     * @param bool $hasBillingAddress
     * @param bool $hasShippingAddress
     * @return void
     * @throws \Throwable
     * @throws \craft\errors\ElementNotFoundException
     * @throws \yii\base\Exception
     * @throws \yii\base\InvalidConfigException
     * @throws \yii\base\UnknownPropertyException
     * @dataProvider getCartDataProvider
     */
    public function testGetCartAutoSetAddresses(string $email, bool $autoSet, bool $hasBillingAddress, bool $hasShippingAddress, bool $loggedIn): void
    {
        $cartNumber = Plugin::getInstance()->getCarts()->generateCartNumber();

        $store = Plugin::getInstance()->getStores()->getCurrentStore();
        Plugin::getInstance()->set('stores', $this->make(Stores::class, [
            'getStoreById' => function(int $id) use ($autoSet, $store) {
                $store->setAutoSetNewCartAddresses($autoSet);
                return $store;
            },
        ]));

        Plugin::getInstance()->set('carts', $this->make(Carts::class, [
            'getSessionCartNumber' => fn() => $cartNumber,
        ]));

        $user = Craft::$app->getUsers()->getUserByUsernameOrEmail($email);
        if ($loggedIn) {
            Craft::$app->getUser()->setIdentity($user);
            Craft::$app->getUser()->getIdentity()->password = $user->password;
        }

        $newCart = new Order();
        $newCart->setCustomer($user);
        $newCart->number = $cartNumber;
        Craft::$app->getElements()->saveElement($newCart, false);

        $cart = Plugin::getInstance()->getCarts()->getCart();

        if ($hasBillingAddress) {
            self::assertNotNull($cart->getBillingAddress());
        } else {
            self::assertNull($cart->getBillingAddress());
        }
        if ($hasShippingAddress) {
            self::assertNotNull($cart->getShippingAddress());
        } else {
            self::assertNull($cart->getShippingAddress());
        }

        Craft::$app->getElements()->deleteElement($newCart, true);
    }

    public function getCartDataProvider(): array
    {
        return [
            'inactive-user-no-auto-set-addresses' => ['inactive.user@crafttest.com', false, false, false, false],
            'inactive-user-auto-set-addresses' => ['inactive.user@crafttest.com', true, false, false, false],
            'logged-in-user-no-auto-set-addresses' => ['cred.user@crafttest.com', false, false, false, true],
            'logged-in-user-auto-set-addresses' => ['cred.user@crafttest.com', true, true, true, true],
        ];
    }

    /**
     * Tests that calling forgetCart() followed by getCart() in the same request returns a new
     * cart with a different number — verifying the fix in loadCookie() that respects the `false`
     * set by forgetCart() and prevents the cookie from restoring the forgotten cart.
     *
     * @see https://github.com/craftcms/commerce/issues/4279
     */
    public function testForgetCartPreventsCartRestoration(): void
    {
        $cartsService = Plugin::getInstance()->getCarts();

        // First call generates an in-memory cart number and returns a new cart.
        $initialCart = $cartsService->getCart();
        $originalNumber = $initialCart->number;

        // forgetCart() sets the private $_cartNumber sentinel to `false`.
        $cartsService->forgetCart();

        // A subsequent getCart() must generate a completely new number and return a fresh cart.
        $newCart = $cartsService->getCart();

        self::assertNotEquals(
            $originalNumber,
            $newCart->number,
            'After forgetCart(), getCart() should return a cart with a new number.',
        );
    }

    /**
     * Demonstrates that without the fix, a web request whose cookie still carries the forgotten
     * cart number causes getCart() to reuse that number — exactly as the old loadCookie() would
     * have behaved before the `$this->_cartNumber === false` guard was introduced.
     *
     * @see https://github.com/craftcms/commerce/issues/4279
     */
    public function testForgetCartWithRestoredCartNumberReturnsSameNumber(): void
    {
        $carts = Plugin::getInstance()->getCarts();

        // Get an initial cart and number.
        $initialCart = $carts->getCart();
        $originalNumber = $initialCart->number;

        // Forget the cart — $_cartNumber is now `false`.
        $carts->forgetCart();

        $cookieName = 'test_commerce_cart';
        $carts->cartCookie = ['name' => $cookieName];

        // Simulate the pre-fix state: set $_cartNumber to `null`.
        // In old code the `$this->_cartNumber === false` guard didn't exist, so even after
        // forgetCart() wrote `false`, loadCookie() would proceed and silently overwrite it
        // with whatever value was in the request cookie.
        $reflection = new \ReflectionClass($carts);
        $cartNumberProp = $reflection->getProperty('_cartNumber');
        $cartNumberProp->setAccessible(true);
        $cartNumberProp->setValue($carts, null);

        $requestCookies = new \yii\web\CookieCollection();
        $requestCookies->add(new \yii\web\Cookie([
            'name' => $cookieName,
            'value' => $originalNumber,
        ]));

        $originalRequest = \Craft::$app->getRequest();

        // Create a mock request class to return test data
        $requestMock = $this->make(Request::class, [
            'getIsConsoleRequest' => false,
            'getCookies' => $requestCookies,
        ]);

        Craft::$app->set('request', $requestMock);

        try {
            $restoredCart = $carts->getCart();

            self::assertEquals(
                $originalNumber,
                $restoredCart->number,
                'Without the false guard in loadCookie(), the request cookie restores the forgotten cart number.',
            );
        } finally {
            \Craft::$app->set('request', $originalRequest);
        }
    }

    public function testGetCartSwitchCustomer(): void
    {
        $cartNumber = Plugin::getInstance()->getCarts()->generateCartNumber();
        Plugin::getInstance()->set('carts', $this->make(Carts::class, [
            'getSessionCartNumber' => fn() => $cartNumber,
        ]));

        $inactiveUser = $this->tester->grabFixture('customer')->getElement('inactive-user');
        $credUser = $this->tester->grabFixture('customer')->getElement('credentialed-user');
        $originalIdentity = Craft::$app->getUser()->getIdentity();
        Craft::$app->getUser()->setIdentity($credUser);
        Craft::$app->getUser()->getIdentity()->password = $credUser->password;


        $order = new Order();
        $order->number = $cartNumber;
        $order->setCustomer($inactiveUser);

        Craft::$app->getElements()->saveElement($order, false);
        self::assertEquals($inactiveUser->id, $order->getCustomerId());

        $cart = Plugin::getInstance()->getCarts()->getCart();

        // assert customer has changed;
        self::assertNotEquals($inactiveUser->id, $cart->getCustomerId());
        self::assertEquals($credUser->id, $cart->getCustomerId());
        self::assertEquals($credUser->email, $cart->getEmail());

        // Reset data
        Craft::$app->getUser()->setIdentity($originalIdentity);
        Craft::$app->getElements()->deleteElement($cart, true);
    }

    /**
     * A credentialed user's cart must not be served to an anonymous visitor when the session
     * hasn't been authorized to use it (the default privacy guard).
     *
     * @see https://github.com/craftcms/commerce/issues/4225
     */
    public function testCredentialedCartForgottenForAnonymousWithoutAuthorization(): void
    {
        $cartNumber = Plugin::getInstance()->getCarts()->generateCartNumber();
        Plugin::getInstance()->set('carts', $this->make(Carts::class, [
            'getSessionCartNumber' => fn() => $cartNumber,
        ]));

        $credUser = $this->tester->grabFixture('customer')->getElement('credentialed-user');
        $originalIdentity = Craft::$app->getUser()->getIdentity();
        Craft::$app->getUser()->setIdentity(null);
        Craft::$app->getSession()->remove('commerce:anonymousCartWithCredentialedCustomer:' . $cartNumber);

        $order = new Order();
        $order->number = $cartNumber;
        $order->setCustomer($credUser);
        Craft::$app->getElements()->saveElement($order, false);

        try {
            $cart = Plugin::getInstance()->getCarts()->getCart();

            // The credentialed cart should have been forgotten, so a fresh anonymous cart is returned.
            self::assertNull($cart->getCustomerId());
        } finally {
            Craft::$app->getUser()->setIdentity($originalIdentity);
            Craft::$app->getElements()->deleteElement($order, true);
        }
    }

    /**
     * When a session has been authorized to use a cart (e.g. it was loaded via a valid load-cart
     * token), an anonymous visitor should be able to retrieve that credentialed user's cart.
     *
     * @see https://github.com/craftcms/commerce/issues/4225
     */
    public function testAuthorizedCredentialedCartServedToAnonymous(): void
    {
        $cartNumber = Plugin::getInstance()->getCarts()->generateCartNumber();
        Plugin::getInstance()->set('carts', $this->make(Carts::class, [
            'getSessionCartNumber' => fn() => $cartNumber,
        ]));

        $credUser = $this->tester->grabFixture('customer')->getElement('credentialed-user');
        $originalIdentity = Craft::$app->getUser()->getIdentity();
        Craft::$app->getUser()->setIdentity(null);

        $order = new Order();
        $order->number = $cartNumber;
        $order->setCustomer($credUser);
        Craft::$app->getElements()->saveElement($order, false);

        // Mirror what CartController::actionLoadCart() does after validating a token.
        Craft::$app->getSession()->set('commerce:anonymousCartWithCredentialedCustomer:' . $cartNumber, true);

        try {
            $cart = Plugin::getInstance()->getCarts()->getCart();

            // The cart is served as-is; the anonymous visitor doesn't take ownership.
            self::assertSame($cartNumber, $cart->number);
            self::assertEquals($credUser->id, $cart->getCustomerId());
        } finally {
            Craft::$app->getUser()->setIdentity($originalIdentity);
            Craft::$app->getSession()->remove('commerce:anonymousCartWithCredentialedCustomer:' . $cartNumber);
            Craft::$app->getElements()->deleteElement($cart, true);
        }
    }

    /**
     * When a logged-in user loads another credentialed user's cart via an authorized session,
     * the cart should be acquired to the logged-in user's account.
     *
     * @see https://github.com/craftcms/commerce/issues/4225
     */
    public function testAuthorizedCredentialedCartAcquiredByLoggedInUser(): void
    {
        $cartNumber = Plugin::getInstance()->getCarts()->generateCartNumber();
        Plugin::getInstance()->set('carts', $this->make(Carts::class, [
            'getSessionCartNumber' => fn() => $cartNumber,
        ]));

        $credUser = $this->tester->grabFixture('customer')->getElement('credentialed-user');
        $loadingUser = $this->tester->grabFixture('customer')->getElement('customer1');
        $originalIdentity = Craft::$app->getUser()->getIdentity();
        Craft::$app->getUser()->setIdentity($loadingUser);
        Craft::$app->getUser()->getIdentity()->password = $loadingUser->password;

        $order = new Order();
        $order->number = $cartNumber;
        $order->setCustomer($credUser);
        Craft::$app->getElements()->saveElement($order, false);
        self::assertEquals($credUser->id, $order->getCustomerId());

        // Mirror what CartController::actionLoadCart() does after validating a token.
        Craft::$app->getSession()->set('commerce:anonymousCartWithCredentialedCustomer:' . $cartNumber, true);

        try {
            $cart = Plugin::getInstance()->getCarts()->getCart();

            // The cart is retained and acquired to the logged-in user.
            self::assertSame($cartNumber, $cart->number);
            self::assertEquals($loadingUser->id, $cart->getCustomerId());
            self::assertEquals($loadingUser->email, $cart->getEmail());
        } finally {
            Craft::$app->getUser()->setIdentity($originalIdentity);
            Craft::$app->getSession()->remove('commerce:anonymousCartWithCredentialedCustomer:' . $cartNumber);
            Craft::$app->getElements()->deleteElement($cart, true);
        }
    }

    /**
     * Restoring a previous cart at login gives it a new number, so a session that knew the old number,
     * such as a guest who created the cart with the customer's email address, can't keep using it.
     */
    public function testRestorePreviousCartGivesItANewNumber(): void
    {
        $carts = Plugin::getInstance()->getCarts();
        $oldNumber = $carts->generateCartNumber();
        $sessionNumber = $carts->generateCartNumber();
        Plugin::getInstance()->set('carts', $this->make(Carts::class, [
            'getSessionCartNumber' => fn() => $sessionNumber,
        ]));

        $credUser = $this->tester->grabFixture('customer')->getElement('credentialed-user');
        $originalIdentity = Craft::$app->getUser()->getIdentity();

        $order = new Order();
        $order->number = $oldNumber;
        $order->setCustomer($credUser);
        Craft::$app->getElements()->saveElement($order, false);

        // The guest session that created the cart was authorized to keep using it.
        Craft::$app->getSession()->set('commerce:anonymousCartWithCredentialedCustomer:' . $oldNumber, true);

        try {
            Craft::$app->getUser()->setIdentity($credUser);
            Craft::$app->getUser()->getIdentity()->password = $credUser->password;
            Plugin::getInstance()->getCarts()->restorePreviousCartForCurrentUser();
            $cart = Plugin::getInstance()->getCarts()->getCart();

            // The customer gets the same cart under a new number.
            self::assertEquals($order->id, $cart->id);
            self::assertNotEquals($oldNumber, $cart->number);
            self::assertFalse(Order::find()->number($oldNumber)->status(null)->trashed(null)->exists());

            // The guest session holding the old number no longer reaches the customer's cart.
            Craft::$app->getUser()->setIdentity(null);
            Plugin::getInstance()->set('carts', $this->make(Carts::class, [
                'getSessionCartNumber' => fn() => $oldNumber,
            ]));
            $guestCart = Plugin::getInstance()->getCarts()->getCart();

            self::assertNotEquals($order->id, $guestCart->id);
            self::assertNull($guestCart->getCustomerId());
        } finally {
            Craft::$app->getUser()->setIdentity($originalIdentity);
            Craft::$app->getSession()->remove('commerce:anonymousCartWithCredentialedCustomer:' . $oldNumber);
            Craft::$app->getElements()->deleteElement($order, true);
            if (isset($guestCart) && $guestCart->id) {
                Craft::$app->getElements()->deleteElement($guestCart, true);
            }
        }
    }

    /**
     * A copy of the cart that another request loaded before the customer logged in must not put the old number back.
     * A payment that a gateway took or is processing keeps the order with the new number. Stale saves with no payment
     * to keep, such as checkout without payment or a free order, are rejected.
     *
     * @dataProvider staleCopyOfRestoredCartDataProvider
     */
    public function testStaleCopyOfRestoredCartKeepsTheNewNumber(string $action): void
    {
        $carts = Plugin::getInstance()->getCarts();
        $oldNumber = $carts->generateCartNumber();
        $sessionNumber = $carts->generateCartNumber();
        Plugin::getInstance()->set('carts', $this->make(Carts::class, [
            'getSessionCartNumber' => fn() => $sessionNumber,
        ]));

        $credUser = $this->tester->grabFixture('customer')->getElement('credentialed-user');
        $originalIdentity = Craft::$app->getUser()->getIdentity();

        $order = new Order();
        $order->number = $oldNumber;
        $order->setCustomer($credUser);
        Craft::$app->getElements()->saveElement($order, false);

        // The guest's request loaded the cart before the customer logged in, and saves after
        $guestCopy = Order::find()->id($order->id)->status(null)->one();

        try {
            Craft::$app->getUser()->setIdentity($credUser);
            Craft::$app->getUser()->getIdentity()->password = $credUser->password;
            Plugin::getInstance()->getCarts()->restorePreviousCartForCurrentUser();
            $newNumber = Plugin::getInstance()->getCarts()->getCart()->number;
            self::assertNotEquals($oldNumber, $newNumber);

            if (in_array($action, ['pay', 'processing', 'renumbered before completion'], true)) {
                if ($action === 'renumbered before completion') {
                    // Another login renumbers the cart again after the payment is saved, before the order is completed
                    $handler = function(ModelEvent $event) use ($guestCopy, &$handler, &$newNumber) {
                        if ($event->sender === $guestCopy) {
                            Event::off(Order::class, Order::EVENT_AFTER_SAVE, $handler);
                            $newNumber = Plugin::getInstance()->getCarts()->generateCartNumber();
                            Craft::$app->getDb()->createCommand()->update(Table::ORDERS, ['number' => $newNumber], ['id' => $guestCopy->id])->execute();
                        }
                    };
                    Event::on(Order::class, Order::EVENT_AFTER_SAVE, $handler);
                }

                // A gateway response saves the transaction, which records the payment or completes the order
                $transaction = new Transaction([
                    'orderId' => $order->id,
                    'hash' => md5(uniqid('', true)),
                    'type' => TransactionRecord::TYPE_PURCHASE,
                    'status' => $action === 'processing' ? TransactionRecord::STATUS_PROCESSING : TransactionRecord::STATUS_SUCCESS,
                    'amount' => 10,
                    'paymentAmount' => 10,
                    'paymentRate' => 1,
                    'currency' => 'USD',
                    'paymentCurrency' => 'USD',
                ]);
                $transaction->setOrder($guestCopy);
                self::assertTrue(Plugin::getInstance()->getTransactions()->saveTransaction($transaction, false));
                self::assertSame($newNumber, $guestCopy->number);
                self::assertTrue(Order::find()->id($order->id)->status(null)->one()->isCompleted);
            } else {
                if (in_array($action, ['save after another payment', 'free after another payment'], true)) {
                    // Another request recorded a payment and hasn't completed the order yet
                    Craft::$app->getDb()->createCommand()->insert(TransactionRecord::tableName(), [
                        'orderId' => $order->id,
                        'hash' => md5(uniqid('', true)),
                        'type' => TransactionRecord::TYPE_PURCHASE,
                        'status' => TransactionRecord::STATUS_SUCCESS,
                        'amount' => 10,
                        'paymentAmount' => 10,
                        'paymentRate' => 1,
                        'currency' => 'USD',
                        'paymentCurrency' => 'USD',
                    ])->execute();
                }

                // Stale saves without a payment to keep are rejected, including checkout without payment, free orders,
                // and other requests' saves
                try {
                    match ($action) {
                        'complete' => $guestCopy->markAsComplete(),
                        'free', 'free after another payment' => $guestCopy->updateOrderPaidInformation(),
                        'save', 'save after another payment' => Craft::$app->getElements()->saveElement($guestCopy, false),
                    };
                    self::fail('Expected an OrderCompletedException.');
                } catch (OrderCompletedException) {
                }
                self::assertFalse(Order::find()->id($order->id)->status(null)->one()->isCompleted);
            }

            self::assertFalse(Order::find()->number($oldNumber)->status(null)->trashed(null)->exists());
            self::assertSame($newNumber, Order::find()->id($order->id)->status(null)->one()->number);
        } finally {
            Craft::$app->getUser()->setIdentity($originalIdentity);
            Craft::$app->getElements()->deleteElement($order, true);
        }
    }

    public function staleCopyOfRestoredCartDataProvider(): array
    {
        return [
            'saving' => ['save'],
            'completing without payment' => ['complete'],
            'a free order' => ['free'],
            'saving after another request recorded a payment' => ['save after another payment'],
            'a free order after another request recorded a payment' => ['free after another payment'],
            'renumbered again before completion' => ['renumbered before completion'],
            'a successful payment' => ['pay'],
            'a processing payment' => ['processing'],
        ];
    }

    public function testPeekCartDoesNotStartCartSession(): void
    {
        $originalCarts = Plugin::getInstance()->getCarts();
        $cartNumber = $originalCarts->generateCartNumber();
        $cookieName = $originalCarts->cartCookie['name'];

        $order = new Order();
        $order->number = $cartNumber;
        Craft::$app->getElements()->saveElement($order, false);

        $carts = $this->make(Carts::class, [
            'setSessionCartNumber' => function() {
                self::fail('Peek cart retrieval should not update the cart session.');
            },
        ]);
        $carts->cartCookie = ['name' => $cookieName];
        Plugin::getInstance()->set('carts', $carts);

        $requestCookies = new \yii\web\CookieCollection();
        $requestCookies->add(new \yii\web\Cookie([
            'name' => $cookieName,
            'value' => $cartNumber,
        ]));
        $originalRequest = Craft::$app->getRequest();
        $requestMock = $this->make(Request::class, [
            'getCookies' => $requestCookies,
        ]);
        Craft::$app->set('request', $requestMock);

        try {
            $cart = Plugin::getInstance()->getCarts()->peekCart();

            self::assertNotNull($cart);
            self::assertSame($cartNumber, $cart->number);
        } finally {
            Craft::$app->set('request', $originalRequest);
            Craft::$app->getElements()->deleteElement($order, true);
        }
    }

    public function testPeekCartReturnsNullWithNoCookie(): void
    {
        $cookieName = Plugin::getInstance()->getCarts()->cartCookie['name'];

        $carts = $this->make(Carts::class);
        $carts->cartCookie = ['name' => $cookieName];
        Plugin::getInstance()->set('carts', $carts);

        $originalRequest = Craft::$app->getRequest();
        $requestMock = $this->make(Request::class, [
            'getCookies' => new \yii\web\CookieCollection(),
        ]);
        Craft::$app->set('request', $requestMock);

        try {
            $cart = Plugin::getInstance()->getCarts()->peekCart();
            self::assertNull($cart);
        } finally {
            Craft::$app->set('request', $originalRequest);
        }
    }
}

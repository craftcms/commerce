<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\services;

use Codeception\Test\Unit;
use Craft;
use craft\commerce\controllers\CartController;
use craft\commerce\elements\conditions\customers\CatalogPricingRuleCustomerCondition;
use craft\commerce\elements\conditions\customers\DiscountCustomerCondition;
use craft\commerce\elements\conditions\customers\ShippingMethodCustomerCondition;
use craft\commerce\elements\conditions\customers\ShippingRuleCustomerCondition;
use craft\commerce\elements\conditions\customers\SignedInConditionRule;
use craft\commerce\elements\conditions\orders\CustomerConditionRule;
use craft\commerce\elements\conditions\orders\DiscountOrderCondition;
use craft\commerce\elements\conditions\orders\GatewayOrderCondition;
use craft\commerce\elements\conditions\purchasables\SkuConditionRule;
use craft\commerce\elements\conditions\users\DiscountGroupConditionRule;
use craft\commerce\elements\conditions\variants\CatalogPricingRuleVariantCondition;
use craft\commerce\elements\Order;
use craft\commerce\elements\Variant;
use craft\commerce\models\CatalogPricingRule;
use craft\commerce\models\Discount;
use craft\commerce\models\Sale;
use craft\commerce\Plugin;
use craft\elements\conditions\users\GroupConditionRule;
use craft\elements\User;
use craftcommercetests\fixtures\CustomerFixture;
use craftcommercetests\fixtures\ProductFixture;

/**
 * Checks that prices and discounts reserved for a customer don’t apply to a guest
 * who made that customer the cart’s customer by entering their email address.
 *
 * `customer1@crafttest.com` is in user group 1002. `rad-hood` costs 123.99.
 */
class CustomerConditionLoginTest extends Unit
{
    private const GROUP_UID = 'usergroup-1002-------------------uid';
    private const MEMBER_EMAIL = 'customer1@crafttest.com';
    private const BASE_PRICE = 123.99;

    private array $_cleanup = [];

    public function _fixtures(): array
    {
        return [
            'products' => ['class' => ProductFixture::class],
            'customer' => ['class' => CustomerFixture::class],
        ];
    }

    protected function _before(): void
    {
        parent::_before();

        $request = Craft::$app->getRequest();
        $request->setIsCpRequest(false);
        $request->enableCsrfValidation = false;
        // Control panel JSON responses include a CSRF token header
        $request->cookieValidationKey = 'test';
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('X-Http-Method-Override', 'POST');
        Craft::$app->getUser()->setIdentity(null);
        $this->_resetCaches();
    }

    protected function _after(): void
    {
        foreach (array_reverse($this->_cleanup) as $cleanup) {
            $cleanup();
        }
        $this->_cleanup = [];

        Craft::$app->getRequest()->setIsCpRequest(false);
        Craft::$app->getUser()->setIdentity(null);
        Plugin::getInstance()->getCarts()->forgetCart();
        $this->_resetCaches();

        parent::_after();
    }

    /**
     * @dataProvider requireCustomerLoginDataProvider
     */
    public function testCatalogPricingRuleCustomerCondition(bool $requireCustomerLogin, float $expectedGuestTotal): void
    {
        $rule = Craft::createObject([
            'class' => CatalogPricingRule::class,
            'attributes' => [
                'name' => 'Group 1002 price',
                'storeId' => 1,
                'applyAmount' => -0.4,
                'requireCustomerLogin' => $requireCustomerLogin,
                'variantCondition' => Craft::$app->getConditions()->createCondition([
                    'class' => CatalogPricingRuleVariantCondition::class,
                    'conditionRules' => [
                        Craft::$app->getConditions()->createConditionRule(['type' => SkuConditionRule::class, 'value' => 'rad-hood']),
                    ],
                ]),
                'customerCondition' => Craft::$app->getConditions()->createCondition([
                    'class' => CatalogPricingRuleCustomerCondition::class,
                    'conditionRules' => [
                        Craft::$app->getConditions()->createConditionRule(['type' => GroupConditionRule::class, 'values' => [self::GROUP_UID]]),
                    ],
                ]),
            ],
        ]);
        self::assertTrue(Plugin::getInstance()->getCatalogPricingRules()->saveCatalogPricingRule($rule));
        Plugin::getInstance()->getCatalogPricing()->generateCatalogPrices();
        $this->_cleanup[] = function() use ($rule) {
            Plugin::getInstance()->getCatalogPricingRules()->deleteCatalogPricingRuleById($rule->id);
            Plugin::getInstance()->getCatalogPricing()->generateCatalogPrices();
        };

        $member = $this->_member();

        self::assertSame($expectedGuestTotal, $this->_guestCartTotal(self::MEMBER_EMAIL));
        self::assertSame($expectedGuestTotal, $this->_guestCartTotal(self::MEMBER_EMAIL, true));
        self::assertSame(74.39, $this->_loggedInCartTotal($member));
        self::assertSame(74.39, $this->_cpOrderTotal($member));

        // The control panel’s purchasable search prices purchasables for the order’s customer
        Craft::$app->getRequest()->setIsCpRequest(true);
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());
        self::assertSame(74.39, Variant::find()->sku('rad-hood')->forCustomer($member->id)->one()->getSalePrice());
    }

    /**
     * Prices fetched for a customer while they were a guest must not be reused once they log in.
     */
    public function testCachedPricesDependOnLogin(): void
    {
        $rule = Craft::createObject([
            'class' => CatalogPricingRule::class,
            'attributes' => [
                'name' => 'Group 1002 price',
                'storeId' => 1,
                'applyAmount' => -0.4,
                'requireCustomerLogin' => true,
                'variantCondition' => Craft::$app->getConditions()->createCondition([
                    'class' => CatalogPricingRuleVariantCondition::class,
                    'conditionRules' => [
                        Craft::$app->getConditions()->createConditionRule(['type' => SkuConditionRule::class, 'value' => 'rad-hood']),
                    ],
                ]),
                'customerCondition' => Craft::$app->getConditions()->createCondition([
                    'class' => CatalogPricingRuleCustomerCondition::class,
                    'conditionRules' => [
                        Craft::$app->getConditions()->createConditionRule(['type' => GroupConditionRule::class, 'values' => [self::GROUP_UID]]),
                    ],
                ]),
            ],
        ]);
        self::assertTrue(Plugin::getInstance()->getCatalogPricingRules()->saveCatalogPricingRule($rule));
        Plugin::getInstance()->getCatalogPricing()->generateCatalogPrices();
        $this->_cleanup[] = function() use ($rule) {
            Plugin::getInstance()->getCatalogPricingRules()->deleteCatalogPricingRuleById($rule->id);
            Plugin::getInstance()->getCatalogPricing()->generateCatalogPrices();
        };

        $member = $this->_member();
        $variantId = Variant::find()->sku('rad-hood')->one()->id;
        $purchasables = Plugin::getInstance()->getPurchasables();
        $catalogPricing = Plugin::getInstance()->getCatalogPricing();

        // A guest who entered the member’s email address
        self::assertSame(self::BASE_PRICE, $purchasables->getPurchasableById($variantId, null, $member->id)->getPrice());
        self::assertEquals(self::BASE_PRICE, $catalogPricing->getCatalogPrice($variantId, 1, $member->id));

        Craft::$app->getUser()->setIdentity($member);
        self::assertSame(74.39, $purchasables->getPurchasableById($variantId, null, $member->id)->getPrice());
        self::assertEquals(74.39, $catalogPricing->getCatalogPrice($variantId, 1, $member->id));
    }

    /**
     * A rule whose last matching customer leaves the group keeps its generated prices until prices
     * are regenerated, but guests must not see them.
     */
    public function testCatalogPricingRuleWithNoMatchingCustomers(): void
    {
        $rule = Craft::createObject([
            'class' => CatalogPricingRule::class,
            'attributes' => [
                'name' => 'Group 1002 price',
                'storeId' => 1,
                'applyAmount' => -0.4,
                'variantCondition' => Craft::$app->getConditions()->createCondition([
                    'class' => CatalogPricingRuleVariantCondition::class,
                    'conditionRules' => [
                        Craft::$app->getConditions()->createConditionRule(['type' => SkuConditionRule::class, 'value' => 'rad-hood']),
                    ],
                ]),
                'customerCondition' => Craft::$app->getConditions()->createCondition([
                    'class' => CatalogPricingRuleCustomerCondition::class,
                    'conditionRules' => [
                        Craft::$app->getConditions()->createConditionRule(['type' => GroupConditionRule::class, 'values' => [self::GROUP_UID]]),
                    ],
                ]),
            ],
        ]);
        self::assertTrue(Plugin::getInstance()->getCatalogPricingRules()->saveCatalogPricingRule($rule));
        Plugin::getInstance()->getCatalogPricing()->generateCatalogPrices();

        $member = $this->_member();
        $this->_cleanup[] = function() use ($rule, $member) {
            Craft::$app->getUsers()->assignUserToGroups($member->id, [1002]);
            Plugin::getInstance()->getCatalogPricingRules()->deleteCatalogPricingRuleById($rule->id);
            Plugin::getInstance()->getCatalogPricing()->generateCatalogPrices();
        };

        // The member is the only user in the group
        Craft::$app->getUsers()->assignUserToGroups($member->id, []);

        self::assertSame(self::BASE_PRICE, Variant::find()->sku('rad-hood')->forCustomer(false)->one()->getSalePrice());
        self::assertSame(self::BASE_PRICE, $this->_runCartRequests([])->getTotal());
    }

    /**
     * Discounts limit themselves to logged-in customers with the Match Customer “Signed In” rule.
     */
    public function testDiscountSignedInCustomerCondition(): void
    {
        $discount = new Discount([
            'name' => 'Signed in group discount',
            'storeId' => 1,
            'enabled' => true,
            'allPurchasables' => true,
            'allCategories' => true,
            'percentDiscount' => -0.4,
            'customerCondition' => Craft::$app->getConditions()->createCondition([
                'class' => DiscountCustomerCondition::class,
                'conditionRules' => [
                    Craft::$app->getConditions()->createConditionRule(['type' => SignedInConditionRule::class, 'value' => true]),
                    Craft::$app->getConditions()->createConditionRule(['type' => DiscountGroupConditionRule::class, 'values' => [self::GROUP_UID]]),
                ],
            ]),
        ]);
        self::assertTrue(Plugin::getInstance()->getDiscounts()->saveDiscount($discount), implode(' ', $discount->getErrorSummary(true)));
        $this->_cleanup[] = fn() => Plugin::getInstance()->getDiscounts()->deleteDiscountById($discount->id);

        $member = $this->_member();

        self::assertSame(self::BASE_PRICE, $this->_guestCartTotal(self::MEMBER_EMAIL));
        self::assertSame(74.39, $this->_loggedInCartTotal($member));

        // The rule matches customers with an account when a store admin edits the order
        self::assertSame(74.39, $this->_cpOrderTotal($member));
    }

    /**
     * @dataProvider requireCustomerLoginDataProvider
     */
    public function testGatewayCustomerConditionRule(bool $requireSignedIn): void
    {
        $member = $this->_member();
        $condition = Craft::$app->getConditions()->createCondition([
            'class' => GatewayOrderCondition::class,
            'conditionRules' => [
                ['class' => CustomerConditionRule::class, 'operator' => 'in', 'values' => [(string)$member->id], 'requireSignedIn' => $requireSignedIn],
            ],
        ]);
        self::assertSame($requireSignedIn, $condition->getConfig()['conditionRules'][0]['requireSignedIn']);

        $order = new Order(['storeId' => 1, 'customerId' => $member->id]);

        // A guest who entered the member’s email, on a site URL and on a control panel URL
        self::assertSame(!$requireSignedIn, $condition->matchElement($order));
        Craft::$app->getRequest()->setIsCpRequest(true);
        self::assertSame(!$requireSignedIn, $condition->matchElement($order));

        // A store manager editing the order in the control panel
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());
        self::assertTrue($condition->matchElement($order));
        Craft::$app->getRequest()->setIsCpRequest(false);

        // The member themselves
        Craft::$app->getUser()->setIdentity($member);
        self::assertTrue($condition->matchElement($order));
        Craft::$app->getUser()->setIdentity(null);

        // Completed orders keep matching, such as when a gateway webhook completes them
        $order->isCompleted = true;
        self::assertTrue($condition->matchElement($order));
    }

    public function testCustomerConditionRuleIgnoresSignedInOutsideGateways(): void
    {
        $member = $this->_member();
        $condition = Craft::$app->getConditions()->createCondition([
            'class' => DiscountOrderCondition::class,
            'storeId' => 1,
            'conditionRules' => [
                ['class' => CustomerConditionRule::class, 'operator' => 'in', 'values' => [(string)$member->id], 'requireSignedIn' => true],
            ],
        ]);

        self::assertArrayNotHasKey('requireSignedIn', $condition->getConfig()['conditionRules'][0]);
        self::assertTrue($condition->matchElement(new Order(['storeId' => 1, 'customerId' => $member->id])));
    }

    /**
     * @dataProvider shippingCustomerConditionDataProvider
     */
    public function testShippingCustomerConditionSignedIn(string $conditionClass): void
    {
        $condition = Craft::$app->getConditions()->createCondition([
            'class' => $conditionClass,
            'conditionRules' => [
                ['class' => SignedInConditionRule::class, 'value' => true],
            ],
        ]);
        // Rules that aren’t selectable are dropped
        self::assertCount(1, $condition->getConditionRules());

        $member = $this->_member();
        self::assertFalse($condition->matchElement($member));

        Craft::$app->getUser()->setIdentity($member);
        self::assertTrue($condition->matchElement($member));
    }

    public function shippingCustomerConditionDataProvider(): array
    {
        return [
            'shipping method' => [ShippingMethodCustomerCondition::class],
            'shipping rule' => [ShippingRuleCustomerCondition::class],
        ];
    }

    public function testSaleUserGroups(): void
    {
        $sale = new Sale([
            'name' => 'Group 1002 sale',
            'apply' => 'byPercent',
            'applyAmount' => -0.4,
            'allGroups' => false,
            'allCategories' => true,
            'enabled' => true,
        ]);
        $sale->setUserGroupIds([1002]);
        $sale->setPurchasableIds([Variant::find()->sku('rad-hood')->one()->id]);
        self::assertTrue(Plugin::getInstance()->getSales()->saveSale($sale));
        $this->_cleanup[] = fn() => Plugin::getInstance()->getSales()->deleteSaleById($sale->id);

        $member = $this->_member();

        self::assertSame(self::BASE_PRICE, $this->_guestCartTotal(self::MEMBER_EMAIL));
        self::assertSame(self::BASE_PRICE, $this->_guestCartTotal(self::MEMBER_EMAIL, true));
        self::assertSame(74.39, $this->_loggedInCartTotal($member));
        self::assertSame(74.39, $this->_cpOrderTotal($member));
    }

    public function requireCustomerLoginDataProvider(): array
    {
        return [
            'login required' => [true, self::BASE_PRICE],
            'login not required' => [false, 74.39],
        ];
    }

    private function _member(): User
    {
        return Craft::$app->getUsers()->getUserByUsernameOrEmail(self::MEMBER_EMAIL);
    }

    /**
     * Adds rad-hood to a guest cart with the given email, then returns the cart total from a second request.
     */
    private function _guestCartTotal(string $email, bool $cpUrl = false): float
    {
        // Cart actions allow anonymous requests, so a guest can also send them to control panel URLs
        Craft::$app->getRequest()->setIsCpRequest($cpUrl);
        $cart = $this->_runCartRequests(['email' => $email]);
        Craft::$app->getRequest()->setIsCpRequest(false);

        self::assertTrue(Craft::$app->getUser()->getIsGuest());
        self::assertSame($this->_member()->id, $cart->getCustomer()?->id);

        return $cart->getTotal();
    }

    private function _loggedInCartTotal(User $user): float
    {
        Craft::$app->getUser()->setIdentity($user);
        $cart = $this->_runCartRequests([]);
        Craft::$app->getUser()->setIdentity(null);

        self::assertSame($user->id, $cart->getCustomer()?->id);

        return $cart->getTotal();
    }

    /**
     * Creates an order for the customer on a control panel request, as `OrdersController::actionCreate()` does,
     * then adds the item and recalculates it, as the order edit page does.
     */
    private function _cpOrderTotal(User $customer): float
    {
        Craft::$app->getRequest()->setIsCpRequest(true);
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());

        $order = new Order([
            'number' => Plugin::getInstance()->getCarts()->generateCartNumber(),
            'origin' => Order::ORIGIN_CP,
            'storeId' => 1,
            'customer' => $customer,
        ]);
        self::assertTrue(Craft::$app->getElements()->saveElement($order, false));
        $this->_cleanup[] = fn() => Craft::$app->getElements()->deleteElement($order, true);

        $order->addLineItem(Plugin::getInstance()->getLineItems()->create($order, [
            'purchasableId' => Variant::find()->sku('rad-hood')->one()->id,
        ]));
        $order->recalculate();

        Craft::$app->getRequest()->setIsCpRequest(false);
        Craft::$app->getUser()->setIdentity(null);
        $this->_resetCaches();

        return $order->getTotal();
    }

    private function _runCartRequests(array $params): Order
    {
        $plugin = Plugin::getInstance();
        $request = Craft::$app->getRequest();
        $this->_resetCaches();

        $request->setBodyParams(['purchasableId' => Variant::find()->sku('rad-hood')->one()->id, 'qty' => 1] + $params);
        (new CartController('cart', $plugin))->runAction('update-cart');

        // A second request loads the saved cart with fresh line items
        $this->_resetCaches();
        $request->setBodyParams(['clearNotices' => 1]);
        (new CartController('cart', $plugin))->runAction('update-cart');

        $cart = $plugin->getCarts()->getCart();
        $this->_cleanup[] = function() use ($cart) {
            Craft::$app->getElements()->deleteElement($cart, true);
        };
        $plugin->getCarts()->forgetCart();
        $this->_resetCaches();

        return $cart;
    }

    private function _resetCaches(): void
    {
        (fn() => $this->_cart = null)->call(Plugin::getInstance()->getCarts());
        (fn() => $this->_purchasableById = null)->call(Plugin::getInstance()->getPurchasables());
    }
}

<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\controllers;

use Codeception\Test\Unit;
use Craft;
use craft\commerce\controllers\DiscountsController;
use craft\commerce\controllers\PaymentCurrenciesController;
use craft\commerce\controllers\ShippingCategoriesController;
use craft\commerce\controllers\ShippingMethodsController;
use craft\commerce\controllers\ShippingRulesController;
use craft\commerce\controllers\ShippingZonesController;
use craft\commerce\controllers\TaxRatesController;
use craft\commerce\controllers\TaxZonesController;
use craft\commerce\db\Table;
use craft\commerce\models\Discount;
use craft\commerce\models\PaymentCurrency;
use craft\commerce\models\ShippingAddressZone;
use craft\commerce\models\ShippingCategory;
use craft\commerce\models\ShippingMethod;
use craft\commerce\models\ShippingRule;
use craft\commerce\models\TaxAddressZone;
use craft\commerce\models\TaxRate;
use craft\commerce\Plugin;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Json;
use craftcommercetests\fixtures\StoreFixture;
use UnitTester;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;

/**
 * Checks that a user who can only manage one store can't change another store's records.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.7.10
 */
class StoreAccessControllersTest extends Unit
{
    /**
     * @var UnitTester
     */
    protected UnitTester $tester;

    private int $ownStoreId;
    private int $otherStoreId;

    public function _fixtures(): array
    {
        return [
            'stores' => [
                'class' => StoreFixture::class,
            ],
        ];
    }

    protected function _before(): void
    {
        parent::_before();

        $stores = Plugin::getInstance()->getStores();
        $this->ownStoreId = $stores->getPrimaryStore()->id;
        $this->otherStoreId = $stores->getStoreByHandle('euStore')->id;

        // Records are created as an admin; requests are then made as a manager of the primary store only
        Craft::$app->getUser()->setIdentity(Craft::$app->getUsers()->getUserById(1));

        $request = Craft::$app->getRequest();
        $request->enableCsrfValidation = false;
        $request->headers->set('X-Http-Method-Override', 'POST');
        $request->headers->set('Accept', 'application/json');
    }

    public function testShippingRulesOfAnotherStoreCantBeChanged(): void
    {
        $otherMethod = $this->_createShippingMethod($this->otherStoreId);
        $otherRule1 = $this->_createShippingRule($otherMethod);
        $otherRule2 = $this->_createShippingRule($otherMethod);
        $ownMethod = $this->_createShippingMethod($this->ownStoreId);
        $ownRule = $this->_createShippingRule($ownMethod);
        $before = $this->_shippingRuleRows($otherMethod);

        $this->_loginOwnStoreManager();

        $this->_assertRefused(ForbiddenHttpException::class, ShippingRulesController::class, 'delete', ['id' => $otherRule1]);
        $this->_assertRefused(ForbiddenHttpException::class, ShippingRulesController::class, 'reorder', ['ids' => Json::encode([$ownRule, $otherRule2, $otherRule1])]);
        $this->_assertRefused(BadRequestHttpException::class, ShippingRulesController::class, 'reorder', ['ids' => Json::encode([$ownRule, [$otherRule2, $otherRule1]])]);
        // Editing another store's rule, whether its own store or the manager's store is posted
        $this->_assertRefused(ForbiddenHttpException::class, ShippingRulesController::class, 'save', $this->_shippingRuleParams($otherRule1, $otherMethod, $this->otherStoreId));
        $this->_assertRefused(NotFoundHttpException::class, ShippingRulesController::class, 'save', $this->_shippingRuleParams($otherRule1, $ownMethod, $this->ownStoreId));
        // Adding or duplicating a rule onto another store's shipping method
        $this->_assertRefused(NotFoundHttpException::class, ShippingRulesController::class, 'save', $this->_shippingRuleParams(null, $otherMethod, $this->ownStoreId));
        $this->_assertRefused(NotFoundHttpException::class, ShippingRulesController::class, 'duplicate', $this->_shippingRuleParams($ownRule, $otherMethod, $this->ownStoreId));

        self::assertSame($before, $this->_shippingRuleRows($otherMethod));

        // The manager's own rules still work, including string IDs from the reorder table
        $this->_runAction(ShippingRulesController::class, 'save', $this->_shippingRuleParams($ownRule, $ownMethod, $this->ownStoreId, 'Renamed'));
        self::assertSame('Renamed', (new Query())->select('name')->from(Table::SHIPPINGRULES)->where(['id' => $ownRule])->scalar());
        $this->_runAction(ShippingRulesController::class, 'reorder', ['ids' => Json::encode([(string)$ownRule])]);
        $this->_runAction(ShippingRulesController::class, 'delete', ['id' => $ownRule]);
        self::assertFalse((new Query())->from(Table::SHIPPINGRULES)->where(['id' => $ownRule])->exists());
    }

    public function testTaxRateOfAnotherStoreCantBeMovedOrDeleted(): void
    {
        $otherRate = $this->_createTaxRate($this->otherStoreId, 0.19);
        $before = $this->_row(Table::TAXRATES, $otherRate);

        $this->_loginOwnStoreManager();

        // Posting the manager's own store with another store's tax rate ID
        $this->_assertRefused(NotFoundHttpException::class, TaxRatesController::class, 'save', $this->_taxRateParams($otherRate, $this->ownStoreId, '0'));
        // Deleting it while the current site belongs to the manager's store
        $this->_assertRefused(ForbiddenHttpException::class, TaxRatesController::class, 'delete', ['id' => $otherRate]);

        self::assertEquals($before, $this->_row(Table::TAXRATES, $otherRate));
    }

    public function testTaxRateOfOwnStoreCanStillBeSaved(): void
    {
        $ownRate = $this->_createTaxRate($this->ownStoreId, 0.1);

        $this->_loginOwnStoreManager();
        $this->_runAction(TaxRatesController::class, 'save', $this->_taxRateParams($ownRate, $this->ownStoreId, '20'));

        self::assertEquals(0.2, (float)(new Query())->select('rate')->from(Table::TAXRATES)->where(['id' => $ownRate])->scalar());
    }

    public function testShippingMethodOfAnotherStoreCantBeMoved(): void
    {
        $otherMethod = $this->_createShippingMethod($this->otherStoreId);
        $before = $this->_row(Table::SHIPPINGMETHODS, $otherMethod);

        $this->_loginOwnStoreManager();
        $this->_assertRefused(NotFoundHttpException::class, ShippingMethodsController::class, 'save', [
            'shippingMethodId' => $otherMethod,
            'storeId' => $this->ownStoreId,
            'name' => 'Moved',
            'handle' => 'moved',
            'enabled' => '0',
        ]);

        self::assertEquals($before, $this->_row(Table::SHIPPINGMETHODS, $otherMethod));
    }

    public function testOtherSettingsOfAnotherStoreCantBeMoved(): void
    {
        $plugin = Plugin::getInstance();

        $shippingZone = new ShippingAddressZone(['name' => 'Other zone', 'storeId' => $this->otherStoreId]);
        self::assertTrue($plugin->getShippingZones()->saveShippingZone($shippingZone), Json::encode($shippingZone->getErrors()));

        $taxZone = new TaxAddressZone(['name' => 'Other tax zone', 'storeId' => $this->otherStoreId]);
        self::assertTrue($plugin->getTaxZones()->saveTaxZone($taxZone), Json::encode($taxZone->getErrors()));

        $shippingCategory = new ShippingCategory(['name' => 'Other category', 'handle' => 'otherCategory', 'storeId' => $this->otherStoreId]);
        self::assertTrue($plugin->getShippingCategories()->saveShippingCategory($shippingCategory), Json::encode($shippingCategory->getErrors()));

        $currency = new PaymentCurrency(['iso' => 'GBP', 'rate' => 2, 'storeId' => $this->otherStoreId]);
        self::assertTrue($plugin->getPaymentCurrencies()->savePaymentCurrency($currency), Json::encode($currency->getErrors()));

        // Each case posts another store's record ID with the manager's own store
        $cases = [
            [ShippingZonesController::class, Table::SHIPPINGZONES, $shippingZone->id, ['shippingZoneId' => $shippingZone->id, 'name' => 'Moved']],
            [TaxZonesController::class, Table::TAXZONES, $taxZone->id, ['taxZoneId' => $taxZone->id, 'name' => 'Moved']],
            [ShippingCategoriesController::class, Table::SHIPPINGCATEGORIES, $shippingCategory->id, ['shippingCategoryId' => $shippingCategory->id, 'name' => 'Moved', 'handle' => 'moved']],
            [PaymentCurrenciesController::class, Table::PAYMENTCURRENCIES, $currency->id, ['currencyId' => $currency->id, 'iso' => 'GBP', 'rate' => '3']],
        ];

        $this->_loginOwnStoreManager();

        foreach ($cases as [$controllerClass, $table, $id, $params]) {
            $before = $this->_row($table, $id);

            $this->_assertRefused(NotFoundHttpException::class, $controllerClass, 'save', $params + ['storeId' => $this->ownStoreId]);

            self::assertEquals($before, $this->_row($table, $id), "$controllerClass changed another store’s record");
            self::assertEquals($this->otherStoreId, $before['storeId']);
        }
    }

    public function testDiscountsOfAnotherStoreCantBeChanged(): void
    {
        $otherDiscount = new Discount(['name' => 'Other discount', 'storeId' => $this->otherStoreId, 'enabled' => true]);
        self::assertTrue(Plugin::getInstance()->getDiscounts()->saveDiscount($otherDiscount), Json::encode($otherDiscount->getErrors()));
        $before = $this->_row(Table::DISCOUNTS, $otherDiscount->id);

        $this->_loginOwnStoreManager();

        $this->_assertRefused(NotFoundHttpException::class, DiscountsController::class, 'save', [
            'id' => $otherDiscount->id,
            'storeId' => $this->ownStoreId,
            'name' => 'Moved',
            'enabled' => '0',
        ]);
        $this->_assertRefused(ForbiddenHttpException::class, DiscountsController::class, 'reorder', ['ids' => Json::encode([$otherDiscount->id]), 'startPosition' => 1]);
        $this->_assertRefused(ForbiddenHttpException::class, DiscountsController::class, 'delete', ['id' => $otherDiscount->id]);

        self::assertEquals($before, $this->_row(Table::DISCOUNTS, $otherDiscount->id));
    }

    public function testMovingADiscountToAPageOnlyShiftsItsOwnStore(): void
    {
        $discounts = Plugin::getInstance()->getDiscounts();
        $sortOrders = [];
        foreach ([[$this->ownStoreId, 1], [$this->ownStoreId, 2], [$this->otherStoreId, 1], [$this->otherStoreId, 2]] as [$storeId, $sortOrder]) {
            $discount = new Discount(['name' => 'Discount', 'storeId' => $storeId, 'enabled' => true]);
            self::assertTrue($discounts->saveDiscount($discount), Json::encode($discount->getErrors()));
            $sortOrders[$discount->id] = $sortOrder;
        }

        // Set the sort orders once all are saved, since saveDiscount() renumbers its store's discounts
        foreach ($sortOrders as $id => $sortOrder) {
            Craft::$app->getDb()->createCommand()->update(Table::DISCOUNTS, ['sortOrder' => $sortOrder], ['id' => $id])->execute();
        }
        $ids = array_keys($sortOrders);
        [$own1, $own2, $other1, $other2] = $ids;

        $this->_loginOwnStoreManager();

        // Moving the manager's first discount to page 2 (one per page) used to shift every store's second discount
        $this->_runAction(DiscountsController::class, 'move-to-page', ['id' => $own1, 'page' => 2, 'perPage' => 1]);

        $sortOrders = (new Query())->select(['sortOrder'])->from(Table::DISCOUNTS)->where(['id' => $ids])->indexBy('id')->column();
        self::assertEquals(2, $sortOrders[$own1]);
        self::assertEquals(1, $sortOrders[$own2]);
        self::assertEquals(1, $sortOrders[$other1]);
        self::assertEquals(2, $sortOrders[$other2]);

        $this->_assertRefused(ForbiddenHttpException::class, DiscountsController::class, 'move-to-page', ['id' => $other1, 'page' => 2, 'perPage' => 1]);
    }

    private function _loginOwnStoreManager(): void
    {
        $user = new User(['username' => 'ownStoreManager', 'email' => 'own-store-manager@example.com']);
        self::assertTrue(Craft::$app->getElements()->saveElement($user, false));

        $siteUids = Plugin::getInstance()->getStores()->getStoreById($this->ownStoreId)->getSites()->map(fn($site) => "editSite:$site->uid")->all();
        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, array_merge([
            'accessCp',
            'accessPlugin-commerce',
            'commerce-manageStoreSettings',
            'commerce-manageShipping',
            'commerce-manageTaxes',
            'commerce-managePaymentCurrencies',
            'commerce-managePromotions',
            'commerce-createDiscounts',
            'commerce-editDiscounts',
            'commerce-deleteDiscounts',
        ], $siteUids));

        Craft::$app->getUser()->setIdentity(Craft::$app->getUsers()->getUserById($user->id));

        $storeIds = Plugin::getInstance()->getStores()->getStoresByUserId($user->id)->map(fn($store) => $store->id)->values()->all();
        self::assertSame([$this->ownStoreId], $storeIds);
    }

    private function _runAction(string $controllerClass, string $action, array $params): mixed
    {
        Craft::$app->getRequest()->setBodyParams($params);
        $controller = new $controllerClass('store-access-test', Plugin::getInstance());

        return $controller->runAction($action);
    }

    private function _assertRefused(string $exceptionClass, string $controllerClass, string $action, array $params): void
    {
        try {
            $this->_runAction($controllerClass, $action, $params);
        } catch (\Throwable $e) {
            self::assertInstanceOf($exceptionClass, $e, "$controllerClass::$action threw " . $e::class . ': ' . $e->getMessage());
            return;
        }

        self::fail("$controllerClass::$action wasn’t refused for " . Json::encode($params));
    }

    private function _row(string $table, int $id): array|false
    {
        return (new Query())->from($table)->where(['id' => $id])->one();
    }

    private function _createTaxRate(int $storeId, float $rate): int
    {
        $taxRate = new TaxRate(['name' => 'VAT', 'code' => 'VAT' . $storeId, 'rate' => $rate, 'storeId' => $storeId, 'taxable' => 'order_total_price', 'enabled' => true]);
        self::assertTrue(Plugin::getInstance()->getTaxRates()->saveTaxRate($taxRate), Json::encode($taxRate->getErrors()));

        return $taxRate->id;
    }

    private function _taxRateParams(int $id, int $storeId, string $rate): array
    {
        return [
            'taxRateId' => $id,
            'storeId' => $storeId,
            'name' => 'VAT',
            'code' => 'VAT' . $storeId,
            'rate' => $rate,
            'taxable' => 'order_total_price',
            'enabled' => '1',
        ];
    }

    private function _createShippingMethod(int $storeId): int
    {
        $method = new ShippingMethod(['name' => 'Method', 'handle' => 'method' . $storeId . uniqid(), 'storeId' => $storeId, 'enabled' => true]);
        self::assertTrue(Plugin::getInstance()->getShippingMethods()->saveShippingMethod($method), Json::encode($method->getErrors()));

        return $method->id;
    }

    private function _createShippingRule(int $methodId): int
    {
        $rule = new ShippingRule([
            'name' => 'Rule',
            'methodId' => $methodId,
            'enabled' => true,
            'baseRate' => 5,
            'perItemRate' => 0,
            'weightRate' => 0,
            'percentageRate' => 0,
            'minRate' => 0,
            'maxRate' => 0,
        ]);
        self::assertTrue(Plugin::getInstance()->getShippingRules()->saveShippingRule($rule), Json::encode($rule->getErrors()));

        return $rule->id;
    }

    private function _shippingRuleParams(?int $ruleId, int $methodId, int $storeId, string $name = 'Changed'): array
    {
        return [
            'id' => $ruleId,
            'storeId' => $storeId,
            'methodId' => $methodId,
            'name' => $name,
            'enabled' => '1',
            'baseRate' => ['value' => 0],
            'perItemRate' => ['value' => 0],
            'weightRate' => ['value' => 0],
            'percentageRate' => 0,
            'minRate' => ['value' => 0],
            'maxRate' => ['value' => 0],
            'ruleCategories' => [],
        ];
    }

    private function _shippingRuleRows(int $methodId): array
    {
        return (new Query())
            ->select(['id', 'name', 'priority', 'baseRate'])
            ->from(Table::SHIPPINGRULES)
            ->where(['methodId' => $methodId])
            ->orderBy(['id' => SORT_ASC])
            ->all();
    }
}

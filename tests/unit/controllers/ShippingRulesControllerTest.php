<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\controllers;

use Codeception\Test\Unit;
use Craft;
use craft\commerce\controllers\ShippingRulesController;
use craft\commerce\db\Table;
use craft\commerce\models\ShippingMethod;
use craft\commerce\models\ShippingRule;
use craft\commerce\Plugin;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\ArrayHelper;
use craft\helpers\Json;
use craft\web\Request;
use craftcommercetests\fixtures\CustomerFixture;
use craftcommercetests\fixtures\ShippingFixture;
use craftcommercetests\fixtures\ShippingMethodsFixture;
use UnitTester;
use yii\base\InvalidRouteException;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;

/**
 * ShippingRulesControllerTest
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.4
 */
class ShippingRulesControllerTest extends Unit
{
    /**
     * @var UnitTester
     */
    protected UnitTester $tester;

    /**
     * @var  ShippingRulesController
     */
    protected ShippingRulesController $controller;

    /**
     * @var Request
     */
    protected Request $request;

    /**
     * @return array
     */
    public function _fixtures(): array
    {
        return [
            'shippingMethods' => [
                'class' => ShippingMethodsFixture::class,
            ],
            'shipping' => [
                'class' => ShippingFixture::class,
            ],
            'customer' => [
                'class' => CustomerFixture::class,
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

        $this->controller = new ShippingRulesController('shippingRules', Plugin::getInstance());
        $this->request = Craft::$app->getRequest();
        $this->request->enableCsrfValidation = false;
    }

    /**
     * @return void
     * @throws InvalidRouteException
     */
    public function testReorder(): void
    {
        $this->request->headers->set('Accept', 'application/json');
        $this->request->headers->set('X-Http-Method-Override', 'POST');
        $shippingFixture = $this->tester->grabFixture('shipping');

        $ids = [$shippingFixture->data['us-only-2']['id'], $shippingFixture->data['us-only']['id']];
        $this->request->setBodyParams(['ids' => Json::encode($ids)]);

        $response = $this->controller->runAction('reorder');

        self::assertEquals(200, $response->statusCode);
        self::assertIsArray($response->data);
        self::assertEmpty($response->data);

        // Check rules have been reordered
        $results = (new Query())
            ->from(Table::SHIPPINGRULES)
            ->select(['id'])
            ->where(['id' => $ids])
            ->orderBy(['priority' => SORT_ASC])
            ->column();

        self::assertEquals($ids, $results);
    }

    /**
     * @return void
     * @throws InvalidRouteException
     */
    public function testSave(): void
    {
        $this->request->headers->set('X-Http-Method-Override', 'POST');
        $shippingFixture = $this->tester->grabFixture('shipping');
        $rule = $shippingFixture->data['us-only'];
        $methodsFixture = $this->tester->grabFixture('shippingMethods');
        $method = ArrayHelper::firstWhere($methodsFixture->data, 'id', $rule['methodId']);
        $newName = $rule['name'] . ' saved';

        $this->request->setBodyParams([
            'id' => $rule['id'],
            'storeId' => $method['storeId'],
            'name' => $newName,
            'methodId' => $rule['methodId'],
            'enabled' => $rule['enabled'],
            'orderConditionFormula' => '',
            'baseRate' => ['value' => 0],
            'perItemRate' => ['value' => 0],
            'weightRate' => ['value' => 0],
            'percentageRate' => 0,
            'minRate' => ['value' => 0],
            'maxRate' => ['value' => 0],
            'ruleCategories' => [],
            'orderCondition' => null,
        ]);

        $this->controller->runAction('save');

        // Check rules have been reordered
        $result = (new Query())
            ->from(Table::SHIPPINGRULES)
            ->select(['name'])
            ->where(['id' => $rule['id']])
            ->scalar();

        self::assertEquals($newName, $result);
    }

    /**
     * @return void
     * @throws InvalidRouteException
     */
    public function testDeleteAjax(): void
    {
        // Test Ajax delete
        $this->request->headers->set('X-Requested-With', 'XMLHttpRequest');
        $this->request->headers->set('Accept', 'application/json');
        $this->request->headers->set('X-Http-Method-Override', 'POST');
        $shippingFixture = $this->tester->grabFixture('shipping');

        $this->request->setBodyParams(['id' => $shippingFixture->data['us-only']['id']]);

        $response = $this->controller->runAction('delete');

        self::assertEquals(200, $response->statusCode);
        self::assertIsArray($response->data);
        self::assertEmpty($response->data);
    }

    /**
     * @return void
     * @throws InvalidRouteException
     */
    public function testDelete(): void
    {
        $originalEdition = Plugin::getInstance()->edition;

        $this->request->headers->set('X-Http-Method-Override', 'POST');
        $shippingFixture = $this->tester->grabFixture('shipping');

        $this->request->setBodyParams(['id' => $shippingFixture->data['us-only-2']['id']]);

        $this->controller->runAction('delete');

        self::assertFalse(false, (new Query())
            ->from(Table::SHIPPINGRULES)
            ->select(['name'])
            ->where(['id' => $shippingFixture->data['us-only-2']['id']])
            ->exists());

        Plugin::getInstance()->edition = $originalEdition;
    }

    /**
     * @return void
     * @throws InvalidRouteException
     */
    public function testDuplicate(): void
    {
        $this->request->headers->set('X-Http-Method-Override', 'POST');
        $shippingFixture = $this->tester->grabFixture('shipping');
        $rule = $shippingFixture->data['us-only'];
        $methodsFixture = $this->tester->grabFixture('shippingMethods');
        $method = ArrayHelper::firstWhere($methodsFixture->data, 'id', $rule['methodId']);

        $this->request->setBodyParams([
            'id' => $rule['id'],
            'storeId' => $method['storeId'],
            'name' => $rule['name'],
            'methodId' => $rule['methodId'],
            'enabled' => $rule['enabled'],
            'orderConditionFormula' => '',
            'baseRate' => ['value' => 0],
            'perItemRate' => ['value' => 0],
            'weightRate' => ['value' => 0],
            'percentageRate' => 0,
            'minRate' => ['value' => 0],
            'maxRate' => ['value' => 0],
            'ruleCategories' => [],
            'orderCondition' => null,
        ]);

        $this->controller->runAction('duplicate');

        // Check rules have been reordered
        $result = (new Query())
            ->from(Table::SHIPPINGRULES)
            ->select(['id'])
            ->where(['name' => $rule['name']])
            ->count();

        self::assertEquals(2, $result);
    }

    /**
     * A shipping manager who can only edit the primary store's site can still save that store's rules.
     */
    public function testSaveAllowedForOwnStoreRule(): void
    {
        $this->_actAsPrimaryStoreManager();
        $this->request->headers->set('X-Http-Method-Override', 'POST');
        $rule = $this->tester->grabFixture('shipping')->data['us-only'];
        $newName = $rule['name'] . ' saved by store manager';

        $this->request->setBodyParams($this->_ruleParams($rule['id'], 1, $rule['methodId'], $newName));

        $this->controller->runAction('save');

        self::assertSame($newName, (new Query())
            ->from(Table::SHIPPINGRULES)
            ->select(['name'])
            ->where(['id' => $rule['id']])
            ->scalar());
    }

    /**
     * Posting an allowed store ID must not let the user overwrite a rule that belongs to another store.
     */
    public function testSaveRefusedForOtherStoreRule(): void
    {
        [, $ukRule] = $this->_createUkStoreRule();
        $usRule = $this->tester->grabFixture('shipping')->data['us-only'];
        $this->_actAsPrimaryStoreManager();
        $this->request->headers->set('X-Http-Method-Override', 'POST');

        $this->request->setBodyParams($this->_ruleParams($ukRule->id, 1, $usRule['methodId'], 'Overwritten'));

        try {
            $this->controller->runAction('save');
            self::fail('Saving another store’s shipping rule should be refused.');
        } catch (NotFoundHttpException) {
        }

        self::assertSame('UK Rule', (new Query())
            ->from(Table::SHIPPINGRULES)
            ->select(['name'])
            ->where(['id' => $ukRule->id])
            ->scalar());
    }

    /**
     * A new rule can't be attached to another store's shipping method.
     */
    public function testSaveRejectsShippingMethodFromAnotherStore(): void
    {
        [$ukMethod] = $this->_createUkStoreRule();
        $this->_actAsPrimaryStoreManager();
        $this->request->headers->set('X-Http-Method-Override', 'POST');

        $this->request->setBodyParams($this->_ruleParams(null, 1, $ukMethod->id, 'Injected rule'));

        $this->expectException(NotFoundHttpException::class);
        $this->controller->runAction('save');
    }

    /**
     * The store ID posted with a rule must be one the user can manage.
     */
    public function testDuplicateForbiddenForOtherStoreId(): void
    {
        [$ukMethod] = $this->_createUkStoreRule();
        $this->_actAsPrimaryStoreManager();
        $this->request->headers->set('X-Http-Method-Override', 'POST');

        $this->request->setBodyParams($this->_ruleParams(null, $ukMethod->storeId, $ukMethod->id, 'Injected rule'));

        $this->expectException(ForbiddenHttpException::class);
        $this->controller->runAction('duplicate');
    }

    public function testDeleteForbiddenForOtherStoreRule(): void
    {
        [, $ukRule] = $this->_createUkStoreRule();
        $this->_actAsPrimaryStoreManager();
        $this->request->headers->set('X-Requested-With', 'XMLHttpRequest');
        $this->request->headers->set('Accept', 'application/json');
        $this->request->headers->set('X-Http-Method-Override', 'POST');

        $this->request->setBodyParams(['id' => $ukRule->id]);

        try {
            $this->controller->runAction('delete');
            self::fail('Deleting another store’s shipping rule should be forbidden.');
        } catch (ForbiddenHttpException) {
        }

        self::assertTrue((new Query())
            ->from(Table::SHIPPINGRULES)
            ->where(['id' => $ukRule->id])
            ->exists());
    }

    /**
     * A reorder list containing any rule from another store is rejected before anything is reordered.
     */
    public function testReorderForbiddenWithOtherStoreRule(): void
    {
        [, $ukRule] = $this->_createUkStoreRule();

        // An allowed rule goes first, with a priority that reordering it to the first position would change
        $usRule = new ShippingRule([
            'name' => 'US Rule',
            'methodId' => $this->tester->grabFixture('shipping')->data['us-only']['methodId'],
            'storeId' => 1,
            'priority' => 7,
            'enabled' => true,
            'baseRate' => 0,
            'perItemRate' => 0,
            'weightRate' => 0,
            'percentageRate' => 0,
            'minRate' => 0,
            'maxRate' => 0,
        ]);
        self::assertTrue(Plugin::getInstance()->getShippingRules()->saveShippingRule($usRule, false));
        $usRuleId = $usRule->id;

        $priorities = (new Query())
            ->from(Table::SHIPPINGRULES)
            ->select(['id', 'priority'])
            ->where(['id' => [$usRuleId, $ukRule->id]])
            ->pairs();
        $this->_actAsPrimaryStoreManager();
        $this->request->headers->set('Accept', 'application/json');
        $this->request->headers->set('X-Http-Method-Override', 'POST');

        $this->request->setBodyParams(['ids' => Json::encode([$usRuleId, $ukRule->id])]);

        try {
            $this->controller->runAction('reorder');
            self::fail('Reordering another store’s shipping rules should be forbidden.');
        } catch (ForbiddenHttpException) {
        }

        self::assertEquals($priorities, (new Query())
            ->from(Table::SHIPPINGRULES)
            ->select(['id', 'priority'])
            ->where(['id' => [$usRuleId, $ukRule->id]])
            ->pairs());
    }

    /**
     * A nested ID can't pass the access check under one ID and reorder another.
     */
    public function testReorderRejectsNestedIds(): void
    {
        [, $ukRule] = $this->_createUkStoreRule();
        $ukPriority = (new Query())
            ->from(Table::SHIPPINGRULES)
            ->select(['priority'])
            ->where(['id' => $ukRule->id])
            ->scalar();
        $this->_actAsPrimaryStoreManager();
        $this->request->headers->set('Accept', 'application/json');
        $this->request->headers->set('X-Http-Method-Override', 'POST');

        $this->request->setBodyParams(['ids' => Json::encode([[$ukRule->id]])]);

        try {
            $this->controller->runAction('reorder');
            self::fail('Nested shipping rule IDs should be rejected.');
        } catch (BadRequestHttpException) {
        }

        self::assertEquals($ukPriority, (new Query())
            ->from(Table::SHIPPINGRULES)
            ->select(['priority'])
            ->where(['id' => $ukRule->id])
            ->scalar());
    }

    /**
     * Logs in a non-admin shipping manager who can only edit the primary store's site.
     */
    private function _actAsPrimaryStoreManager(): void
    {
        /** @var User $user */
        $user = $this->tester->grabFixture('customer')->getElement('customer2');

        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, [
            'accessCp',
            'accessPlugin-commerce',
            'commerce-manageStoreSettings',
            'commerce-manageShipping',
            'editSite:' . Craft::$app->getSites()->getSiteById(1)->uid,
        ]);

        Craft::$app->getUser()->setIdentity(Craft::$app->getUsers()->getUserById($user->id));
        $this->controller = new ShippingRulesController('shippingRules', Plugin::getInstance());

        $allowedStoreIds = Plugin::getInstance()->getStores()->getStoresByUserId($user->id)->map(fn($store) => $store->id)->all();
        self::assertSame([1], array_values($allowedStoreIds));
    }

    /**
     * @return array{ShippingMethod, ShippingRule}
     */
    private function _createUkStoreRule(): array
    {
        $ukStore = Plugin::getInstance()->getStores()->getStoreByHandle('ukStore');

        $method = new ShippingMethod([
            'name' => 'UK Shipping',
            'handle' => 'ukShipping',
            'storeId' => $ukStore->id,
            'enabled' => true,
        ]);
        self::assertTrue(Plugin::getInstance()->getShippingMethods()->saveShippingMethod($method));

        $rule = new ShippingRule([
            'name' => 'UK Rule',
            'methodId' => $method->id,
            // Not 1, so a reorder to the first position is detectable
            'priority' => 5,
            'storeId' => $ukStore->id,
            'enabled' => true,
            'baseRate' => 0,
            'perItemRate' => 0,
            'weightRate' => 0,
            'percentageRate' => 0,
            'minRate' => 0,
            'maxRate' => 0,
        ]);
        self::assertTrue(Plugin::getInstance()->getShippingRules()->saveShippingRule($rule, false));

        return [$method, $rule];
    }

    private function _ruleParams(?int $id, ?int $storeId, ?int $methodId, string $name): array
    {
        return [
            'id' => $id,
            'storeId' => $storeId,
            'name' => $name,
            'methodId' => $methodId,
            'enabled' => true,
            'orderConditionFormula' => '',
            'baseRate' => ['value' => 0],
            'perItemRate' => ['value' => 0],
            'weightRate' => ['value' => 0],
            'percentageRate' => 0,
            'minRate' => ['value' => 0],
            'maxRate' => ['value' => 0],
            'ruleCategories' => [],
            'orderCondition' => null,
        ];
    }
}

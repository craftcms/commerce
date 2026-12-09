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
use craft\commerce\controllers\SalesController;
use craft\commerce\db\Table;
use craft\commerce\Plugin;
use craft\commerce\services\Sales;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Json;
use craft\web\Request;
use craftcommercetests\fixtures\CustomerFixture;
use craftcommercetests\fixtures\DiscountsFixture;
use craftcommercetests\fixtures\SalesFixture;
use UnitTester;
use yii\web\ForbiddenHttpException;

/**
 * Checks that sale and discount mutations require the nested edit permissions,
 * not only `commerce-managePromotions`.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class PromotionsPermissionsTest extends Unit
{
    private const VIEWER_PERMISSIONS = [
        'accessCp',
        'accessPlugin-commerce',
        'commerce-manageStoreSettings',
        'commerce-managePromotions',
    ];

    /**
     * @var UnitTester
     */
    protected UnitTester $tester;

    /**
     * @var Request
     */
    protected Request $request;

    private Sales $_originalSalesService;

    public function _fixtures(): array
    {
        return [
            'customer' => [
                'class' => CustomerFixture::class,
            ],
            'sales' => [
                'class' => SalesFixture::class,
            ],
            'discounts' => [
                'class' => DiscountsFixture::class,
            ],
        ];
    }

    protected function _before(): void
    {
        parent::_before();

        $this->request = Craft::$app->getRequest();
        $this->request->enableCsrfValidation = false;
        $this->request->headers->set('Accept', 'application/json');
        $this->request->headers->set('X-Http-Method-Override', 'POST');

        // The store fixtures add more stores, which would make SalesController refuse every request
        // before its permission checks. Only sales eligibility is stubbed; the sale mutations stay real.
        $this->_originalSalesService = Plugin::getInstance()->getSales();
        Plugin::getInstance()->set('sales', $this->make(Sales::class, [
            'canUseSales' => true,
        ]));
    }

    protected function _after(): void
    {
        Plugin::getInstance()->set('sales', $this->_originalSalesService);
        parent::_after();
    }

    public function testSaleReorderDeniedWithoutEditSales(): void
    {
        $ids = $this->_reversedSaleIds();
        $before = $this->_saleOrder();
        $this->_actAs(self::VIEWER_PERMISSIONS);
        $this->request->setBodyParams(['ids' => Json::encode($ids)]);

        $this->_assertForbidden(fn() => $this->_salesController()->runAction('reorder'));
        self::assertSame($before, $this->_saleOrder());
    }

    public function testSaleReorderAllowedWithEditSales(): void
    {
        $ids = $this->_reversedSaleIds();
        $this->_actAs([...self::VIEWER_PERMISSIONS, 'commerce-editSales']);
        $this->request->setBodyParams(['ids' => Json::encode($ids)]);

        $response = $this->_salesController()->runAction('reorder');

        self::assertSame(200, $response->statusCode);
        self::assertSame($ids, $this->_saleOrder());
    }

    public function testAddPurchasableToSaleDeniedWithoutEditSales(): void
    {
        $sales = $this->tester->grabFixture('sales')->data;
        $sale = $sales['percentageSale'];
        $before = $this->_salePurchasableIds($sale['id']);
        $newIds = array_values(array_diff($this->_salePurchasableIds($sales['allRelationships']['id']), $before));
        self::assertNotEmpty($newIds, 'The fixture needs a purchasable that is not already in the sale.');
        $this->_actAs(self::VIEWER_PERMISSIONS);
        $this->request->setBodyParams([
            'ids' => $newIds,
            'saleId' => $sale['id'],
        ]);

        $this->_assertForbidden(fn() => $this->_salesController()->runAction('add-purchasable-to-sale'));
        self::assertSame($before, $this->_salePurchasableIds($sale['id']));
    }

    public function testDiscountReorderDeniedWithoutEditDiscounts(): void
    {
        $this->_actAs(self::VIEWER_PERMISSIONS);
        $id = $this->tester->grabFixture('discounts')->data['discount_with_coupon']['id'];
        $this->request->setBodyParams(['ids' => Json::encode([$id]), 'startPosition' => 5]);

        $this->_assertForbidden(fn() => $this->_discountsController()->runAction('reorder'));
    }

    public function testDiscountMoveToPageDeniedWithoutEditDiscounts(): void
    {
        $this->_actAs(self::VIEWER_PERMISSIONS);
        $id = $this->tester->grabFixture('discounts')->data['discount_with_coupon']['id'];
        $this->request->setBodyParams(['id' => $id, 'page' => 2, 'perPage' => 1]);

        $this->_assertForbidden(fn() => $this->_discountsController()->runAction('move-to-page'));
    }

    public function testDiscountReorderAllowedWithEditDiscounts(): void
    {
        $id = $this->tester->grabFixture('discounts')->data['discount_with_coupon']['id'];
        $this->_actAs([...self::VIEWER_PERMISSIONS, 'commerce-editDiscounts', ...$this->_discountStoreSitePermissions($id)]);
        self::assertNotSame(7, $this->_discountSortOrder($id));
        $this->request->setBodyParams(['ids' => Json::encode([$id]), 'startPosition' => 7]);

        $response = $this->_discountsController()->runAction('reorder');

        self::assertSame(200, $response->statusCode);
        self::assertSame(7, $this->_discountSortOrder($id));
    }

    /**
     * Reordering a discount also requires access to its store, which comes from editing one of the store's sites.
     */
    private function _discountStoreSitePermissions(int $discountId): array
    {
        $storeId = (int)(new Query())
            ->from(Table::DISCOUNTS)
            ->select(['storeId'])
            ->where(['id' => $discountId])
            ->scalar();

        return Plugin::getInstance()->getStores()->getStoreById($storeId)->getSites()
            ->map(fn($site) => "editSite:$site->uid")
            ->all();
    }

    private function _discountSortOrder(int $discountId): int
    {
        return (int)(new Query())
            ->from(Table::DISCOUNTS)
            ->select(['sortOrder'])
            ->where(['id' => $discountId])
            ->scalar();
    }

    private function _actAs(array $permissions): void
    {
        /** @var User $user */
        $user = $this->tester->grabFixture('customer')->getElement('customer2');
        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, $permissions);
        Craft::$app->getUser()->setIdentity($user);
    }

    private function _salesController(): SalesController
    {
        return new SalesController('sales', Plugin::getInstance());
    }

    private function _discountsController(): DiscountsController
    {
        return new DiscountsController('discounts', Plugin::getInstance());
    }

    private function _assertForbidden(callable $fn): void
    {
        try {
            $fn();
        } catch (ForbiddenHttpException) {
            self::assertTrue(true);
            return;
        }

        self::fail('Expected a ForbiddenHttpException.');
    }

    private function _reversedSaleIds(): array
    {
        return array_reverse($this->_saleOrder());
    }

    private function _saleOrder(): array
    {
        $data = $this->tester->grabFixture('sales')->data;

        return array_map('intval', (new Query())
            ->from(Table::SALES)
            ->select(['id'])
            ->where(['id' => [$data['percentageSale']['id'], $data['allRelationships']['id']]])
            ->orderBy(['sortOrder' => SORT_ASC])
            ->column());
    }

    private function _salePurchasableIds(int $saleId): array
    {
        return array_map('intval', (new Query())
            ->from(Table::SALE_PURCHASABLES)
            ->select(['purchasableId'])
            ->where(['saleId' => $saleId])
            ->orderBy(['purchasableId' => SORT_ASC])
            ->column());
    }
}

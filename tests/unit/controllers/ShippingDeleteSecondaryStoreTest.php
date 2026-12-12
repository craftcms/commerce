<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\controllers;

use Codeception\Test\Unit;
use Craft;
use craft\commerce\controllers\ShippingCategoriesController;
use craft\commerce\controllers\ShippingMethodsController;
use craft\commerce\controllers\ShippingZonesController;
use craft\commerce\models\ShippingAddressZone;
use craft\commerce\models\ShippingCategory;
use craft\commerce\models\ShippingMethod;
use craft\commerce\models\Store;
use craft\commerce\Plugin;
use craft\commerce\records\ShippingCategory as ShippingCategoryRecord;
use craft\commerce\records\ShippingMethod as ShippingMethodRecord;
use craft\commerce\records\ShippingZone as ShippingZoneRecord;
use craftcommercetests\fixtures\StoreFixture;
use UnitTester;

/**
 * ShippingDeleteSecondaryStoreTest
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.7.10
 */
class ShippingDeleteSecondaryStoreTest extends Unit
{
    /**
     * @var UnitTester
     */
    protected UnitTester $tester;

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

        Craft::$app->getUser()->setIdentity(Craft::$app->getUsers()->getUserById(1));

        $request = Craft::$app->getRequest();
        $request->enableCsrfValidation = false;
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('X-Http-Method-Override', 'POST');
    }

    public function testDeleteShippingCategory(): void
    {
        $category = new ShippingCategory([
            'storeId' => $this->_secondaryStore()->id,
            'name' => 'Secondary category',
            'handle' => 'secondaryCategory',
        ]);
        self::assertTrue(Plugin::getInstance()->getShippingCategories()->saveShippingCategory($category));
        // The first category in a store is forced to be the default, which can't be deleted
        ShippingCategoryRecord::updateAll(['default' => false], ['id' => $category->id]);
        Craft::$app->getRequest()->setBodyParams(['id' => $category->id]);

        $response = (new ShippingCategoriesController('shipping-categories', Plugin::getInstance()))->runAction('delete');

        self::assertSame(200, $response->getStatusCode());
        self::assertNull(ShippingCategoryRecord::findOne($category->id));
    }

    public function testDeleteShippingMethod(): void
    {
        $method = new ShippingMethod([
            'storeId' => $this->_secondaryStore()->id,
            'name' => 'Secondary method',
            'handle' => 'secondaryMethod',
        ]);
        self::assertTrue(Plugin::getInstance()->getShippingMethods()->saveShippingMethod($method));
        Craft::$app->getRequest()->setBodyParams(['id' => $method->id]);

        $response = (new ShippingMethodsController('shipping-methods', Plugin::getInstance()))->runAction('delete');

        self::assertSame(200, $response->getStatusCode());
        self::assertNull(ShippingMethodRecord::findOne($method->id));
    }

    public function testDeleteShippingZone(): void
    {
        $zone = new ShippingAddressZone([
            'storeId' => $this->_secondaryStore()->id,
            'name' => 'Secondary zone',
        ]);
        self::assertTrue(Plugin::getInstance()->getShippingZones()->saveShippingZone($zone, false));
        Craft::$app->getRequest()->setBodyParams(['id' => $zone->id]);

        $response = (new ShippingZonesController('shipping-zones', Plugin::getInstance()))->runAction('delete');

        self::assertSame(200, $response->getStatusCode());
        self::assertNull(ShippingZoneRecord::findOne($zone->id));
    }

    private function _secondaryStore(): Store
    {
        $store = Plugin::getInstance()->getStores()->getStoreByHandle('ukStore');
        self::assertNotSame(Plugin::getInstance()->getStores()->getCurrentStore()->id, $store->id);

        return $store;
    }
}

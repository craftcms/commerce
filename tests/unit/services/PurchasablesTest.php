<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\services;

use Codeception\Test\Unit;
use Craft;
use craft\commerce\elements\Variant;
use craft\commerce\Plugin;
use craft\elements\User;
use craftcommercetests\fixtures\ProductFixture;

/**
 * PurchasablesTest
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.7.10
 */
class PurchasablesTest extends Unit
{
    /**
     * @return array
     */
    public function _fixtures(): array
    {
        return [
            'products' => [
                'class' => ProductFixture::class,
            ],
        ];
    }

    /**
     * Purchasables loaded for different customers carry different prices, so they mustn't share a memoized copy.
     */
    public function testGetPurchasableByIdMemoizesPerCustomer(): void
    {
        $variant = Variant::find()->sku('rad-hood')->one();
        $customerId = 999999;
        $purchasables = Plugin::getInstance()->getPurchasables();

        $forGuest = $purchasables->getPurchasableById($variant->id, $variant->siteId, false);
        $forCustomer = $purchasables->getPurchasableById($variant->id, $variant->siteId, $customerId);

        self::assertNotNull($forGuest);
        self::assertNotNull($forCustomer);
        self::assertNotSame($forGuest, $forCustomer);
        self::assertSame($forGuest, $purchasables->getPurchasableById($variant->id, $variant->siteId, false));
        self::assertSame($forCustomer, $purchasables->getPurchasableById($variant->id, $variant->siteId, $customerId));
    }

    /**
     * A default (`null`) lookup is for the current user, so it mustn't return a copy cached for an earlier identity.
     */
    public function testGetPurchasableByIdResolvesCurrentUserForCache(): void
    {
        $variant = Variant::find()->sku('rad-hood')->one();
        $purchasables = Plugin::getInstance()->getPurchasables();
        $originalIdentity = Craft::$app->getUser()->getIdentity();

        try {
            Craft::$app->getUser()->setIdentity(null);
            $asGuest = $purchasables->getPurchasableById($variant->id, $variant->siteId);
            self::assertSame($purchasables->getPurchasableById($variant->id, $variant->siteId, false), $asGuest);

            Craft::$app->getUser()->setIdentity($this->make(User::class, ['id' => 999998]));
            $asUser = $purchasables->getPurchasableById($variant->id, $variant->siteId);
            self::assertNotSame($asGuest, $asUser);
            self::assertSame($purchasables->getPurchasableById($variant->id, $variant->siteId, 999998), $asUser);
        } finally {
            Craft::$app->getUser()->setIdentity($originalIdentity);
        }
    }
}

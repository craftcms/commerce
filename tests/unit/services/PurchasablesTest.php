<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\services;

use Codeception\Test\Unit;
use craft\commerce\elements\Variant;
use craft\commerce\Plugin;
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
}

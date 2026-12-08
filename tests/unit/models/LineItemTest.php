<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\models;

use Codeception\Test\Unit;
use Craft;
use craft\commerce\elements\Order;
use craft\commerce\elements\Variant;
use craft\commerce\enums\LineItemType;
use craft\commerce\models\LineItem;
use craft\commerce\models\Store;
use craft\commerce\Plugin;
use craft\commerce\services\Stores;
use craft\commerce\test\mockclasses\Purchasable;
use craft\errors\SiteNotFoundException;
use craft\helpers\Json;
use craftcommercetests\fixtures\ProductFixture;
use craftcommercetests\fixtures\SalesFixture;
use yii\base\InvalidConfigException;

/**
 * LineItemTest
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.1.4
 */
class LineItemTest extends Unit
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
            'sales' => [
                'class' => SalesFixture::class,
            ],
        ];
    }

    /**
     *
     */
    public function testPriceRounding(): void
    {
        $lineItem = new LineItem();
        $lineItem->setPrice(1.239);
        $lineItem->setPromotionalPrice(1.114);
        $lineItem->qty = 2;

        self::assertSame(1.24, $lineItem->getPrice());
        self::assertSame(1.11, $lineItem->getPromotionalPrice());
        self::assertSame(1.11, $lineItem->getSalePrice());
        self::assertSame(2.22, $lineItem->getSubtotal());
    }

    /**
     * Prices on an order from another store must round in the order's currency,
     * not the currency of the store for the current site.
     *
     * @dataProvider orderCurrencyCases
     */
    public function testAmountsUseOrderCurrency(
        string $orderCurrency,
        string $currentCurrency,
        float $price,
        float $promotionalPrice,
        int $qty,
        float $expectedPrice,
        float $expectedPromotionalPrice,
        float $expectedPromotionalAmount,
        float $expectedSubtotal,
    ): void {
        $plugin = Plugin::getInstance();
        $stores = $plugin->getStores();

        $currentStore = new Store();
        $currentStore->setCurrency($currentCurrency);

        $order = $this->make(Order::class, [
            'currency' => $orderCurrency,
        ]);
        $lineItem = new LineItem();
        $lineItem->setOrder($order);
        $lineItem->setPrice($price);
        $lineItem->setPromotionalPrice($promotionalPrice);
        $lineItem->qty = $qty;

        try {
            $plugin->set('stores', $this->make(Stores::class, [
                'getCurrentStore' => $currentStore,
            ]));

            self::assertSame($expectedPrice, $lineItem->getPrice());
            self::assertSame($expectedPromotionalPrice, $lineItem->getPromotionalPrice());
            self::assertSame($expectedPromotionalAmount, $lineItem->getPromotionalAmount());
            self::assertSame($expectedSubtotal, $lineItem->getSubtotal());
        } finally {
            $plugin->set('stores', $stores);
        }
    }

    public static function orderCurrencyCases(): array
    {
        return [
            // Current site is JPY (0 decimals). A USD order must keep cents.
            'usd order while current store is jpy' => ['USD', 'JPY', 1.239, 1.114, 2, 1.24, 1.11, 0.13, 2.22],
            // Current site is USD (2 decimals). A yen order must not keep cents.
            'jpy order while current store is usd' => ['JPY', 'USD', 1.5, 0.5, 2, 2.0, 1.0, 1.0, 2.0],
            // Current site is USD. A 3-decimal currency must not collapse 1.234 to 1.23.
            'kwd order while current store is usd' => ['KWD', 'USD', 1.234, 1.111, 1, 1.234, 1.111, 0.123, 1.111],
        ];
    }

    /**
     * The shipping category of a line item belongs to the order's store, which
     * isn't necessarily the store for the current site.
     */
    public function testShippingCategoryUsesOrderStore(): void
    {
        $plugin = Plugin::getInstance();
        $stores = $plugin->getStores();

        $order = new Order();
        $order->storeId = $stores->getPrimaryStore()->id;
        $category = $plugin->getShippingCategories()->getDefaultShippingCategory($order->storeId);

        $lineItem = new LineItem();
        $lineItem->setOrder($order);
        $lineItem->shippingCategoryId = $category->id;

        $currentStore = new Store();
        $currentStore->id = 999;

        try {
            $plugin->set('stores', $this->make(Stores::class, [
                'getCurrentStore' => $currentStore,
            ]));

            self::assertSame($category->id, $lineItem->getShippingCategory()->id);
        } finally {
            $plugin->set('stores', $stores);
        }
    }

    /**
     *
     */
    public function testPopulateFromPurchasable(): void
    {
        $purchasable = new Purchasable();
        $lineItem = new LineItem();
        $lineItem->populateFromPurchasable($purchasable);

        self::assertSame(25.10, $lineItem->price);
        self::assertSame(25.10, $lineItem->salePrice);
        self::assertSame(0.0, $lineItem->getPromotionalAmount());
        self::assertSame('commerce_testing_unique_sku', $lineItem->sku);
        self::assertFalse($lineItem->getOnPromotion());
    }

    /**
     *
     */
    public function testAppliedSale(): void
    {
        $variant = Variant::find()->sku('rad-hood')->one();
        $lineItem = new LineItem();
        $lineItem->populateFromPurchasable($variant);

        self::assertSame(123.99, round($lineItem->price, 2));
        self::assertSame(111.59, round($lineItem->salePrice, 2));
        self::assertSame(12.40, round($lineItem->getPromotionalAmount(), 2));
        self::assertTrue($lineItem->getOnPromotion());
    }

    /**
     *
     */
    public function testSetOptions(): void
    {
        $options = [
            'foo' => 'bar',
            'numFoo' => 999,
            'emoji' => '❌',
        ];
        $jsonOptions = Json::encode($options);
        $lineItem = new LineItem();

        $output = [
            'foo' => 'bar',
            'numFoo' => 999,
            'emoji' => ':x:',
        ];

        // @TODO Update this assertion when emoji handling in LineItem::setOptions() is refactored #COM-46
        $lineItem->setOptions($options);
        if (Craft::$app->getDb()->getSupportsMb4()) {
            self::assertSame($options, $lineItem->getOptions());
        } else {
            self::assertSame($output, $lineItem->getOptions());
        }

        $lineItem->setOptions($jsonOptions);
        if (Craft::$app->getDb()->getSupportsMb4()) {
            self::assertSame($options, $lineItem->getOptions());
        } else {
            self::assertSame($output, $lineItem->getOptions());
        }
    }

    /**
     *
     */
    public function testConsistentOptionsSignatures(): void
    {
        $options = ['Larry' => 'David'];
        $lineItem1 = new LineItem();
        $lineItem2 = new LineItem();

        $lineItem1->setOptions($options);
        $lineItem2->setOptions($options);

        self::assertSame($lineItem1->getOptionsSignature(), $lineItem2->getOptionsSignature());
    }

    /**
     *
     */
    public function testUniqueOptionSignatures(): void
    {
        $lineItem = new LineItem();
        $lineItem->setOptions(['foo' => 1]);
        $signature = $lineItem->getOptionsSignature();

        $lineItem->setOptions(['foo' => 2]);

        self::assertNotSame($signature, $lineItem->getOptionsSignature());
    }

    /**
     * @return void
     * @throws SiteNotFoundException
     * @throws InvalidConfigException
     * @since 5.1.0
     */
    public function testIsPromotableProperty(): void
    {
        $variant = Variant::find()->sku('hct-blue')->one();
        $lineItem = new LineItem();
        $lineItem->populateFromPurchasable($variant);

        // Manually set the property the make sure it doesn't do anything when it is a purchasable line item
        $lineItem->setIsPromotable(false);

        self::assertTrue($lineItem->getIsPromotable());
    }

    /**
     * @return void
     * @throws SiteNotFoundException
     * @throws InvalidConfigException
     * @since 5.1.0
     */
    public function testHasFreeShippingProperty(): void
    {
        $variant = Variant::find()->sku('hct-blue')->one();
        $lineItem = new LineItem();
        $lineItem->populate($variant);

        // Manually set the property the make sure it doesn't do anything when it is a purchasable line item
        $lineItem->setHasFreeShipping(true);

        self::assertFalse($lineItem->getHasFreeShipping());
    }

    /**
     * @return void
     * @since 5.1.0
     */
    public function testCustomLineItem(): void
    {
        $lineItem = new LineItem();
        $lineItem->type = LineItemType::Custom;
        $lineItem->description = 'Custom';
        $lineItem->setSku('custom-sku');
        $lineItem->setPrice(10.00);
        $lineItem->qty = 2;
        $lineItem->setIsPromotable(false);
        $lineItem->setHasFreeShipping(true);

        $order = new Order();
        $order->number = Plugin::getInstance()->getCarts()->generateCartNumber();

        $order->setLineItems([$lineItem]);

        self::assertEquals(20.00, $order->getTotal());
    }

    /**
     * @return void
     * @since 5.1.0
     */
    public function testCustomLineItemToArrayDoesNotThrow(): void
    {
        $lineItem = new LineItem();
        $lineItem->type = LineItemType::Custom;
        $lineItem->description = 'Custom';
        $lineItem->setSku('custom-sku');
        $lineItem->setPrice(10.00);
        $lineItem->qty = 2;

        $order = new Order();
        $order->number = Plugin::getInstance()->getCarts()->generateCartNumber();
        $order->setLineItems([$lineItem]);

        self::assertNotContains('purchasable', $lineItem->extraFields());

        $data = $lineItem->toArray([], ['*']);
        self::assertIsArray($data);

        $data = $lineItem->toArray([], ['purchasable']);
        self::assertIsArray($data);
        self::assertArrayNotHasKey('purchasable', $data);
    }

    /**
     * @return void
     * @since 5.1.0
     */
    public function testPurchasableLineItemToArrayIncludesPurchasable(): void
    {
        $variant = Variant::find()->sku('rad-hood')->one();
        $lineItem = new LineItem();
        $lineItem->populateFromPurchasable($variant);
        $lineItem->qty = 1;

        $order = new Order();
        $order->number = Plugin::getInstance()->getCarts()->generateCartNumber();
        $order->setLineItems([$lineItem]);

        self::assertContains('purchasable', $lineItem->extraFields());

        $data = $lineItem->toArray([], ['purchasable']);
        self::assertArrayHasKey('purchasable', $data);
        self::assertNotNull($data['purchasable']);
    }
}

<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\stats;

use Codeception\Test\Unit;
use Craft;
use craft\commerce\elements\Order;
use craft\commerce\elements\Product;
use craft\commerce\Plugin;
use craft\commerce\records\OrderAdjustment;
use craft\commerce\stats\TopProducts;
use craftcommercetests\fixtures\OrdersFixture;
use DateTime;
use DateTimeZone;
use Exception;
use UnitTester;

/**
 * TopProductsTest
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.3.2
 */
class TopProductsTest extends Unit
{
    /**
     * @var UnitTester
     */
    protected UnitTester $tester;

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
     * @dataProvider getDataDataProvider
     *
     * @param string $dateRange
     * @param string $type
     * @param DateTime $startDate
     * @param DateTime $endDate
     * @param int $count
     * @param $productDataFunction
     * @throws \yii\base\Exception
     */
    public function testGetData(string $dateRange,  string $type, DateTime $startDate, DateTime $endDate, int $count, $productDataFunction): void
    {
        $storeId = Plugin::getInstance()->getStores()->getPrimaryStore()->id;
        $stat = new TopProducts($dateRange, $type, $startDate, $endDate, storeId: $storeId);
        $data = $stat->get();

        self::assertIsArray($data);
        self::assertCount($count, $data);

        if ($count !== 0) {
            $topProduct = array_shift($data);
            $productData = $productDataFunction();

            $testKeys = ['id', 'title', 'qty', 'revenue', 'product'];
            foreach ($testKeys as $testKey) {
                self::assertArrayHasKey($testKey, $topProduct);

                if ($testKey === 'product') {
                    self::assertInstanceOf(Product::class, $topProduct[$testKey]);
                } else {
                    self::assertEquals($productData[$testKey], $topProduct[$testKey]);
                }
            }
        }
    }

    /**
     * Only adjustments from the orders the stat covers should count towards the custom revenue.
     */
    public function testCustomRevenueIgnoresAdjustmentsFromOtherOrders(): void
    {
        $orders = $this->tester->grabFixture('orders');
        /** @var Order $order */
        $order = $orders->getElement('completed-new');
        /** @var Order $pastOrder */
        $pastOrder = $orders->getElement('completed-new-past');

        $cart = new Order();
        $cart->number = Plugin::getInstance()->getCarts()->generateCartNumber();
        $cart->setLineItems([
            Plugin::getInstance()->getLineItems()->create($cart, [
                'purchasableId' => $order->getLineItems()[0]->purchasableId,
                'qty' => 1,
            ]),
        ]);
        self::assertTrue(Craft::$app->getElements()->saveElement($cart, false));

        $this->_addDiscount($order, -10);
        $this->_addDiscount($pastOrder, -20);
        $this->_addDiscount($cart, -40);

        $today = (new DateTime('now', new DateTimeZone('America/Los_Angeles')))->setTime(0, 0);
        $stat = new TopProducts(
            TopProducts::DATE_RANGE_TODAY,
            TopProducts::TYPE_REVENUE,
            $today,
            clone $today,
            [TopProducts::REVENUE_OPTION_DISCOUNT, TopProducts::REVENUE_OPTION_TAX, TopProducts::REVENUE_OPTION_TAX_INCLUDED],
            Plugin::getInstance()->getStores()->getPrimaryStore()->id,
        );
        $stat->cache = false;
        $data = $stat->get();

        self::assertCount(1, $data);
        self::assertEquals(127.94, $data[0]['revenue_subtotal']);
        self::assertEquals(117.94, $data[0]['revenue_custom']);
    }

    /**
     * Adds a discount adjustment to the order's first line item.
     */
    private function _addDiscount(Order $order, float $amount): void
    {
        $adjustment = new OrderAdjustment();
        $adjustment->orderId = $order->id;
        $adjustment->lineItemId = $order->getLineItems()[0]->id;
        $adjustment->type = 'discount';
        $adjustment->name = 'Discount';
        $adjustment->amount = $amount;
        $adjustment->included = false;
        $adjustment->sourceSnapshot = [];
        self::assertTrue($adjustment->save(false));
    }

    /**
     * @return array[]
     * @throws Exception
     */
    public function getDataDataProvider(): array
    {
        return [
            [
                TopProducts::DATE_RANGE_TODAY,
                'revenue',
                (new DateTime('now', new DateTimeZone('America/Los_Angeles')))->setTime(0, 0),
                (new DateTime('now', new DateTimeZone('America/Los_Angeles')))->setTime(0, 0),
                1,
                function() {
                    $product = Product::find()->title('Hypercolor T-shirt')->one();

                    return [
                        'id' => $product->id,
                        'title' => 'Hypercolor T-Shirt',
                        'qty' => 6,
                        'revenue' => 127.94,
                    ];
                },
            ],
            [
                TopProducts::DATE_RANGE_CUSTOM,
                'revenue',
                (new DateTime('7 days ago', new DateTimeZone('America/Los_Angeles')))->setTime(0, 0),
                (new DateTime('5 days ago', new DateTimeZone('America/Los_Angeles')))->setTime(0, 0),
                0,
                fn() => [],
            ],
        ];
    }
}

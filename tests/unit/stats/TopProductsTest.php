<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\stats;

use Codeception\Test\Unit;
use Craft;
use craft\commerce\db\Table;
use craft\commerce\elements\Order;
use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\Plugin;
use craft\commerce\records\OrderAdjustment;
use craft\commerce\stats\TopProducts;
use craft\helpers\Db;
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

        $this->_addAdjustment($order, 'discount', -10);
        $this->_addAdjustment($pastOrder, 'discount', -20);
        $this->_addAdjustment($cart, 'discount', -40);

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
     * @dataProvider customRevenueDataProvider
     *
     * @param float $subtotal
     * @param float $total
     * @param array $adjustments
     * @param string[] $revenueOptions
     * @param float $expected
     */
    public function testCustomRevenue(float $subtotal, float $total, array $adjustments, array $revenueOptions, float $expected): void
    {
        $productId = $this->_createHoodieOrder($subtotal, $total, $adjustments);
        $rows = $this->_getRevenueRows($revenueOptions);

        self::assertEquals($subtotal, $rows[$productId]['revenue_subtotal']);
        self::assertEquals($total, $rows[$productId]['revenue']);
        self::assertEquals($expected, $rows[$productId]['revenue_custom']);
    }

    /**
     * Every combination of options, for a line item that has all four kinds of adjustment.
     */
    public function testCustomRevenueForEveryOptionCombination(): void
    {
        $discount = TopProducts::REVENUE_OPTION_DISCOUNT;
        $taxIncluded = TopProducts::REVENUE_OPTION_TAX_INCLUDED;
        $tax = TopProducts::REVENUE_OPTION_TAX;
        $shipping = TopProducts::REVENUE_OPTION_SHIPPING;

        // 120 - 12 + 7 + 4 = 119
        $productId = $this->_createHoodieOrder(120, 119, [
            ['discount', -12],
            ['tax', 18, true],
            ['tax', 7],
            ['shipping', 4],
        ]);

        $combinations = [
            [[], 102],
            [[$discount], 90],
            [[$taxIncluded], 120],
            [[$tax], 109],
            [[$shipping], 106],
            [[$discount, $taxIncluded], 108],
            [[$discount, $tax], 97],
            [[$discount, $shipping], 94],
            [[$taxIncluded, $tax], 127],
            [[$taxIncluded, $shipping], 124],
            [[$tax, $shipping], 113],
            [[$discount, $taxIncluded, $tax], 115],
            [[$discount, $taxIncluded, $shipping], 112],
            [[$discount, $tax, $shipping], 101],
            [[$taxIncluded, $tax, $shipping], 131],
            [[$discount, $taxIncluded, $tax, $shipping], 119],
        ];

        $expected = [];
        $actual = [];
        $withoutAdjustments = [];
        foreach ($combinations as [$revenueOptions, $revenue]) {
            $key = implode(', ', $revenueOptions) ?: 'none';
            $rows = $this->_getRevenueRows($revenueOptions);
            $expected[$key] = (float)$revenue;
            $actual[$key] = (float)$rows[$productId]['revenue_custom'];

            // The fixture orders have no line item adjustments, so their product’s revenue never changes.
            unset($rows[$productId]);
            self::assertCount(1, $rows);
            $withoutAdjustments[$key] = (float)reset($rows)['revenue_custom'];
        }

        self::assertEquals($expected, $actual);
        self::assertEquals(array_fill_keys(array_keys($expected), 127.94), $withoutAdjustments);
    }

    /**
     * Products should be ranked by the custom revenue.
     */
    public function testCustomRevenueOrder(): void
    {
        // Without shipping: 120 + 10 = 130, which is more than the T-shirt’s 127.94.
        $productId = $this->_createHoodieOrder(120, 135, [
            ['tax', 10],
            ['shipping', 5],
        ]);

        $rows = $this->_getRevenueRows([
            TopProducts::REVENUE_OPTION_DISCOUNT,
            TopProducts::REVENUE_OPTION_TAX_INCLUDED,
            TopProducts::REVENUE_OPTION_TAX,
        ]);

        self::assertCount(2, $rows);
        self::assertEquals($productId, array_key_first($rows));
        self::assertEquals([130, 127.94], array_column($rows, 'revenue_custom'));
    }

    /**
     * Returns today’s revenue stats, indexed by product ID.
     *
     * @param string[] $revenueOptions
     * @return array[]
     */
    private function _getRevenueRows(array $revenueOptions): array
    {
        $today = (new DateTime('now', new DateTimeZone('America/Los_Angeles')))->setTime(0, 0);
        $stat = new TopProducts(
            TopProducts::DATE_RANGE_TODAY,
            TopProducts::TYPE_REVENUE,
            $today,
            clone $today,
            $revenueOptions,
            Plugin::getInstance()->getStores()->getPrimaryStore()->id,
        );
        $stat->cache = false;

        return array_column($stat->get(), null, 'id');
    }

    /**
     * Creates a completed order with one Rad Hoodie line item, and returns the product’s ID.
     *
     * @param float $subtotal
     * @param float $total
     * @param array $adjustments Arguments for `_addAdjustment()`, without the order
     */
    private function _createHoodieOrder(float $subtotal, float $total, array $adjustments): int
    {
        /** @var Variant $variant */
        $variant = Variant::find()->sku('rad-hood')->one();

        $order = new Order();
        $order->number = Plugin::getInstance()->getCarts()->generateCartNumber();
        $order->setCustomer(Craft::$app->getUsers()->ensureUserByEmail('customer1@crafttest.com'));
        $order->setLineItems([
            Plugin::getInstance()->getLineItems()->create($order, [
                'purchasableId' => $variant->id,
                'qty' => 1,
            ]),
        ]);
        self::assertTrue(Craft::$app->getElements()->saveElement($order, false));
        self::assertTrue($order->markAsComplete());

        Db::update(Table::LINEITEMS, ['subtotal' => $subtotal, 'total' => $total], ['id' => $order->getLineItems()[0]->id]);

        foreach ($adjustments as $adjustment) {
            $this->_addAdjustment($order, ...$adjustment);
        }

        return $variant->getPrimaryOwnerId();
    }

    /**
     * Adds an adjustment to the order's first line item.
     */
    private function _addAdjustment(Order $order, string $type, float $amount, bool $included = false): void
    {
        $adjustment = new OrderAdjustment();
        $adjustment->orderId = $order->id;
        $adjustment->lineItemId = $order->getLineItems()[0]->id;
        $adjustment->type = $type;
        $adjustment->name = ucfirst($type);
        $adjustment->amount = $amount;
        $adjustment->included = $included;
        $adjustment->sourceSnapshot = [];
        self::assertTrue($adjustment->save(false));
    }

    /**
     * @return array[]
     */
    public function customRevenueDataProvider(): array
    {
        $discount = TopProducts::REVENUE_OPTION_DISCOUNT;
        $taxIncluded = TopProducts::REVENUE_OPTION_TAX_INCLUDED;
        $tax = TopProducts::REVENUE_OPTION_TAX;
        $shipping = TopProducts::REVENUE_OPTION_SHIPPING;

        // 100 - 10 + 7.20 + 5 = 102.20
        $separateTax = [100, 102.2, [['discount', -10], ['tax', 7.2], ['shipping', 5]]];
        // 120 - 12 + 5 = 113, 18 of which is tax
        $includedTax = [120, 113, [['discount', -12], ['tax', 18, true], ['shipping', 5]]];

        return [
            'separate tax, all options' => [...$separateTax, [$discount, $taxIncluded, $tax, $shipping], 102.2],
            'separate tax, no tax' => [...$separateTax, [$discount, $taxIncluded, $shipping], 95],
            'separate tax, no shipping' => [...$separateTax, [$discount, $taxIncluded, $tax], 97.2],
            'included tax, all options' => [...$includedTax, [$discount, $taxIncluded, $tax, $shipping], 113],
            'included tax, no tax' => [...$includedTax, [$discount, $shipping], 95],
        ];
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

<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\adjusters;

use Codeception\Test\Unit;
use craft\commerce\adjusters\Discount;
use craft\commerce\base\Purchasable;
use craft\commerce\elements\Order;
use craft\commerce\enums\LineItemType;
use craft\commerce\models\Discount as DiscountModel;
use craft\commerce\models\LineItem;
use craft\commerce\models\OrderAdjustment;
use craft\commerce\models\Store;
use craft\commerce\Plugin;
use craft\commerce\records\Discount as DiscountRecord;
use craft\commerce\services\Discounts;
use craft\commerce\services\Stores;
use craft\helpers\ArrayHelper;

/**
 * DiscountTest
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.3.5
 */
class DiscountTest extends Unit
{
    /**
     * @var Plugin|null
     */
    public ?Plugin $pluginInstance = null;

    /**
     * @var string|null
     */
    public ?string $originalEdition = null;

    /**
     * @inheritdoc
     */
    protected function _before(): void
    {
        parent::_before();

        $this->pluginInstance = Plugin::getInstance();
    }

    /**
     * @inheritdoc
     */
    protected function _after(): void
    {
        parent::_after();
    }

    /**
     * @dataProvider adjustDataProvider
     */
    public function testAdjust($lineItemData, $discountData, $expected): void
    {
        // Create discount model
        $discount = new DiscountModel();

        foreach ($discountData as $prop => $discountDatum) {
            $discount->{$prop} = $discountDatum;
        }

        // Mock discounts service
        $this->pluginInstance->set('discounts', $this->make(Discounts::class, [
            'getAllActiveDiscounts' => fn($o) => [$discount],
            'matchOrder' => fn($o, $d) => true,
        ]));

        $order = new Order();

        $lineItems = [];
        foreach ($lineItemData as $item) {
            $lineItem = $this->make(LineItem::class, [
                'qty' => $item['qty'],
                'price' => $item['price'],
                'getPurchasable' => fn() => $item['purchasable'],
            ]);
            $lineItems[] = $lineItem;
        }

        $order->setLineItems($lineItems);

        $discountAdjuster = $this->make(Discount::class, []);

        $adjustments = $discountAdjuster->adjust($order);
        $order->setAdjustments($adjustments);

        self::assertCount(count($expected['adjustments']), $adjustments, 'Total number of adjustments');

        foreach ($expected['adjustments'] as $index => $item) {
            /** @var OrderAdjustment|null $adj */
            $adj = ArrayHelper::firstWhere($adjustments, 'description', $item['description']);
            self::assertNotNull($adj);
            self::assertEquals($item['amount'], $adj->amount, 'Adjustment amount');
            self::assertEquals($item['type'], $adj->type, 'Adjustment type');
        }

        self::assertEquals($expected['orderTotalPrice'], $order->getTotalPrice(), 'Order total price');
        self::assertEquals($expected['orderTotalDiscount'], $order->getTotalDiscount(), 'Order total discount');
    }

    /**
     * The per item discount is rounded using the order’s currency, not the current store’s.
     */
    public function testPerItemDiscountUsesOrderCurrency(): void
    {
        $order = new Order();
        $order->currency = 'USD';

        $currentStore = new Store();
        $currentStore->setCurrency('JPY');

        $discount = new DiscountModel();
        $discount->name = 'Per item';
        $discount->description = 'Per item discount';
        $discount->allPurchasables = true;
        $discount->allCategories = true;
        $discount->stopProcessing = false;
        $discount->perItemDiscount = -4.75;

        $lineItem = $this->make(LineItem::class, [
            'qty' => 1,
            'price' => 10,
            'getPurchasable' => fn() => new class() extends Purchasable {
                public function getPrice(): float
                {
                    return 10;
                }

                public function getSku(): string
                {
                    return 'testing';
                }

                public function getIsPromotable(): bool
                {
                    return true;
                }
            },
        ]);
        $order->setLineItems([$lineItem]);

        $stores = $this->pluginInstance->getStores();
        $discounts = $this->pluginInstance->getDiscounts();

        try {
            $this->pluginInstance->set('stores', $this->make(Stores::class, [
                'getCurrentStore' => $currentStore,
            ]));
            $this->pluginInstance->set('discounts', $this->make(Discounts::class, [
                'getAllActiveDiscounts' => fn($o) => [$discount],
                'matchOrder' => fn($o, $d) => true,
            ]));

            $adjustments = (new Discount())->adjust($order);
        } finally {
            $this->pluginInstance->set('stores', $stores);
            $this->pluginInstance->set('discounts', $discounts);
        }

        self::assertCount(1, $adjustments);
        self::assertEqualsWithDelta(-4.75, $adjustments[0]->amount, 0.00001);
    }

    /**
     * Discounts off the original price can add up to more than the line item is worth.
     *
     * @dataProvider originalPriceDiscountsDataProvider
     */
    public function testOriginalPriceDiscountsStopAtZero(array $discountsData): void
    {
        $discounts = [];
        foreach ($discountsData as $discountData) {
            $discount = new DiscountModel();
            $discount->name = 'Original price';
            $discount->description = 'Original price discount';
            $discount->allPurchasables = true;
            $discount->allCategories = true;
            $discount->stopProcessing = false;
            $discount->percentageOffSubject = DiscountRecord::TYPE_ORIGINAL_SALEPRICE;

            foreach ($discountData as $prop => $discountDatum) {
                $discount->{$prop} = $discountDatum;
            }

            $discounts[] = $discount;
        }

        $this->pluginInstance->set('discounts', $this->make(Discounts::class, [
            'getAllActiveDiscounts' => fn($o) => $discounts,
            'matchOrder' => fn($o, $d) => true,
        ]));

        $order = new Order();
        $lineItem = $this->make(LineItem::class, [
            'type' => LineItemType::Custom,
            'qty' => 2,
            'price' => 100,
            'getIsPromotable' => true,
        ]);
        $order->setLineItems([$lineItem]);

        $order->setAdjustments((new Discount())->adjust($order));

        self::assertEquals(-200, $order->getTotalDiscount(), 'Order total discount');
        self::assertEquals(0, $lineItem->getTotal(), 'Line item total');
    }

    /**
     * @return array[]
     */
    public function originalPriceDiscountsDataProvider(): array
    {
        return [
            'two percentages' => [
                [
                    ['percentDiscount' => -0.6],
                    ['percentDiscount' => -0.5],
                ],
            ],
            'per item amount and percentage' => [
                [
                    ['perItemDiscount' => -60, 'percentDiscount' => -0.5],
                ],
            ],
        ];
    }

    /**
     * @return array[]
     */
    public function adjustDataProvider(): array
    {
        $orderLevelDiscount = [
            'name' => 'Order Level',
            'description' => 'Order level discount',
            'allPurchasables' => true,
            'allCategories' => true,
            'stopProcessing' => false,
            'baseDiscount' => -10,
        ];

        $lineItemPromotable = [
            'price' => 100,
            'qty' => 1,
            'purchasable' => new class() extends Purchasable {
                public function getPrice(): float
                {
                    return 100;
                }

                public function getSku(): string
                {
                    return 'testing';
                }

                public function getIsPromotable(): bool
                {
                    return true;
                }
            },
        ];

        $lineItemNonPromotable = [
            'price' => 100,
            'qty' => 1,
            'purchasable' => new class() extends Purchasable {
                public function getPrice(): float
                {
                    return 100;
                }

                public function getSku(): string
                {
                    return 'testingNon';
                }

                public function getIsPromotable(): bool
                {
                    return false;
                }
            },
        ];

        return [
            // Example 1) 10 base discount (order level) with promotable line item
            [
                [ // Line Items
                    $lineItemPromotable,
                ],
                $orderLevelDiscount,
                [
                    'adjustments' => [
                        [
                            'type' => 'discount',
                            'amount' => $orderLevelDiscount['baseDiscount'],
                            'description' => $orderLevelDiscount['description'],
                        ],
                    ],
                    'orderTotalPrice' => 90,
                    'orderTotalDiscount' => $orderLevelDiscount['baseDiscount'],
                ],
            ],
            // Example 2) 10 base discount (order level) with non-promotable line item
            [
                [ // Line Items
                    $lineItemNonPromotable,
                ],
                $orderLevelDiscount,
                [
                    'adjustments' => [
                    ],
                    'orderTotalPrice' => 100,
                    'orderTotalDiscount' => 0,
                ],
            ],
            // Example 3) 10 base discount (order level) with both promotable and non-promotable line items
            [
                [ // Line Items
                    $lineItemNonPromotable,
                    $lineItemPromotable,
                ],
                array_merge($orderLevelDiscount, ['baseDiscount' => -110]),
                [
                    'adjustments' => [
                        [
                            'type' => 'discount',
                            'amount' => -100,
                            'description' => $orderLevelDiscount['description'],
                        ],
                    ],
                    'orderTotalPrice' => 100,
                    'orderTotalDiscount' => -100,
                ],
            ],
        ];
    }
}

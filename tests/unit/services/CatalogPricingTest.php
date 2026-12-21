<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace unit\services;

use Codeception\Test\Unit;
use Craft;
use craft\base\conditions\BaseCondition;
use craft\commerce\db\Table;
use craft\commerce\elements\conditions\products\ProductTypeConditionRule;
use craft\commerce\elements\conditions\purchasables\SkuConditionRule;
use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\models\CatalogPricingRule;
use craft\commerce\Plugin;
use craft\commerce\queue\jobs\CatalogPricing as CatalogPricingJob;
use craft\commerce\records\CatalogPricingQueue as CatalogPricingQueueRecord;
use craft\commerce\records\CatalogPricingRule as CatalogPricingRuleRecord;
use craft\db\Query;
use craft\elements\conditions\users\FirstNameConditionRule;
use craft\elements\User;
use craftcommercetests\fixtures\ProductFixture;
use DateTime;
use UnitTester;

/**
 * CatalogPricingTest
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.3.7
 */
class CatalogPricingTest extends Unit
{
    /**
     * @var UnitTester
     */
    protected UnitTester $tester;

    private array $_fixtureKeys = [
        'rad-hoodie',
        'hypercolor-tshirt',
        'double-decker-bus-toy',
    ];

    private array $_createdRules = [];

    /**
     * @var User[]
     */
    private array $_createdUsers = [];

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

    protected function _after()
    {
        parent::_after();

        foreach ($this->_createdUsers as $user) {
            Craft::$app->getElements()->deleteElement($user, true);
        }

        foreach ($this->_createdRules as $rule) {
            Plugin::getInstance()->getCatalogPricingRules()->deleteCatalogPricingRuleById($rule->id);
        }
    }

    public function testGeneratePricesNoRules(): void
    {
        /** @var ProductFixture $productsFixture */
        $productsFixture = $this->tester->grabFixture('products');

        Plugin::getInstance()->getCatalogPricing()->generateCatalogPrices();

        // From the product fixture 3 variants exists in all stores, 1 variant only exists in the `ukStore`
        // (3 x 3) + 1 = 10
        self::assertCount(10, (new Query())->select('id')->from(Table::CATALOG_PRICING)->all());

        $checkVariantPrices = function(Product $product) {
            $storeId = $product->getStore()->id;
            $product->getVariants()->each(function(Variant $variant) use ($storeId) {
                $price = (new Query())
                    ->select('price')
                    ->from(Table::CATALOG_PRICING)
                    ->where(['purchasableId' => $variant->id])
                    ->andWhere(['storeId' => $storeId])
                    ->scalar();
                self::assertEquals($variant->basePrice, $price,
                    $variant->title . ' price has been generated correctly'
                );
            });
        };

        // Check that the prices are correct
        foreach ($this->_fixtureKeys as $key) {
            $product = $productsFixture->getElement($key);
            $checkVariantPrices($product);
        }
    }

    /**
     * @return void
     * @throws \Codeception\Exception\ModuleException
     * @dataProvider generatePricesWithRulesDataProvider
     */
    public function testGeneratePricesWithRules(array $ruleConfig, int $siteId, float $rate, ?array $impactedSkus = null): void
    {
        /** @var ProductFixture $productsFixture */
        $productsFixture = $this->tester->grabFixture('products');

        $priceBySku = [];
        $variantSkus = [];

        foreach ($this->_fixtureKeys as $key) {
            $product = $productsFixture->getElement($key);
            $product->getVariants()->each(function(Variant $variant) use (&$variantSkus, &$priceBySku) {
                $priceBySku[$variant->sku] = $variant->getPrice();
                $variantSkus[] = $variant->sku;
            });
        }

        $rule = $this->_createRule($ruleConfig);

        // Generate the prices
        Plugin::getInstance()->getCatalogPricing()->generateCatalogPrices();
        $variants = Variant::find()->siteId($siteId)->sku($variantSkus)->collect();

        $variants->each(function(Variant $variant) use ($priceBySku, $rate, $impactedSkus) {
            // skip assertions for variants that are priced `0.00` as just in tests they are not priced in each store
            if ($variant->getPrice() === 0.00) {
                return;
            }

            if ($impactedSkus !== null && !in_array($variant->sku, $impactedSkus, true)) {
                $price = $priceBySku[$variant->sku];
            } else {
                $currency = $variant->getStore()->getCurrency();
                $price = (float)Plugin::getInstance()->getCurrencies()->getTeller($currency)->multiply($priceBySku[$variant->sku], 1 + $rate);
            }

            self::assertEquals($variant->getPrice(), $price);
        });
    }

    public function generatePricesWithRulesDataProvider(): array
    {
        return [
            'rule-no-conditions' => [
                [
                    'apply' => CatalogPricingRuleRecord::APPLY_BY_PERCENT,
                    'name' => '10% off',
                    'enabled' => true,
                    'applyAmount' => -0.1,
                    'applyPriceType' => CatalogPricingRuleRecord::APPLY_PRICE_TYPE_PRICE,
                    'isPromotionalPrice' => false,
                    'storeId' => 1,
                ],
                1,
                -0.1,
            ],
            'rule-purchasable-condition' => [
                [
                    'apply' => CatalogPricingRuleRecord::APPLY_BY_PERCENT,
                    'name' => '20% off',
                    'enabled' => true,
                    'applyAmount' => -0.2,
                    'applyPriceType' => CatalogPricingRuleRecord::APPLY_PRICE_TYPE_PRICE,
                    'isPromotionalPrice' => false,
                    'storeId' => 1,
                    '_conditionRules' => [
                        'purchasableCondition' => [
                            [
                                'class' => SkuConditionRule::class,
                                'operator' => 'bw',
                                'value' => 'rad',
                            ],
                        ],
                    ],
                ],
                1,
                -0.2,
                ['rad-hood'],
            ],
            'rule-variant-condition' => [
                [
                    'apply' => CatalogPricingRuleRecord::APPLY_BY_PERCENT,
                    'name' => '30% off',
                    'enabled' => true,
                    'applyAmount' => -0.3,
                    'applyPriceType' => CatalogPricingRuleRecord::APPLY_PRICE_TYPE_PRICE,
                    'isPromotionalPrice' => false,
                    'storeId' => 1,
                    '_conditionRules' => [
                        'variantCondition' => [
                            [
                                'class' => SkuConditionRule::class,
                                'operator' => 'ew',
                                'value' => 'hood',
                            ],
                        ],
                    ],
                ],
                1,
                -0.3,
                ['rad-hood'],
            ],
            'rule-product-condition' => [
                [
                    'apply' => CatalogPricingRuleRecord::APPLY_BY_PERCENT,
                    'name' => '10% off',
                    'enabled' => true,
                    'applyAmount' => -0.1,
                    'applyPriceType' => CatalogPricingRuleRecord::APPLY_PRICE_TYPE_PRICE,
                    'isPromotionalPrice' => false,
                    'storeId' => 1,
                    '_conditionRules' => [
                        'productCondition' => [
                            [
                                'class' => ProductTypeConditionRule::class,
                                'operator' => 'in',
                                'values' => fn(): array => [(new Query())->select('uid')->from(Table::PRODUCTTYPES)->where(['handle' => 'tShirts'])->scalar()],
                            ],
                        ],
                    ],
                ],
                1,
                -0.1,
                ['hct-white', 'hct-blue'],
            ],
            'rule-product-condition-no-primary-site-store' => [
                [
                    'apply' => CatalogPricingRuleRecord::APPLY_BY_PERCENT,
                    'name' => '10% off',
                    'enabled' => true,
                    'applyAmount' => -0.1,
                    'applyPriceType' => CatalogPricingRuleRecord::APPLY_PRICE_TYPE_PRICE,
                    'isPromotionalPrice' => false,
                    'storeId' => fn() => Plugin::getInstance()->getStores()->getStoreByHandle('ukStore')->id,
                    '_conditionRules' => [
                        'productCondition' => [
                            [
                                'class' => ProductTypeConditionRule::class,
                                'operator' => 'in',
                                'values' => fn(): array => [(new Query())->select('uid')->from(Table::PRODUCTTYPES)->where(['handle' => 'ukOnly'])->scalar()],
                            ],
                        ],
                    ],
                ],
                1002,
                -0.1,
                ['ddb-red'],
            ],
        ];
    }

    public function testGeneratePricesWithEmptyRulesDoesNothing(): void
    {
        $this->_createRule($this->_percentOffRuleConfig('10% off'));
        Plugin::getInstance()->getCatalogPricing()->generateCatalogPrices();

        $totalCount = $this->_countCatalogPrices();
        $rulePriceCount = $this->_countCatalogPrices(true);
        self::assertGreaterThan(0, $rulePriceCount);

        Plugin::getInstance()->getCatalogPricing()->generateCatalogPrices(null, []);

        self::assertSame($totalCount, $this->_countCatalogPrices());
        self::assertSame($rulePriceCount, $this->_countCatalogPrices(true));
    }

    /**
     * @see https://github.com/craftcms/commerce/issues/4374
     */
    public function testJobForDeletedRuleKeepsOtherRulePrices(): void
    {
        $keptRule = $this->_createRule($this->_percentOffRuleConfig('10% off'));
        Plugin::getInstance()->getCatalogPricing()->generateCatalogPrices();
        CatalogPricingQueueRecord::deleteAll();

        $keptRulePriceCount = $this->_countCatalogPrices(true);
        self::assertGreaterThan(0, $keptRulePriceCount);

        $deletedRule = $this->_createRule($this->_percentOffRuleConfig('20% off'));
        Plugin::getInstance()->getCatalogPricingRules()->deleteCatalogPricingRuleById($deletedRule->id);
        Plugin::getInstance()->getCatalogPricing()->flushBufferedCatalogPricingIds();
        self::assertSame(1, (int)CatalogPricingQueueRecord::find()->count());

        (new CatalogPricingJob())->execute(Craft::$app->getQueue());

        self::assertSame($keptRulePriceCount, $this->_countCatalogPrices(true));
        self::assertSame($keptRulePriceCount, $this->_countRulePrices($keptRule->id));
        self::assertSame(0, (int)CatalogPricingQueueRecord::find()->count());
    }

    /**
     * Test that the job drops the memoized rules before processing a row, so rules and their purchasable IDs are fresh.
     */
    public function testJobClearsMemoizedRulesBeforeProcessingARow(): void
    {
        $rule = $this->_createRule($this->_percentOffRuleConfig('10% off'));
        $rulesService = Plugin::getInstance()->getCatalogPricingRules();

        $cached = $rulesService->getAllCatalogPricingRules($rule->storeId)->firstWhere('id', $rule->id);
        self::assertNotNull($cached);
        self::assertSame($cached, $rulesService->getAllCatalogPricingRules($rule->storeId)->firstWhere('id', $rule->id));

        (new CatalogPricingJob())->execute(Craft::$app->getQueue());

        self::assertNotSame($cached, $rulesService->getAllCatalogPricingRules($rule->storeId)->firstWhere('id', $rule->id));
    }

    public function testJobForPartiallyDeletedRulesRegeneratesRemainingRules(): void
    {
        $untouchedRule = $this->_createRule($this->_percentOffRuleConfig('10% off'));
        Plugin::getInstance()->getCatalogPricing()->generateCatalogPrices();
        CatalogPricingQueueRecord::deleteAll();

        $untouchedRulePriceCount = $this->_countRulePrices($untouchedRule->id);
        self::assertGreaterThan(0, $untouchedRulePriceCount);

        $remainingRule = $this->_createRule($this->_percentOffRuleConfig('20% off'));
        $deletedRule = $this->_createRule($this->_percentOffRuleConfig('30% off'));
        Plugin::getInstance()->getCatalogPricingRules()->deleteCatalogPricingRuleById($deletedRule->id);
        Plugin::getInstance()->getCatalogPricing()->flushBufferedCatalogPricingIds();

        /** @var CatalogPricingQueueRecord[] $queueRows */
        $queueRows = CatalogPricingQueueRecord::find()->all();
        self::assertCount(1, $queueRows);
        self::assertSame(CatalogPricingQueueRecord::TYPE_RULE, $queueRows[0]->type);
        self::assertEquals([$remainingRule->id, $deletedRule->id], $queueRows[0]->getIds());
        self::assertSame(0, $this->_countRulePrices($remainingRule->id));

        (new CatalogPricingJob())->execute(Craft::$app->getQueue());

        self::assertSame($untouchedRulePriceCount, $this->_countRulePrices($remainingRule->id));
        self::assertSame($untouchedRulePriceCount, $this->_countRulePrices($untouchedRule->id));
        self::assertSame(0, $this->_countRulePrices($deletedRule->id));
        self::assertSame(0, (int)CatalogPricingQueueRecord::find()->count());
    }

    public function testCustomerRulePriceAppliesToUsersWhoMatchLater(): void
    {
        $variant = $this->_getVariant();
        $user = $this->_createUser('Regular');
        $rule = $this->_createRule($this->_vipRuleConfig());
        Plugin::getInstance()->getCatalogPricing()->generateCatalogPrices();

        self::assertEquals($variant->basePrice, $this->_getSalePrice($variant, $user->id));

        $user->firstName = 'VIP';
        Craft::$app->getElements()->saveElement($user, false);

        self::assertEquals($rule->getRulePriceFromPrice($variant->basePrice), $this->_getSalePrice($variant, $user->id));
        self::assertEquals($variant->basePrice, $this->_getSalePrice($variant));
    }

    public function testCustomerRulePriceStaysRestrictedWhenNoUsersMatch(): void
    {
        $variant = $this->_getVariant();
        $user = $this->_createUser('VIP');
        $rule = $this->_createRule($this->_vipRuleConfig());
        Plugin::getInstance()->getCatalogPricing()->generateCatalogPrices();

        self::assertEquals($rule->getRulePriceFromPrice($variant->basePrice), $this->_getSalePrice($variant, $user->id));
        self::assertEquals($variant->basePrice, $this->_getSalePrice($variant));

        $user->firstName = 'Regular';
        Craft::$app->getElements()->saveElement($user, false);

        self::assertEquals($variant->basePrice, $this->_getSalePrice($variant, $user->id));
        self::assertEquals($variant->basePrice, $this->_getSalePrice($variant));
    }

    public function testGeneratePricesKeepsScheduledRulesAndSkipsEndedRules(): void
    {
        $variant = $this->_getVariant();
        $scheduledRule = $this->_createRule(array_merge($this->_percentOffRuleConfig('Starts tomorrow'), [
            'dateFrom' => new DateTime('+1 day'),
        ]));
        $endedRule = $this->_createRule(array_merge($this->_percentOffRuleConfig('Ended yesterday'), [
            'dateTo' => new DateTime('-1 day'),
        ]));

        Plugin::getInstance()->getCatalogPricing()->generateCatalogPrices();

        self::assertGreaterThan(0, $this->_countRulePrices($scheduledRule->id));
        self::assertSame(0, $this->_countRulePrices($endedRule->id));
        self::assertEquals($variant->basePrice, $this->_getSalePrice($variant));

        Plugin::getInstance()->getCatalogPricing()->generateCatalogPrices([$variant->id]);

        self::assertTrue((new Query())
            ->from(Table::CATALOG_PRICING)
            ->where(['catalogPricingRuleId' => $scheduledRule->id, 'purchasableId' => $variant->id])
            ->exists());
    }

    /**
     * @see https://github.com/craftcms/commerce/issues/4507
     */
    public function testHasCatalogPricingRulesIgnoresDisabledRules(): void
    {
        $rulesService = Plugin::getInstance()->getCatalogPricingRules();
        $rule = $this->_createRule(array_merge($this->_percentOffRuleConfig('Disabled'), [
            'enabled' => false,
        ]));

        self::assertFalse($rulesService->hasCatalogPricingRules());

        $rule->enabled = true;
        $rulesService->saveCatalogPricingRule($rule);

        self::assertTrue($rulesService->hasCatalogPricingRules());
    }

    /**
     * @see https://github.com/craftcms/commerce/issues/4507
     */
    public function testQueriesOnlyJoinCatalogPricesToUsePrices(): void
    {
        $variant = $this->_getVariant();
        $user = $this->_createUser('VIP');
        $rule = $this->_createRule($this->_percentOffRuleConfig('10% off'));
        $vipRule = $this->_createRule(array_merge($this->_vipRuleConfig(), ['applyAmount' => -0.2]));
        Plugin::getInstance()->getCatalogPricing()->generateCatalogPrices();
        $vipPrice = $vipRule->getRulePriceFromPrice($variant->basePrice);

        $variantQuery = Variant::find()->id($variant->id)->forCustomer($user->id);
        self::assertStringNotContainsString('catalogprices', $variantQuery->createCommand()->getRawSql());
        self::assertEquals($vipPrice, $variantQuery->asArray()->one()['price']);
        self::assertEquals($rule->getRulePriceFromPrice($variant->basePrice), Variant::find()->id($variant->id)->asArray()->one()['price']);

        $variantQuery = Variant::find()->id($variant->id)->forCustomer($user->id)->orderBy(['price' => SORT_ASC]);
        self::assertStringContainsString('catalogprices', $variantQuery->createCommand()->getRawSql());
        self::assertEquals($vipPrice, $variantQuery->asArray()->one()['price']);

        self::assertEquals($vipPrice, Variant::find()->id($variant->id)->forCustomer($user->id)->min('price'));

        $variantQuery = Variant::find()->id($variant->id)->andWhere(['exists', (new Query())
            ->from(Table::PURCHASABLES_STORES . ' ps')
            ->where('[[ps.purchasableId]] = [[elements.id]] AND [[ps.basePrice]] > [[catalogprices.price]]'),
        ]);
        self::assertSame(1, (int)$variantQuery->count());

        $product = $variant->getOwner();
        $defaultPrice = $rule->getRulePriceFromPrice($product->getDefaultVariant()->basePrice);

        $productQuery = Product::find()->id($product->id);
        self::assertStringNotContainsString('catalogprices', $productQuery->createCommand()->getRawSql());
        self::assertEquals($defaultPrice, $productQuery->asArray()->one()['defaultPrice']);

        $productQuery = Product::find()->id($product->id)->orderBy(['defaultPrice' => SORT_ASC]);
        self::assertStringContainsString('catalogprices', $productQuery->createCommand()->getRawSql());
        self::assertEquals($defaultPrice, $productQuery->asArray()->one()['defaultPrice']);
    }

    private function _vipRuleConfig(): array
    {
        return array_merge($this->_percentOffRuleConfig('VIP 10% off'), [
            // These tests look up prices for users who aren't logged in, so the rule can't require a login
            'requireCustomerLogin' => false,
            '_conditionRules' => [
                'customerCondition' => [
                    [
                        'class' => FirstNameConditionRule::class,
                        'operator' => '=',
                        'value' => 'VIP',
                    ],
                ],
            ],
        ]);
    }

    private function _getVariant(): Variant
    {
        /** @var ProductFixture $productsFixture */
        $productsFixture = $this->tester->grabFixture('products');

        return $productsFixture->getElement('rad-hoodie')->getVariants()->first();
    }

    private function _getSalePrice(Variant $variant, ?int $userId = null): float
    {
        return (float)Plugin::getInstance()->getCatalogPricing()
            ->createCatalogPricesQuery(userId: $userId, storeId: 1)
            ->andWhere(['purchasableId' => $variant->id])
            ->one()['salePrice'];
    }

    private function _createUser(string $firstName): User
    {
        $user = new User();
        $user->username = 'catalog-pricing-test';
        $user->email = 'catalog-pricing-test@crafttest.com';
        $user->firstName = $firstName;
        Craft::$app->getElements()->saveElement($user, false);

        $this->_createdUsers[] = $user;

        return $user;
    }

    private function _countRulePrices(int $catalogPricingRuleId): int
    {
        return (int)(new Query())
            ->from(Table::CATALOG_PRICING)
            ->where(['catalogPricingRuleId' => $catalogPricingRuleId])
            ->count();
    }

    private function _countCatalogPrices(bool $rulePricesOnly = false): int
    {
        $query = (new Query())->from(Table::CATALOG_PRICING);

        if ($rulePricesOnly) {
            $query->where(['not', ['catalogPricingRuleId' => null]]);
        }

        return (int)$query->count();
    }

    private function _percentOffRuleConfig(string $name): array
    {
        return [
            'apply' => CatalogPricingRuleRecord::APPLY_BY_PERCENT,
            'name' => $name,
            'enabled' => true,
            'applyAmount' => -0.1,
            'applyPriceType' => CatalogPricingRuleRecord::APPLY_PRICE_TYPE_PRICE,
            'isPromotionalPrice' => false,
            'storeId' => 1,
        ];
    }

    private function _createRule(array $config): CatalogPricingRule
    {
        $rule = new CatalogPricingRule();
        $conditionRules = [];

        if (isset($config['_conditionRules'])) {
            $conditionRules = $config['_conditionRules'];
            unset($config['_conditionRules']);
        }

        foreach ($config as $key => $item) {
            // if the item is a closure, call it to get the value
            $config[$key] = is_callable($item) ? $item() : $item;
        }

        /** @var CatalogPricingRule $rule */
        $rule = \Craft::configure($rule, $config);

        foreach ($conditionRules as $condition => $rules) {
            /** @var BaseCondition $c */
            $c = $rule->$condition;

            foreach ($rules as $r) {
                foreach ($r as $key => $item) {
                    // if the item is a closure, call it to get the value
                    $r[$key] = is_callable($item) ? $item() : $item;
                }

                $c->addConditionRule($c->createConditionRule($r));
            }

            $rule->$condition = $c;
        }

        Plugin::getInstance()->getCatalogPricingRules()->saveCatalogPricingRule($rule);
        Plugin::getInstance()->getCatalogPricing()->flushBufferedCatalogPricingIds();

        $this->_createdRules[] = $rule;

        return $rule;
    }
}

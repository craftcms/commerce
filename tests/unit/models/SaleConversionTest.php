<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\models;

use Codeception\Test\Unit;
use Craft;
use craft\commerce\elements\conditions\purchasables\CatalogPricingRulePurchasableCategoryConditionRule;
use craft\commerce\elements\conditions\purchasables\PurchasableConditionRule;
use craft\commerce\elements\conditions\purchasables\PurchasableTypeConditionRule;
use craft\commerce\elements\Variant;
use craft\commerce\models\CatalogPricingRule;
use craft\commerce\models\Sale;
use craft\commerce\models\SaleConversion;
use craft\commerce\Plugin;
use craft\commerce\records\CatalogPricingQueue as CatalogPricingQueueRecord;
use craft\commerce\records\CatalogPricingRule as CatalogPricingRuleRecord;
use craft\commerce\records\Sale as SaleRecord;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\elements\Category;
use craft\elements\conditions\RelatedToConditionRule;
use craft\elements\conditions\users\GroupConditionRule;
use craft\elements\User;
use craftcommercetests\fixtures\CategoriesFixture;
use craftcommercetests\fixtures\ProductFixture;
use craftcommercetests\fixtures\UserGroupsFixture;
use UnitTester;

/**
 * @since 5.8.0
 */
class SaleConversionTest extends Unit
{
    protected UnitTester $tester;

    /**
     * @var CatalogPricingRule[]
     */
    private array $_createdRules = [];

    public function _fixtures(): array
    {
        return [
            'products' => ['class' => ProductFixture::class],
            'userGroups' => ['class' => UserGroupsFixture::class],
            'categories' => ['class' => CategoriesFixture::class],
        ];
    }

    protected function _after()
    {
        parent::_after();

        // Generating prices truncates a table, which commits the test transaction on MySQL
        foreach ($this->_createdRules as $rule) {
            Plugin::getInstance()->getCatalogPricingRules()->deleteCatalogPricingRuleById($rule->id);
        }
    }

    /**
     * @dataProvider pricesMatchDataProvider
     */
    public function testConvertedRulesGiveTheSalePrice(array $saleConfig, array $skus): void
    {
        $variants = Variant::find()->sku(array_keys($skus))->indexBy('sku')->all();
        if (isset($saleConfig['_skus'])) {
            $saleConfig['purchasableIds'] = array_map(fn(string $sku) => $variants[$sku]->id, $saleConfig['_skus']);
            unset($saleConfig['_skus']);
        }
        if (isset($saleConfig['_categories'])) {
            $saleConfig['categoryIds'] = Category::find()->title($saleConfig['_categories'])->ids();
            self::assertCount(count($saleConfig['_categories']), $saleConfig['categoryIds']);
            unset($saleConfig['_categories']);
        }
        if (isset($saleConfig['_productRelations'])) {
            foreach ($saleConfig['_productRelations'] as $categoryTitle => $sku) {
                $this->_relateCategoryToProduct($categoryTitle, $sku);
            }
            unset($saleConfig['_productRelations']);
        }
        $sale = $this->_createSale($saleConfig);

        $salePrices = [];
        foreach ($variants as $sku => $variant) {
            $salePrices[$sku] = Plugin::getInstance()->getSales()->getSalePriceForPurchasable($variant);
            self::assertSame($skus[$sku], $salePrices[$sku] < $variant->basePrice, "$sku matches the sale");
        }

        $this->_convert($sale);

        foreach (Variant::find()->sku(array_keys($skus))->indexBy('sku')->all() as $sku => $variant) {
            self::assertEquals($skus[$sku] ? $salePrices[$sku] : null, $variant->getPromotionalPrice(), $sku);
        }
    }

    public function pricesMatchDataProvider(): array
    {
        return [
            'purchasables' => [
                ['apply' => SaleRecord::APPLY_BY_PERCENT, 'applyAmount' => -0.1, '_skus' => ['rad-hood']],
                ['rad-hood' => true, 'hct-white' => false],
            ],
            'all purchasables to flat' => [
                ['apply' => SaleRecord::APPLY_TO_FLAT, 'applyAmount' => -5, 'allPurchasables' => true],
                ['rad-hood' => true, 'hct-white' => true],
            ],
            'by flat' => [
                ['apply' => SaleRecord::APPLY_BY_FLAT, 'applyAmount' => -3.5, '_skus' => ['hct-white', 'hct-blue']],
                ['rad-hood' => false, 'hct-white' => true, 'hct-blue' => true],
            ],
            // The fixture categories are related to the `hct-white` variant, with the category as the source
            'categories either way' => [
                self::_categorySaleConfig(SaleRecord::CATEGORY_RELATIONSHIP_TYPE_BOTH),
                ['rad-hood' => false, 'hct-white' => true, 'hct-blue' => false],
            ],
            'categories as the source' => [
                self::_categorySaleConfig(SaleRecord::CATEGORY_RELATIONSHIP_TYPE_TARGET),
                ['rad-hood' => false, 'hct-white' => true, 'hct-blue' => false],
            ],
            'categories as the target' => [
                self::_categorySaleConfig(SaleRecord::CATEGORY_RELATIONSHIP_TYPE_SOURCE),
                ['rad-hood' => false, 'hct-white' => false, 'hct-blue' => false],
            ],
            'categories related to the product' => [
                self::_categorySaleConfig(SaleRecord::CATEGORY_RELATIONSHIP_TYPE_BOTH, ['Commerce Category #2' => 'rad-hood']),
                ['rad-hood' => true, 'hct-white' => true, 'hct-blue' => false],
            ],
            'categories and purchasables' => [
                array_merge(self::_categorySaleConfig(SaleRecord::CATEGORY_RELATIONSHIP_TYPE_BOTH, ['Commerce Category #2' => 'rad-hood']), [
                    'allPurchasables' => false,
                    '_skus' => ['rad-hood', 'hct-blue'],
                ]),
                ['rad-hood' => true, 'hct-white' => false, 'hct-blue' => false],
            ],
        ];
    }

    private static function _categorySaleConfig(string $relationshipType, array $productRelations = []): array
    {
        return [
            'apply' => SaleRecord::APPLY_BY_PERCENT,
            'applyAmount' => -0.15,
            'allPurchasables' => true,
            'allCategories' => false,
            'categoryRelationshipType' => $relationshipType,
            '_categories' => ['Commerce Category #2'],
            '_productRelations' => $productRelations,
        ];
    }

    public function testConvertedRulesSkipPurchasablesThatArentPromotable(): void
    {
        $variant = Variant::find()->sku('rad-hood')->one();
        $variant->promotable = false;
        Craft::$app->getElements()->saveElement($variant, false);

        $sale = $this->_createSale(['apply' => SaleRecord::APPLY_BY_PERCENT, 'applyAmount' => -0.1, 'allPurchasables' => true]);
        $rule = SaleConversion::create($sale, 1)->rules[0];

        self::assertInstanceOf(PurchasableTypeConditionRule::class, $rule->getPurchasableCondition()->getConditionRules()[0]);
        self::assertNotContains($variant->id, $rule->getPurchasableIds());
        self::assertContains(Variant::find()->sku('hct-white')->one()->id, $rule->getPurchasableIds());
    }

    public function testCategorySaleBecomesPurchasableAndProductRules(): void
    {
        $sale = $this->_createSale([
            'apply' => SaleRecord::APPLY_BY_PERCENT,
            'applyAmount' => -0.2,
            'allPurchasables' => true,
            'allCategories' => false,
            'categoryIds' => [$this->_productId('rad-hood')],
            'categoryRelationshipType' => SaleRecord::CATEGORY_RELATIONSHIP_TYPE_SOURCE,
            'allGroups' => false,
            'userGroupIds' => [1000, 1001],
        ]);

        $conversion = SaleConversion::create($sale, 1);
        [$purchasableRule, $productRule] = $conversion->rules;

        $categoryRule = $purchasableRule->getPurchasableCondition()->getConditionRules()[0];
        self::assertInstanceOf(CatalogPricingRulePurchasableCategoryConditionRule::class, $categoryRule);
        self::assertSame(CatalogPricingRulePurchasableCategoryConditionRule::CATEGORY_RELATIONSHIP_TYPE_TARGET, $categoryRule->categoryRelationshipType);

        $relatedToRule = $productRule->getProductCondition()->getConditionRules()[0];
        self::assertInstanceOf(RelatedToConditionRule::class, $relatedToRule);
        self::assertEquals($sale->getCategoryIds(), $relatedToRule->getElementIds());

        foreach ($conversion->rules as $rule) {
            /** @var GroupConditionRule $groupRule */
            $groupRule = $rule->getCustomerCondition()->getConditionRules()[0];
            self::assertEqualsCanonicalizing(['usergroup-1000-------------------uid', 'usergroup-1001-------------------uid'], $groupRule->getValues());
            self::assertTrue($rule->requireCustomerLogin);
            self::assertTrue($rule->enabled);
        }

        self::assertCount(1, $conversion->notes);
    }

    public function testSaleThatNeverAppliedBecomesDisabledRule(): void
    {
        $sale = $this->_createSale(['apply' => SaleRecord::APPLY_BY_PERCENT, 'applyAmount' => -0.1, 'allPurchasables' => true, 'allGroups' => false]);

        $conversion = SaleConversion::create($sale, 1);

        self::assertFalse($conversion->rules[0]->enabled);
        self::assertCount(1, $conversion->notes);
    }

    public function testTrashedPurchasablesAreDropped(): void
    {
        $kept = Variant::find()->sku('hct-white')->one();
        $trashed = Variant::find()->sku('hct-blue')->one();
        $sale = $this->_createSale(['apply' => SaleRecord::APPLY_BY_PERCENT, 'applyAmount' => -0.1, 'purchasableIds' => [$kept->id, $trashed->id]]);
        Craft::$app->getElements()->deleteElement($trashed);

        $conversion = SaleConversion::create($sale, 1);

        /** @var PurchasableConditionRule $purchasableRule */
        $purchasableRule = $conversion->rules[0]->getPurchasableCondition()->getConditionRules()[0];
        self::assertSame([$kept->id], $purchasableRule->getElementIds());
        self::assertStringContainsString((string)$trashed->id, $conversion->notes[0]);
    }

    public function testReportListsOnlyPricesThatChange(): void
    {
        $radHood = Variant::find()->sku('rad-hood')->one();
        $first = $this->_createSale(['apply' => SaleRecord::APPLY_BY_PERCENT, 'applyAmount' => -0.1, 'purchasableIds' => [$radHood->id], 'sortOrder' => 1]);
        $sales = Plugin::getInstance()->getSales();

        self::assertSame([], $sales->getConversionPriceDifferences($sales->getCatalogPricingRuleConversions()));

        $second = $this->_createSale(['apply' => SaleRecord::APPLY_BY_PERCENT, 'applyAmount' => -0.1, 'purchasableIds' => [$radHood->id], 'sortOrder' => 2]);
        $differences = $sales->getConversionPriceDifferences($sales->getCatalogPricingRuleConversions());

        // Guests and each of the three user groups get both sales
        self::assertCount(4, $differences);
        self::assertSame('rad-hood', $differences[0]['sku']);
        self::assertEquals(99.19, $differences[0]['salePrice']);
        self::assertEquals(111.59, $differences[0]['rulePrice']);
        self::assertEqualsCanonicalizing([$first->id, $second->id], $differences[0]['saleIds']);
    }

    public function testReportExplainsStopProcessingDifferences(): void
    {
        $radHood = Variant::find()->sku('rad-hood')->one();
        $stopping = $this->_createSale(['apply' => SaleRecord::APPLY_BY_PERCENT, 'applyAmount' => -0.1, 'purchasableIds' => [$radHood->id], 'stopProcessing' => true]);
        $later = $this->_createSale(['apply' => SaleRecord::APPLY_BY_PERCENT, 'applyAmount' => -0.5, 'purchasableIds' => [$radHood->id]]);
        $sales = Plugin::getInstance()->getSales();
        $sales->reorderSales([$stopping->id, $later->id]);

        $differences = $sales->getConversionPriceDifferences($sales->getCatalogPricingRuleConversions());

        // Only the first sale applies, but the second sale’s rule gives a lower price
        self::assertCount(4, $differences);
        self::assertSame([$stopping->id], $differences[0]['saleIds']);
        self::assertSame('A sale stops processing later sales, and rules can’t.', $differences[0]['reason']);
    }

    public function testReportMatchesCategorySalesThroughTheProduct(): void
    {
        $this->_relateCategoryToProduct('Commerce Category #2', 'rad-hood');
        $radHood = Variant::find()->sku('rad-hood')->one();
        $categorySale = $this->_createSale([
            'apply' => SaleRecord::APPLY_BY_PERCENT,
            'applyAmount' => -0.1,
            'allPurchasables' => true,
            'allCategories' => false,
            'categoryIds' => [Category::find()->title('Commerce Category #2')->one()->id],
            'categoryRelationshipType' => SaleRecord::CATEGORY_RELATIONSHIP_TYPE_BOTH,
        ]);
        $purchasableSale = $this->_createSale(['apply' => SaleRecord::APPLY_BY_PERCENT, 'applyAmount' => -0.1, 'purchasableIds' => [$radHood->id]]);
        $sales = Plugin::getInstance()->getSales();

        $differences = array_values(array_filter(
            $sales->getConversionPriceDifferences($sales->getCatalogPricingRuleConversions()),
            fn($difference) => $difference['sku'] === 'rad-hood',
        ));

        // The variant matches the category sale only through its product’s relation
        self::assertCount(4, $differences);
        self::assertEqualsCanonicalizing([$categorySale->id, $purchasableSale->id], $differences[0]['saleIds']);
    }

    public function testReportComparesCustomersInSeveralGroups(): void
    {
        $radHood = Variant::find()->sku('rad-hood')->one();
        $this->_createSale(['apply' => SaleRecord::APPLY_BY_PERCENT, 'applyAmount' => -0.1, 'purchasableIds' => [$radHood->id], 'allGroups' => false, 'userGroupIds' => [1000]]);
        $this->_createSale(['apply' => SaleRecord::APPLY_BY_PERCENT, 'applyAmount' => -0.1, 'purchasableIds' => [$radHood->id], 'allGroups' => false, 'userGroupIds' => [1001]]);
        $admin = User::find()->admin()->one();
        Craft::$app->getUsers()->assignUserToGroups($admin->id, [1000, 1001]);
        $sales = Plugin::getInstance()->getSales();

        $differences = $sales->getConversionPriceDifferences($sales->getCatalogPricingRuleConversions());
        Craft::$app->getUsers()->assignUserToGroups($admin->id, []);

        // Each group alone gets one sale, but a member of both gets both
        self::assertSame(['Group 1 + Group 2'], array_column($differences, 'customer'));
    }

    public function testReportSkipsCategorySalesWithNoCategories(): void
    {
        $radHood = Variant::find()->sku('rad-hood')->one();
        $this->_createSale(['apply' => SaleRecord::APPLY_BY_PERCENT, 'applyAmount' => -0.5, 'allPurchasables' => true, 'allCategories' => false]);
        $this->_createSale(['apply' => SaleRecord::APPLY_BY_PERCENT, 'applyAmount' => -0.1, 'purchasableIds' => [$radHood->id]]);
        $sales = Plugin::getInstance()->getSales();

        self::assertSame([], $sales->getConversionPriceDifferences($sales->getCatalogPricingRuleConversions()));
    }

    public function testReportIgnoresSalePricesAboveTheBasePrice(): void
    {
        $radHood = Variant::find()->sku('rad-hood')->one();
        $this->_createSale(['apply' => SaleRecord::APPLY_TO_FLAT, 'applyAmount' => -($radHood->basePrice + 10), 'purchasableIds' => [$radHood->id]]);
        $sales = Plugin::getInstance()->getSales();

        // Shoppers pay the base price before and after
        self::assertSame([], $sales->getConversionPriceDifferences($sales->getCatalogPricingRuleConversions()));
    }

    public function testReportComparesGroupSalesPerGroup(): void
    {
        $radHood = Variant::find()->sku('rad-hood')->one();
        $this->_createSale(['apply' => SaleRecord::APPLY_BY_PERCENT, 'applyAmount' => -0.1, 'purchasableIds' => [$radHood->id]]);
        $this->_createSale(['apply' => SaleRecord::APPLY_BY_PERCENT, 'applyAmount' => -0.1, 'purchasableIds' => [$radHood->id], 'allGroups' => false, 'userGroupIds' => [1000]]);
        $sales = Plugin::getInstance()->getSales();

        $differences = $sales->getConversionPriceDifferences($sales->getCatalogPricingRuleConversions());

        self::assertSame(['Group 1'], array_column($differences, 'customer'));
    }

    public function testConvertReplacesSalesAndQueuesPrices(): void
    {
        $radHood = Variant::find()->sku('rad-hood')->one();
        $sale = $this->_createSale(['apply' => SaleRecord::APPLY_BY_PERCENT, 'applyAmount' => -0.1, 'purchasableIds' => [$radHood->id]]);
        $sales = Plugin::getInstance()->getSales();
        $conversions = $sales->getCatalogPricingRuleConversions();
        CatalogPricingQueueRecord::deleteAll();

        $sales->convertToCatalogPricingRules($conversions);
        array_push($this->_createdRules, ...$conversions[0]->rules);

        self::assertSame([], $sales->getAllSales());
        self::assertNotNull($conversions[0]->rules[0]->id);
        self::assertStringContainsString("#$sale->id", $conversions[0]->rules[0]->description);
        self::assertSame(1, (int)CatalogPricingQueueRecord::find()->where(['type' => CatalogPricingQueueRecord::TYPE_PURCHASABLE])->count());
        // The full rebuild covers the new rules, so they don’t queue their own
        self::assertSame(0, (int)CatalogPricingQueueRecord::find()->where(['type' => CatalogPricingQueueRecord::TYPE_RULE])->count());
    }

    public function testConvertChangesNothingWhenARuleFails(): void
    {
        $radHood = Variant::find()->sku('rad-hood')->one();
        $this->_createSale(['apply' => SaleRecord::APPLY_BY_PERCENT, 'applyAmount' => -0.1, 'purchasableIds' => [$radHood->id]]);
        $this->_createSale(['apply' => SaleRecord::APPLY_BY_PERCENT, 'applyAmount' => -0.1, 'purchasableIds' => [$radHood->id]]);
        $sales = Plugin::getInstance()->getSales();
        $conversions = $sales->getCatalogPricingRuleConversions();
        $conversions[1]->rules[0]->apply = 'invalid';
        $ruleCount = (int)CatalogPricingRuleRecord::find()->count();

        try {
            $sales->convertToCatalogPricingRules($conversions);
            self::fail('The conversion should have failed.');
        } catch (\yii\base\Exception) {
        }

        self::assertCount(2, $sales->getAllSales());
        self::assertSame($ruleCount, (int)CatalogPricingRuleRecord::find()->count());
    }

    private function _createSale(array $config): Sale
    {
        $sale = new Sale(array_merge([
            'name' => 'Test sale',
            'enabled' => true,
            'allGroups' => true,
            'allPurchasables' => false,
            'allCategories' => true,
        ], array_diff_key($config, array_flip(['purchasableIds', 'categoryIds', 'userGroupIds']))));
        $sale->setPurchasableIds($config['purchasableIds'] ?? []);
        $sale->setCategoryIds($config['categoryIds'] ?? []);
        $sale->setUserGroupIds($config['userGroupIds'] ?? []);

        Plugin::getInstance()->getSales()->saveSale($sale);

        return Plugin::getInstance()->getSales()->getSaleById($sale->id);
    }

    private function _convert(Sale $sale): void
    {
        $storeId = Plugin::getInstance()->getStores()->getPrimaryStore()->id;
        foreach (SaleConversion::create($sale, $storeId)->rules as $rule) {
            Plugin::getInstance()->getCatalogPricingRules()->saveCatalogPricingRule($rule);
            $this->_createdRules[] = $rule;
        }
        Plugin::getInstance()->getSales()->deleteSaleById($sale->id);
        Plugin::getInstance()->getCatalogPricing()->generateCatalogPrices();
    }

    private function _relateCategoryToProduct(string $categoryTitle, string $sku): void
    {
        Craft::$app->getDb()->createCommand()->insert(CraftTable::RELATIONS, [
            'fieldId' => (new Query())->select(['id'])->from(CraftTable::FIELDS)->where(['handle' => 'commerceProductVariants'])->scalar(),
            'sourceId' => Category::find()->title($categoryTitle)->one()->id,
            'targetId' => $this->_productId($sku),
            'sortOrder' => 1,
        ])->execute();
    }

    private function _productId(string $sku): int
    {
        return Variant::find()->sku($sku)->one()->getOwnerId();
    }
}

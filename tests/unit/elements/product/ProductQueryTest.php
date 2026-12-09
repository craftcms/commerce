<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace unit\elements\product;

use Codeception\Test\Unit;
use craft\commerce\elements\db\ProductQuery;
use craft\commerce\elements\db\VariantQuery;
use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craftcommercetests\fixtures\ProductFixture;
use UnitTester;

/**
 * ProductQueryTest
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.3.0
 */
class ProductQueryTest extends Unit
{
    /**
     * @var UnitTester
     */
    protected $tester;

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
     * @return void
     */
    public function testQuery(): void
    {
        self::assertInstanceOf(ProductQuery::class, Product::find());
    }

    /**
     * @param int $count
     * @return void
     * @dataProvider defaultPriceDataProvider
     */
    public function testDefaultPrice(mixed $price, int $count): void
    {
        $query = Product::find();

        self::assertTrue(method_exists($query, 'defaultPrice'));
        $query->defaultPrice($price);

        self::assertCount($count, $query->all());
    }

    /**
     * @return array[]
     */
    public function defaultPriceDataProvider(): array
    {
        return [
            'exact-results' => [123.99, 1],
            'exact-no-results' => [999, 0],
            'greater-than-results' => ['> 1', 2],
            'greater-than-no-results' => ['> 999', 0],
            'less-than-results' => ['< 150', 2],
            'less-than-no-results' => ['< 1', 0],
            'range-results' => [['and', '> 5', '< 200'], 2],
            'range-no-results' => [['and', '> 500', '< 2000'], 0],
            'in-results' => [[123.99, 19.99], 2],
            'in-no-results' => [[1, 2], 0],
        ];
    }

    /**
     * @param VariantQuery $variantQuery
     * @param int $count
     * @return void
     * @dataProvider hasVariantDataProvider
     */
    public function testHasVariant(VariantQuery $variantQuery, int $count): void
    {
        $query = Product::find();

        self::assertTrue(method_exists($query, 'hasVariant'));
        $query->hasVariant($variantQuery);

        self::assertCount($count, $query->all());
    }

    /**
     * @return array[]
     */
    public function hasVariantDataProvider(): array
    {
        return [
            'no-params' => [Variant::find(), 2],
            'specific-variant' => [Variant::find()->sku('rad-hood'), 1],
        ];
    }

    /**
     * @param array $criteria
     * @param int $count
     * @return void
     * @dataProvider hasVariantCriteriaDataProvider
     */
    public function testHasVariantCriteria(array $criteria, int $count): void
    {
        self::assertCount($count, Product::find()->hasVariant($criteria)->all());
    }

    /**
     * @return array[]
     */
    public function hasVariantCriteriaDataProvider(): array
    {
        return [
            'specific-variant' => [['sku' => 'rad-hood'], 1],
            'where-ignored' => [['where' => '0=1'], 2],
            'sku-where-ignored' => [['sku' => 'rad-hood', 'where' => ['commerce_variants.sku' => 'hct-blue']], 1],
            'nested-has-product-where-ignored' => [['hasProduct' => ['where' => '0=1']], 2],
        ];
    }

    /**
     * @return void
     * @dataProvider withVariantsDataProvider
     */
    public function testWithVariants(ProductQuery $query, int $count, ?array $variantQuery, ?string $title): void
    {
        $with = ['variants'];

        if (!empty($variantQuery)) {
            $query->hasVariant($variantQuery);
            $with = [
                ['variants', $variantQuery],
            ];
        }

        $query->with($with);

        $results = $query->all();

        self::assertCount($count, $results);
        if ($count) {
            /** @var Product $product */
            $product = $results[0];
            self::assertInstanceOf(Variant::class, $product->getVariants()[0]);
            self::assertEquals($title, $product->title);
        }
    }

    public function withVariantsDataProvider(): array
    {
        return [
            'no-params' => [Product::find(), 2, null, 'Hypercolor T-Shirt'],
            'specific-variant' => [Product::find(), 1, ['sku' => 'rad-hood'], 'Rad Hoodie'],
        ];
    }

    /**
     * @param array $orderBy
     * @param array $expected
     * @return void
     * @dataProvider orderByDataProvider
     */
    public function testOrderBy(array $orderBy, array $expected): void
    {
        $query = Product::find();

        $query->orderBy($orderBy);
        $results = $query->all();

        self::assertCount(2, $results);

        foreach ($expected as $index => $title) {
            self::assertEquals($title, $results[$index]->title);
        }
    }

    public function orderByDataProvider(): array
    {
        return [
            'title-asc' => [['title' => SORT_ASC], ['Hypercolor T-Shirt', 'Rad Hoodie']],
            'title-desc' => [['title' => SORT_DESC], ['Rad Hoodie', 'Hypercolor T-Shirt']],
            'default-price-asc' => [['defaultPrice' => SORT_ASC], ['Hypercolor T-Shirt', 'Rad Hoodie']],
            'default-price-desc' => [['defaultPrice' => SORT_DESC], ['Rad Hoodie', 'Hypercolor T-Shirt']],
        ];
    }
}

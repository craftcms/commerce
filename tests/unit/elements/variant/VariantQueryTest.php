<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace unit\elements\variant;

use Codeception\Test\Unit;
use craft\commerce\elements\db\VariantQuery;
use craft\commerce\elements\Variant;
use craftcommercetests\fixtures\ProductFixture;
use UnitTester;

/**
 * VariantQueryTest
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.12.5
 */
class VariantQueryTest extends Unit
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
        self::assertInstanceOf(VariantQuery::class, Variant::find());
    }

    /**
     * @param array $criteria
     * @param array $expectedSkus
     * @return void
     * @dataProvider hasProductCriteriaDataProvider
     */
    public function testHasProductCriteria(array $criteria, array $expectedSkus): void
    {
        $skus = array_map(fn(Variant $variant) => $variant->getSku(), Variant::find()->hasProduct($criteria)->all());
        sort($skus);

        self::assertSame($expectedSkus, $skus);
    }

    /**
     * @return array[]
     */
    public function hasProductCriteriaDataProvider(): array
    {
        return [
            'specific-product' => [['slug' => 'rad-hoodie'], ['rad-hood']],
            'where-ignored' => [['slug' => 'rad-hoodie', 'where' => '0=1'], ['rad-hood']],
            'nested-has-variant-where-ignored' => [['hasVariant' => ['sku' => 'hct-blue', 'where' => '0=1']], ['hct-blue', 'hct-white']],
        ];
    }
}

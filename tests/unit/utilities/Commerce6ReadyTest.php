<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\utilities;

use Codeception\Test\Unit;
use craft\commerce\models\Sale;
use craft\commerce\Plugin;
use craft\commerce\utilities\Commerce6Ready;

/**
 * @since 5.8.0
 */
class Commerce6ReadyTest extends Unit
{
    public function testSalesCheckListsSalesUntilTheyreConverted(): void
    {
        self::assertTrue($this->_salesCheck()['ready']);

        $sale = new Sale(['name' => 'Winter sale', 'apply' => 'byPercent', 'applyAmount' => -0.1, 'allGroups' => true, 'allPurchasables' => true, 'allCategories' => true]);
        Plugin::getInstance()->getSales()->saveSale($sale);

        $check = $this->_salesCheck();
        self::assertFalse($check['ready']);
        self::assertSame('Sale “Winter sale”', $check['items'][0]['label']);
        self::assertSame($sale->getCpEditUrl(), $check['items'][0]['url']);
        self::assertStringContainsString('commerce/sales/convert-to-catalog-pricing-rules --dry-run', $check['instructions']);
    }

    private function _salesCheck(): array
    {
        foreach (Commerce6Ready::checks() as $check) {
            if ($check['label'] === 'Convert sales to catalog pricing rules') {
                return $check;
            }
        }

        self::fail('The sales check is missing.');
    }
}

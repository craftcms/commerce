<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\console\controllers;

use Craft;
use craft\commerce\console\Controller;
use craft\commerce\models\SaleConversion;
use craft\commerce\Plugin;
use craft\helpers\Console;
use craft\helpers\FileHelper;
use craft\helpers\Json;
use yii\console\ExitCode;

/**
 * Manages sales.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.8.0
 */
class SalesController extends Controller
{
    /**
     * @var bool Whether to only write the report, without converting anything
     */
    public bool $dryRun = false;

    /**
     * @inheritdoc
     */
    public function options($actionID): array
    {
        $options = parent::options($actionID);
        if ($actionID === 'convert-to-catalog-pricing-rules') {
            $options[] = 'dryRun';
        }

        return $options;
    }

    /**
     * Converts every sale into catalog pricing rules, as Commerce 6 doesn’t support sales.
     *
     * A backup of the sales and a report of the prices that would change are saved to `storage/commerce/` first.
     */
    public function actionConvertToCatalogPricingRules(): int
    {
        $sales = Plugin::getInstance()->getSales();
        $conversions = $sales->getCatalogPricingRuleConversions();

        if (empty($conversions)) {
            $this->stdout('There are no sales to convert.' . PHP_EOL, Console::FG_GREEN);
            return ExitCode::OK;
        }

        $this->stdout('Comparing prices ... ');
        $differences = $sales->getConversionPriceDifferences($conversions);
        $this->stdout('done' . PHP_EOL . PHP_EOL, Console::FG_GREEN);

        $this->table(['Sale', 'Rules', 'Notes'], array_map(fn(SaleConversion $conversion) => [
            sprintf('#%s %s', $conversion->sale->id, $conversion->sale->name),
            count($conversion->rules),
            implode(' ', $conversion->notes),
        ], $conversions));

        if (empty($differences)) {
            $this->stdout(PHP_EOL . 'No prices change.' . PHP_EOL, Console::FG_GREEN);
        } else {
            $this->stdout(PHP_EOL . sprintf('%d prices change:', count($differences)) . PHP_EOL, Console::FG_YELLOW);
            $this->table(['SKU', 'Customer', 'Sale price', 'Rule price', 'Sales', 'Reason'], array_map(fn(array $row) => [
                $row['sku'],
                $row['customer'],
                $row['salePrice'],
                $row['rulePrice'],
                implode(', ', $row['saleIds']),
                $row['reason'],
            ], $differences));
        }

        $path = $this->_writeReport($conversions, $differences);
        $this->stdout(PHP_EOL . "Saved the backup and report to $path" . PHP_EOL);

        if ($this->dryRun) {
            $this->stdout('Dry run, so nothing was converted.' . PHP_EOL, Console::FG_GREEN);
            return ExitCode::OK;
        }

        if (!$this->confirm(sprintf('Replace %d sales with catalog pricing rules and delete them?', count($conversions)))) {
            return ExitCode::OK;
        }

        try {
            $sales->convertToCatalogPricingRules($conversions);
        } catch (\Throwable $e) {
            // The sales are only gone if the transaction committed and queuing the price rebuild failed afterward
            if ($sales->getAllSales() === []) {
                $this->stderr('Converted the sales, but couldn’t queue the catalog price rebuild: ' . $e->getMessage() . PHP_EOL, Console::FG_RED);
                $this->stderr('Run `php craft commerce/pricing-catalog/generate` to rebuild the prices.' . PHP_EOL, Console::FG_RED);
            } else {
                $this->stderr('Nothing was converted: ' . $e->getMessage() . PHP_EOL, Console::FG_RED);
            }
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $ruleCount = array_sum(array_map(fn(SaleConversion $conversion) => count($conversion->rules), $conversions));
        $this->stdout(sprintf('Converted %d sales into %d catalog pricing rules.', count($conversions), $ruleCount) . PHP_EOL, Console::FG_GREEN);
        $this->stdout('Prices use base prices until the queued catalog pricing job finishes, so run the queue now.' . PHP_EOL, Console::FG_YELLOW);

        return ExitCode::OK;
    }

    /**
     * @param SaleConversion[] $conversions
     * @param array[] $differences
     * @return string The file path
     */
    private function _writeReport(array $conversions, array $differences): string
    {
        $path = Craft::$app->getPath()->getStoragePath() . DIRECTORY_SEPARATOR . 'commerce' . DIRECTORY_SEPARATOR . 'sales-conversion-' . date('Y-m-d-His') . ($this->dryRun ? '-dry-run' : '') . '.json';

        FileHelper::writeToFile($path, Json::encode([
            'dryRun' => $this->dryRun,
            'conversions' => array_map(fn(SaleConversion $conversion) => [
                'sale' => $conversion->sale->toArray() + [
                    'purchasableIds' => $conversion->sale->getPurchasableIds(),
                    'categoryIds' => $conversion->sale->getCategoryIds(),
                    'userGroupIds' => $conversion->sale->getUserGroupIds(),
                ],
                'rules' => array_map(fn($rule) => $rule->getAttributes() + [
                    'customerCondition' => $rule->getCustomerCondition()->getConfig(),
                    'productCondition' => $rule->getProductCondition()->getConfig(),
                    'purchasableCondition' => $rule->getPurchasableCondition()->getConfig(),
                ], $conversion->rules),
                'notes' => $conversion->notes,
            ], $conversions),
            'priceDifferences' => $differences,
        ], JSON_PRETTY_PRINT));

        return $path;
    }
}

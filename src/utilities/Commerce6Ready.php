<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\utilities;

use Craft;
use craft\base\Utility;
use craft\commerce\base\Gateway;
use craft\commerce\db\Table;
use craft\commerce\elements\conditions\purchasables\CatalogPricingRulePurchasableCategoryConditionRule;
use craft\commerce\gateways\Dummy;
use craft\commerce\gateways\Manual;
use craft\commerce\gateways\MissingGateway;
use craft\commerce\Plugin;
use craft\commerce\records\TaxRate as TaxRateRecord;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\elements\Category;
use craft\elements\conditions\RelatedToConditionRule;
use craft\helpers\Json;
use craft\helpers\UrlHelper;

/**
 * Lists what needs to be fixed or updated before upgrading to Commerce 6.
 *
 * @since 5.8.0
 */
class Commerce6Ready extends Utility
{
    /**
     * The minimum PHP version Commerce 6 requires.
     */
    public const MIN_PHP_VERSION = '8.5.0';

    /**
     * Conditions that are stored in the database, by table, as `[label, condition columns, name column]`. Rows without a name column are named after their store.
     */
    private const CONDITION_COLUMNS = [
        Table::CATALOG_PRICING_RULES => ['Catalog pricing rule', ['productCondition', 'variantCondition', 'purchasableCondition', 'customerCondition'], 'name'],
        Table::DISCOUNTS => ['Discount', ['orderCondition', 'customerCondition', 'shippingAddressCondition', 'billingAddressCondition'], 'name'],
        Table::GATEWAYS => ['Gateway', ['orderCondition', 'shippingAddressCondition', 'billingAddressCondition'], 'name'],
        Table::SHIPPINGMETHODS => ['Shipping method', ['orderCondition', 'customerCondition'], 'name'],
        Table::SHIPPINGRULES => ['Shipping rule', ['orderCondition', 'customerCondition'], 'name'],
        Table::STORESETTINGS => ['Store market', ['marketAddressCondition'], null],
    ];

    /**
     * @inheritdoc
     */
    public static function displayName(): string
    {
        return Craft::t('commerce', 'Commerce 6 Ready');
    }

    /**
     * @inheritdoc
     */
    public static function id(): string
    {
        return 'commerce-6-ready';
    }

    /**
     * @inheritdoc
     */
    public static function icon(): ?string
    {
        return 'clipboard-list-check';
    }

    /**
     * @inheritdoc
     */
    public static function contentHtml(): string
    {
        return Craft::$app->getView()->renderTemplate('commerce/_components/utilities/commerce-6-ready', [
            'checks' => self::checks(),
            'manualChecks' => self::manualChecks(),
        ]);
    }

    /**
     * Returns the upgrade checks.
     *
     * Each check has an `id`, a `label`, a `ready` flag, `instructions` (Markdown), and a list of `items` that need
     * attention, each with a `label` and optional `url`, `info` (a command to run), and `group`.
     *
     * @return array<array{id: string, label: string, ready: bool, instructions: string, items: array<array{label: string, url?: string|null, info?: string|null, group?: string}>}>
     */
    public static function checks(): array
    {
        return [
            self::phpCheck(),
            self::categoriesCheck(),
            self::salesCheck(),
            self::subscriptionsCheck(),
            self::taxRatesCheck(),
            self::gatewaysCheck(),
        ];
    }

    /**
     * Returns what needs to be reviewed before upgrading but can't be checked automatically.
     *
     * @return string[]
     */
    public static function manualChecks(): array
    {
        return [
            Craft::t('commerce', 'Custom plugins and modules that use Commerce’s classes or events need to be updated. Commerce 6 events are Laravel events, and order emails are sent as Laravel mailables.'),
            Craft::t('commerce', 'Guest carts don’t carry over to Commerce 6, because cart cookies change.'),
        ];
    }

    private static function phpCheck(): array
    {
        $ready = version_compare(PHP_VERSION, self::MIN_PHP_VERSION, '>=');

        return [
            'id' => 'php',
            'label' => Craft::t('commerce', 'PHP {version} or later', ['version' => self::MIN_PHP_VERSION]),
            'ready' => $ready,
            'instructions' => Craft::t('commerce', 'Commerce 6 requires PHP {version} or later. This server is running PHP {current}.', [
                'version' => self::MIN_PHP_VERSION,
                'current' => PHP_VERSION,
            ]),
            'items' => [],
        ];
    }

    private static function categoriesCheck(): array
    {
        $items = [];

        foreach (Craft::$app->getCategories()->getAllGroups() as $group) {
            $items[] = [
                'label' => Craft::t('commerce', 'Category group “{name}”', ['name' => $group->name]),
                'url' => UrlHelper::cpUrl('settings/categories/' . $group->id),
                'info' => "php craft entrify/categories $group->handle",
                'group' => Craft::t('commerce', 'Convert each category group'),
            ];
        }

        $promotionTables = [
            [Table::DISCOUNT_CATEGORIES, 'discountId', Table::DISCOUNTS, 'Discount', ['p.storeId']],
            [Table::SALE_CATEGORIES, 'saleId', Table::SALES, 'Sale', []],
        ];

        foreach ($promotionTables as [$joinTable, $idColumn, $table, $label, $extraColumns]) {
            $rows = (new Query())
                ->select(['p.id', 'p.name', ...$extraColumns])
                ->distinct()
                ->from(['j' => $joinTable])
                ->innerJoin(['e' => CraftTable::ELEMENTS], '[[e.id]] = [[j.categoryId]]')
                ->innerJoin(['p' => $table], "[[p.id]] = [[j.$idColumn]]")
                ->where(['e.type' => Category::class])
                ->all();

            foreach ($rows as $row) {
                $items[] = [
                    'label' => Craft::t('commerce', '{type} “{name}”', ['type' => Craft::t('commerce', $label), 'name' => $row['name']]),
                    'group' => Craft::t('commerce', 'Uses categories'),
                    'url' => $label === 'Discount'
                        ? Plugin::getInstance()->getDiscounts()->getDiscountById($row['id'], $row['storeId'])?->getCpEditUrl()
                        : Plugin::getInstance()->getSales()->getSaleById($row['id'])?->getCpEditUrl(),
                ];
            }
        }

        foreach (self::CONDITION_COLUMNS as $table => [$label, $columns, $nameColumn]) {
            $rows = (new Query())
                ->select(array_filter(['id', $nameColumn, in_array($table, [Table::CATALOG_PRICING_RULES, Table::DISCOUNTS, Table::SHIPPINGMETHODS], true) ? 'storeId' : null, ...$columns]))
                ->from($table)
                ->where(['or', ...array_map(fn(string $column) => ['like', $column, 'Category'], $columns)])
                ->all();

            foreach ($rows as $row) {
                $usesCategories = false;
                foreach ($columns as $column) {
                    if (self::conditionUsesCategories($row[$column] ?? null)) {
                        $usesCategories = true;
                        break;
                    }
                }

                if ($usesCategories) {
                    $items[] = [
                        'label' => Craft::t('commerce', '{type} “{name}” conditions', [
                            'type' => Craft::t('commerce', $label),
                            // Store settings share their store's ID
                            'name' => $nameColumn ? $row[$nameColumn] : Plugin::getInstance()->getStores()->getStoreById((int)$row['id'])?->getName(),
                        ]),
                        'group' => Craft::t('commerce', 'Uses categories'),
                        'url' => self::conditionOwnerUrl($table, (int)$row['id'], isset($row['storeId']) ? (int)$row['storeId'] : null),
                    ];
                }
            }
        }

        return [
            'id' => 'categories',
            'label' => Craft::t('commerce', 'Convert categories to entries'),
            'ready' => empty($items),
            'instructions' => Craft::t('commerce', 'Commerce 6 doesn’t support categories. Convert each category group to a section with the `entrify/categories` command. Discounts, sales, and catalog pricing rules keep their selections, because categories keep their IDs when they’re converted to entries. Conditions that relate to categories should be updated to relate to the converted entries.'),
            'items' => $items,
        ];
    }

    private static function salesCheck(): array
    {
        $items = [];
        foreach (Plugin::getInstance()->getSales()->getAllSales() as $sale) {
            $items[] = [
                'label' => Craft::t('commerce', 'Sale “{name}”', ['name' => $sale->name]),
                'url' => $sale->getCpEditUrl(),
            ];
        }

        return [
            'label' => Craft::t('commerce', 'Convert sales to catalog pricing rules'),
            'ready' => empty($items),
            'instructions' => Craft::t('commerce', 'Commerce 6 doesn’t support sales. Run `{dryRunCommand}` to see which prices would change, then `{command}` to replace the sales with catalog pricing rules. Prices change where more than one sale applies to a purchasable, because rules don’t combine or stop later rules.', [
                'dryRunCommand' => 'php craft commerce/sales/convert-to-catalog-pricing-rules --dry-run',
                'command' => 'php craft commerce/sales/convert-to-catalog-pricing-rules',
            ]),
            'items' => $items,
        ];
    }

    private static function subscriptionsCheck(): array
    {
        $planCount = (int)(new Query())->from(Table::PLANS)->count();
        $subscriptionCount = (int)(new Query())->from(Table::SUBSCRIPTIONS)->count();

        return [
            'id' => 'subscriptions',
            'label' => Craft::t('commerce', 'Stop using subscriptions'),
            'ready' => $planCount === 0 && $subscriptionCount === 0,
            'instructions' => Craft::t('commerce', 'Commerce 6 doesn’t support subscriptions. Existing plans and subscriptions stay in the database, but they can’t be used or managed after upgrading. This site has {plans, number} {plans, plural, =1{plan} other{plans}} and {subscriptions, number} {subscriptions, plural, =1{subscription} other{subscriptions}}.', [
                'plans' => $planCount,
                'subscriptions' => $subscriptionCount,
            ]),
            'items' => [],
        ];
    }

    private static function taxRatesCheck(): array
    {
        $groups = [
            TaxRateRecord::TAXABLE_ORDER_TOTAL_PRICE => Craft::t('commerce', 'Order total taxable price (Line item subtotal + Total discounts + Total shipping)'),
            TaxRateRecord::TAXABLE_ORDER_TOTAL_SHIPPING => Craft::t('commerce', 'Order total shipping cost'),
            TaxRateRecord::TAXABLE_SHIPPING => Craft::t('commerce', 'Line item shipping cost'),
            TaxRateRecord::TAXABLE_PRICE_SHIPPING => Craft::t('commerce', 'Both (Line item price + Line item shipping costs)'),
        ];
        $items = [];

        foreach (Plugin::getInstance()->getStores()->getAllStores() as $store) {
            foreach (Plugin::getInstance()->getTaxRates()->getAllTaxRates($store->id) as $taxRate) {
                if (isset($groups[$taxRate->taxable])) {
                    $items[] = [
                        'label' => Craft::t('commerce', 'Tax rate “{name}”', ['name' => $taxRate->name]),
                        'url' => $taxRate->getCpEditUrl(),
                        'group' => $groups[$taxRate->taxable],
                    ];
                }
            }
        }

        return [
            'id' => 'taxRates',
            'label' => Craft::t('commerce', 'Stop using order-level and shipping tax rates'),
            'ready' => empty($items),
            'instructions' => Craft::t('commerce', 'Commerce 6 doesn’t support tax rates that tax the order’s total price or any shipping cost. Update your tax setup before upgrading: change each of these rates to tax the unit price or line item price, and give it a tax category.'),
            'items' => $items,
        ];
    }

    private static function gatewaysCheck(): array
    {
        $items = [];

        /** @var Gateway $gateway */
        foreach (Plugin::getInstance()->getGateways()->getAllGateways() as $gateway) {
            if ($gateway instanceof Dummy || $gateway instanceof Manual) {
                continue;
            }

            $items[] = [
                'label' => $gateway instanceof MissingGateway
                    ? Craft::t('commerce', 'Gateway “{name}” (missing)', ['name' => $gateway->name])
                    : Craft::t('commerce', 'Gateway “{name}” ({type})', ['name' => $gateway->name, 'type' => $gateway::displayName()]),
                'url' => $gateway->getCpEditUrl(),
            ];
        }

        return [
            'id' => 'gateways',
            'label' => Craft::t('commerce', 'Update gateway plugins'),
            'ready' => empty($items),
            'instructions' => Craft::t('commerce', 'Gateway plugins built for Commerce 5 don’t work with Commerce 6. Before upgrading, make sure the plugin that provides each of these gateways has a version that supports Commerce 6.'),
            'items' => $items,
        ];
    }

    private static function conditionUsesCategories(?string $config): bool
    {
        if (!$config) {
            return false;
        }

        $config = Json::decodeIfJson($config);
        if (!is_array($config)) {
            return false;
        }

        foreach ($config['conditionRules'] ?? [] as $rule) {
            $class = $rule['class'] ?? null;

            if ($class === RelatedToConditionRule::class && ($rule['elementType'] ?? null) === Category::class) {
                return true;
            }

            if (
                $class === CatalogPricingRulePurchasableCategoryConditionRule::class &&
                !empty($rule['elementIds']) &&
                Category::find()->id($rule['elementIds'])->status(null)->site('*')->exists()
            ) {
                return true;
            }
        }

        return false;
    }

    private static function conditionOwnerUrl(string $table, int $id, ?int $storeId): ?string
    {
        return match ($table) {
            Table::CATALOG_PRICING_RULES => Plugin::getInstance()->getCatalogPricingRules()->getCatalogPricingRuleById($id, $storeId)?->getCpEditUrl(),
            Table::DISCOUNTS => Plugin::getInstance()->getDiscounts()->getDiscountById($id, $storeId)?->getCpEditUrl(),
            Table::GATEWAYS => Plugin::getInstance()->getGateways()->getGatewayById($id)?->getCpEditUrl(),
            Table::SHIPPINGMETHODS => Plugin::getInstance()->getShippingMethods()->getShippingMethodById($id, $storeId)?->getCpEditUrl(),
            Table::SHIPPINGRULES => self::shippingRuleUrl($id),
            Table::STORESETTINGS => Plugin::getInstance()->getStores()->getStoreById($id)?->getStoreSettingsUrl(),
            default => null,
        };
    }

    private static function shippingRuleUrl(int $id): ?string
    {
        $method = (new Query())
            ->select(['m.id', 'm.storeId'])
            ->from(['r' => Table::SHIPPINGRULES])
            ->innerJoin(['m' => Table::SHIPPINGMETHODS], '[[m.id]] = [[r.methodId]]')
            ->where(['r.id' => $id])
            ->one();

        if (!$method) {
            return null;
        }

        $methodUrl = Plugin::getInstance()->getShippingMethods()->getShippingMethodById((int)$method['id'], (int)$method['storeId'])?->getCpEditUrl();

        return $methodUrl ? "$methodUrl/shippingrules/$id" : null;
    }
}

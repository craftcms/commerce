# Release Notes for Craft Commerce 5.8 (WIP)

### Store Management

- Added the “Commerce 6 Ready” utility, which lists what needs to be fixed or updated before upgrading to Commerce 6. ([#4416](https://github.com/craftcms/commerce/pull/4416))
- Added the `commerce/upgrade-check` command, which lists what needs to be fixed or updated before upgrading to Commerce 6, and outputs the report as JSON with `--as-json`. ([#4416](https://github.com/craftcms/commerce/pull/4416))
- The “Purchasable Categories” catalog pricing rule condition now selects entries when none of its selections are categories, or when nothing is selected and no category groups are left. ([#4416](https://github.com/craftcms/commerce/pull/4416))
- Added the “Line Item SKU” order condition rule. ([#4486](https://github.com/craftcms/commerce/pull/4486))
- Fixed a bug where concurrent inventory updates could leave stock levels incorrect. ([#4500](https://github.com/craftcms/commerce/pull/4500))
- Fixed a bug where catalog pricing rules’ “Purchasable Categories” conditions lost entries and disabled categories when saved. ([#4510](https://github.com/craftcms/commerce/pull/4510))

### Administration

- Added the `commerce/sales/convert-to-catalog-pricing-rules` command, which replaces sales with catalog pricing rules before upgrading to Commerce 6. ([#4520](https://github.com/craftcms/commerce/pull/4520))
- Added the “View other users’ drafts”, “Save other users’ drafts”, and “Delete other users’ drafts” product type permissions. ([#4501](https://github.com/craftcms/commerce/pull/4501))

### Extensibility

- Added `craft\commerce\console\controllers\UpgradeCheckController`. ([#4416](https://github.com/craftcms/commerce/pull/4416))
- Added `craft\commerce\utilities\Commerce6Ready`. ([#4416](https://github.com/craftcms/commerce/pull/4416))
- Added `craft\commerce\models\SaleConversion`. ([#4520](https://github.com/craftcms/commerce/pull/4520))
- Added `craft\commerce\services\Sales::convertToCatalogPricingRules()`. ([#4520](https://github.com/craftcms/commerce/pull/4520))
- Added `craft\commerce\services\Sales::getCatalogPricingRuleConversions()`. ([#4520](https://github.com/craftcms/commerce/pull/4520))
- Added `craft\commerce\services\Sales::getConversionPriceDifferences()`. ([#4520](https://github.com/craftcms/commerce/pull/4520))
- `craft\commerce\services\CatalogPricingRules::saveCatalogPricingRule()` now has a `$generatePrices` argument. ([#4520](https://github.com/craftcms/commerce/pull/4520))
- Added `craft\commerce\elements\conditions\purchasables\CatalogPricingRulePurchasableCategoryConditionRule::getElementType()`. ([#4416](https://github.com/craftcms/commerce/pull/4416))
- Added `craft\commerce\elements\conditions\orders\LineItemSkuConditionRule`. ([#4486](https://github.com/craftcms/commerce/pull/4486))
- Added `craft\commerce\elements\db\OrderQuery::lineItemSku()`. ([#4486](https://github.com/craftcms/commerce/pull/4486))

### System

- Added Arabic, Croatian, Czech, Danish, Greek, Hebrew, Hungarian, Icelandic, Indonesian, Korean, Kyrgyz, Norwegian Nynorsk, Persian, Polish, Russian, Simplified Chinese, Spanish, Swedish, Swiss German, Thai, Turkish, Ukrainian, and Welsh translations.

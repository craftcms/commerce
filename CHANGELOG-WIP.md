# Release Notes for Craft Commerce 5.8 (WIP)

### Store Management

- Added the “Line Item SKU” order condition rule. ([#4486](https://github.com/craftcms/commerce/pull/4486))
- Fixed a bug where concurrent inventory updates could leave stock levels incorrect. ([#4500](https://github.com/craftcms/commerce/pull/4500))
- Fixed a bug where catalog pricing rules’ “Purchasable Categories” conditions lost entries and disabled categories when saved. ([#4510](https://github.com/craftcms/commerce/pull/4510))

### Administration

- Added the “View other users’ drafts”, “Save other users’ drafts”, and “Delete other users’ drafts” product type permissions. ([#4501](https://github.com/craftcms/commerce/pull/4501))

### Extensibility

- Added the `craft\commerce\services\Carts::EVENT_BEFORE_SAVE_SESSION_CART` event, which exposes the reasons for saving the session cart.
- Added `craft\commerce\elements\conditions\orders\LineItemSkuConditionRule`. ([#4486](https://github.com/craftcms/commerce/pull/4486))
- Added `craft\commerce\elements\db\OrderQuery::lineItemSku()`. ([#4486](https://github.com/craftcms/commerce/pull/4486))

### System

- Added Arabic, Croatian, Czech, Danish, Greek, Hebrew, Hungarian, Icelandic, Indonesian, Korean, Kyrgyz, Norwegian Nynorsk, Persian, Polish, Russian, Simplified Chinese, Spanish, Swedish, Swiss German, Thai, Turkish, Ukrainian, and Welsh translations.

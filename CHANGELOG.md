# Release Notes for Craft Commerce

## Unreleased

- Fixed a bug where refund amounts were rounded in the order’s currency rather than the payment currency.
- Fixed a bug where refunding an amount smaller than the payment currency’s smallest unit refunded the full remaining amount. (GHSA-rh22-67xh-j2qh)
- Fixed a bug where an order could be fulfilled beyond a line item’s committed quantity. (GHSA-4xpm-mwhj-hrj8)
- Fixed a bug where catalog pricing rules that require the customer to be logged in didn’t apply to prices fetched before the customer logged in during the same request. (GHSA-rfrf-g467-qm82)
- Fixed a bug where a cart restored at login could get its previous number back. (GHSA-573h-88w5-5pm4)

## 5.7.11 - 2026-12-16

- Commerce no longer requires `iio/libmergepdf`, and uses `setasign/fpdf` instead. ([#4519](https://github.com/craftcms/commerce/pull/4519))
- Improved the performance of migrations when upgrading to Commerce 5 with a large number of orders. ([#4523](https://github.com/craftcms/commerce/pull/4523))
- Improved the performance of discount category condition matching on sites with many entries. ([#4524](https://github.com/craftcms/commerce/issues/4524), [#4525](https://github.com/craftcms/commerce/pull/4525))
- Added `craft\commerce\queue\jobs\CatalogPricing::$priority`.
- Added `craft\commerce\services\CatalogPricing::flushBufferedCatalogPricingIds()`.
- Added `craft\commerce\services\CatalogPricing::hasUnreservedCatalogPricingQueueRows()`.
- Added `craft\commerce\services\CatalogPricingRules::clearCaches()`.
- Fixed a bug where concurrent product saves and catalog pricing jobs could be slow or fail due to locking. ([#4003](https://github.com/craftcms/commerce/issues/4003), [#4141](https://github.com/craftcms/commerce/issues/4141), [#4389](https://github.com/craftcms/commerce/issues/4389), [#4418](https://github.com/craftcms/commerce/pull/4418))
- Fixed a bug where saving a new product queued catalog pricing regeneration for its variants twice. ([#4389](https://github.com/craftcms/commerce/issues/4389), [#4418](https://github.com/craftcms/commerce/pull/4418))
- Fixed a bug where the payment modal used the wrong store’s payment currencies. ([#4516](https://github.com/craftcms/commerce/pull/4516))
- Fixed a PHP error that occurred when the “Complete payment” action was requested without a transaction hash. ([#4521](https://github.com/craftcms/commerce/pull/4521))
- Fixed a bug where eager-loaded variants weren’t linked to their product, causing extra queries. ([#4518](https://github.com/craftcms/commerce/pull/4518))

## 5.7.10 - 2026-12-10

- Added the “Require customer to be logged in” setting to catalog pricing rules.
- Added the “Must be signed in” setting to the “Customer” rule in gateway conditions.
- Shipping method and shipping rule customer conditions now offer the “Signed In” rule.
- Sales limited to user groups now only apply to logged-in customers.
- Catalog pricing rules with customer conditions no longer apply to everyone when they stop matching any customers.
- When a customer logs in and a previous cart is restored for them, the cart now gets a new cart number.
- Improved the performance of inventory level queries on MySQL. ([#4494](https://github.com/craftcms/commerce/issues/4494))
- Per-user discount limits now only apply to logged-in customers on control panel requests, unless the current user has the “Access the control panel” and “Manage orders” permissions.
- Updating an order’s fulfillment now requires permission to edit the order, and only accepts the order’s own line items, inventory items, and locations.
- The “Set default variant” element action is now only available to users who can view and save the variant’s product.
- Reordering sales and adding purchasables to a sale now require the “Edit sales” permission.
- Reordering discounts now requires the “Edit discounts” permission.
- Shipping rules can now only be saved, reordered, or deleted by users who can manage the store they belong to, and a shipping rule’s shipping method must belong to the submitted store.
- Store management save actions now return a 404 when an existing record’s ID doesn’t belong to the posted store, rather than moving it to that store.
- `commerce/orders/*` actions now require a control panel request. (GHSA-98x9-65ph-m8gq)
- `craft\commerce\services\Payments::refundTransaction()` now throws a `RefundException` if the amount is negative, exceeds the transaction’s remaining refundable amount, or if nothing is left to refund. (GHSA-rh22-67xh-j2qh)
- Fixed bugs where catalog pricing rules with customer conditions could apply to the wrong customers, and rules that hadn’t started yet could lose their prices. ([#4515](https://github.com/craftcms/commerce/pull/4515))
- Fixed a bug where line item prices, promotional amounts, and subtotals were rounded using the current store’s currency instead of the order’s currency. ([#4498](https://github.com/craftcms/commerce/pull/4498))
- Fixed a bug where per-item discounts were rounded using the current store’s currency instead of the order’s currency.
- Fixed a bug where shipping methods from an order’s store could be missing when working with the order from another store’s site, such as when editing a completed order in the control panel. ([#4512](https://github.com/craftcms/commerce/pull/4512))
- Fixed a bug where partial payment amounts on orders from other stores used the current store’s payment currencies. ([#4504](https://github.com/craftcms/commerce/pull/4504))
- Fixed a [critical-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) SQL injection vulnerability. ([GHSA-fq7x-r2p3-q6vp](https://github.com/craftcms/commerce/security/advisories/GHSA-fq7x-r2p3-q6vp))
- Fixed a [high-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) RCE vulnerability. (GHSA-8xqr-4pr2-cwwr)
- Fixed [moderate-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) authorization bypass vulnerabilities. (GHSA-q5wh-7mv6-mr39, GHSA-5rm2-3vrr-mqcp, GHSA-hhxx-m8gw-q8w4, GHSA-rfrf-g467-qm82, GHSA-j949-mc34-pp8h, GHSA-264r-5gjh-r683)
- Fixed a [moderate-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) CSRF vulnerability. (GHSA-j4cf-j9q4-q925)
- Fixed a [moderate-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) information disclosure vulnerability. (GHSA-98x9-65ph-m8gq)
- Fixed a [moderate-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) TOCTOU race condition vulnerability. (GHSA-rh22-67xh-j2qh)
- Fixed a [low-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) authorization bypass vulnerability. (GHSA-4xpm-mwhj-hrj8)
- Fixed a [low-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) session fixation vulnerability. (GHSA-573h-88w5-5pm4)

## 5.7.9 - 2026-11-18

- Fixed a bug where coupon uses weren’t counted on PostgreSQL if the coupon code’s casing didn’t match. ([#4464](https://github.com/craftcms/commerce/pull/4464))
- Fixed a bug where a stale copy of a cart could still revert a completed order as incomplete due to a race condition. ([#4450](https://github.com/craftcms/commerce/issues/4450))
- Fixed an error that could occur when two requests tried to save a new cart with the same cart number. ([#4457](https://github.com/craftcms/commerce/pull/4457))
- Added `craft\commerce\base\Widget`.
- Added `craft\commerce\errors\OrderCompletedException`.
- Added `craft\commerce\errors\OrderNumberConflictException`.
- Fixed a bug where shipping rule rates were rounded using the current store’s currency instead of the order’s store currency.
- Fixed a [moderate-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) authorization bypass vulnerability. (GHSA-98wq-3mvx-6jvv)
- Fixed a [moderate-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) authorization bypass vulnerability. (GHSA-grgh-r768-2cxf)
- Fixed a [moderate-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) authorization bypass vulnerability. (GHSA-ch56-6g32-55wc)
- Fixed a [moderate-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) authorization bypass vulnerability. (GHSA-f2w2-mq53-5v2w)

## 5.7.8 - 2026-11-04

- Fixed a PHP error that could occur when matching shipping methods with a “Discounted Item Subtotal” condition on a cart or order containing a deleted purchasable. ([#4432](https://github.com/craftcms/commerce/issues/4432))
- Fixed an error that could occur when updating a cart with an unsupported payment currency.
- Fixed a bug where the last variant of an enabled product could be deleted.
- Fixed a bug where users with the “Manage inventory transfers” permission couldn’t view, save, or delete inventory transfers unless they had been granted it before Commerce 5.1.
- Fixed a PHP error that could occur when processing gateway webhooks on a control panel-only domain. ([#4395](https://github.com/craftcms/commerce/issues/4395))
- Fixed a bug where a completed order could be un-completed, or lose its adjustments, when a stale copy of the order was saved by a concurrent request. ([#4398](https://github.com/craftcms/commerce/issues/4398))

## 5.7.7 - 2026-10-28

- The “See Orders” modal for committed stock on the Inventory screen now lists each order’s date, status, customer, and quantities, along with the location’s available stock. ([#4367](https://github.com/craftcms/commerce/pull/4367))
- Added `craft\commerce\base\Plan::getActiveSubscriptionCount()`.
- Added `craft\commerce\services\Subscriptions::getActiveSubscriptionCountByPlanId()`.
- Added `craft\commerce\models\InventoryFulfillmentLevel::$orderId`.
- Added `craft\commerce\models\InventoryFulfillmentLevel::getFulfillableQuantity()`.
- Added `craft\commerce\models\InventoryFulfillmentLevel::getIsShortOfStock()`.
- Added `craft\commerce\models\InventoryFulfillmentLevel::getMaxFulfillQuantity()`.
- Added `craft\commerce\models\InventoryFulfillmentLevel::setOrder()`.
- Added `craft\commerce\models\inventory\InventoryFulfillMovement::$otherPendingQuantity`.
- Added `craft\commerce\models\inventory\UpdateInventoryLevel::$lineItemId`.
- Added `craft\commerce\services\Inventory::getFulfillableQuantity()`.
- Added `craft\commerce\services\Inventory::getOutstandingInventoryFulfillmentLevels()`.
- Added `craft\commerce\services\Inventory::getReservedQuantitiesByLineItem()`.
- Fixed a bug where the Subscription Plans index page was counting expired and suspended subscriptions as active. ([#4382](https://github.com/craftcms/commerce/pull/4382))
- Fixed a bug where completed orders couldn’t be saved if their VAT ID was no longer valid. ([#4377](https://github.com/craftcms/commerce/pull/4377))
- Fixed a bug where saving an inventory location could overwrite an address that belonged to something else. ([#4392](https://github.com/craftcms/commerce/pull/4392))
- Fixed a performance issue when loading an order’s adjustments. ([#4391](https://github.com/craftcms/commerce/pull/4391))
- Fixed a bug where an order’s line items could be fulfilled beyond the committed and available stock at an inventory location. ([#4367](https://github.com/craftcms/commerce/pull/4367))
- Fixed a bug where stock reserved for an order’s shortfall wasn’t released when the stock was transferred to the order’s committed location. ([#4367](https://github.com/craftcms/commerce/pull/4367))
- Fixed a bug where the “See Orders” modal for committed stock didn’t list orders that had been partially fulfilled. ([#4367](https://github.com/craftcms/commerce/pull/4367))
- Fixed a [moderate-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) SQL injection vulnerability. ([GHSA-9j9f-hvqx-wp2r](https://github.com/craftcms/commerce/security/advisories/GHSA-9j9f-hvqx-wp2r))

## 5.7.6 - 2026-10-08

- Fixed a bug where all catalog pricing rules’ prices could be removed if a rule was deleted while its catalog pricing job was running. ([#4374](https://github.com/craftcms/commerce/issues/4374))
- Fixed a bug where non-admin users couldn’t create inventory locations. ([#4376](https://github.com/craftcms/commerce/issues/4376))
- Fixed a bug where changing a product’s default variant within a provisional draft wasn’t sticking when the draft was applied. ([#4361](https://github.com/craftcms/commerce/issues/4361))
- Fixed [high-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) RCE vulnerabilities. ([GHSA-2m9x-wwwf-f798](https://github.com/craftcms/commerce/security/advisories/GHSA-2m9x-wwwf-f798), [GHSA-4rf5-rp2q-cwvw](https://github.com/craftcms/commerce/security/advisories/GHSA-4rf5-rp2q-cwvw))
- Fixed a [low-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) authorization bypass vulnerability. ([GHSA-xh76-fg84-9j86](https://github.com/craftcms/commerce/security/advisories/GHSA-xh76-fg84-9j86))

## 5.7.5 - 2026-09-23

- Fixed a bug where the `dateAuthorized` order query param incorrectly filtered on the `datePaid`.
- Fixed a bug where currency-based order condition rules could show the incorrect currency. ([#4368](https://github.com/craftcms/commerce/issues/4368))
- Fixed an error that could occur on order edit pages, for orders belonging to a non-primary store. ([#4370](https://github.com/craftcms/commerce/issues/4370))
- Fixed an error that could occur when deleting a completed order that contained a custom line item. ([#4371](https://github.com/craftcms/commerce/issues/4371))
- Fixed a [moderate-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) authorization bypass vulnerability. ([GHSA-wwpp-9fw2-4cxh](https://github.com/craftcms/commerce/security/advisories/GHSA-wwpp-9fw2-4cxh))

## 5.7.4 - 2026-09-15

- Fixed a bug where custom order fields with a visibility condition based on order attributes couldn’t be saved. ([#4198](https://github.com/craftcms/commerce/issues/4198))
- Fixed a bug where the Payment Amount field on order edit pages could get reformatted incorrectly per the user’s formatting locale. ([#4109](https://github.com/craftcms/commerce/issues/4109))
- Fixed a PHP error that could occur when using a date/time attribute in an order-related object template. ([#4255](https://github.com/craftcms/commerce/issues/4255))
- Fixed a PHP error on the Dashboard that could occur for users without edit permissions for any site. ([#4347](https://github.com/craftcms/commerce/issues/4347))
- Fixed a [high-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) RCE vulnerability. ([GHSA-w9pv-3qgc-2pq2](https://github.com/craftcms/commerce/security/advisories/GHSA-w9pv-3qgc-2pq2))
- Fixed [moderate-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) authorization bypass vulnerabilities. ([GHSA-wr49-2q4p-354w](https://github.com/craftcms/commerce/security/advisories/GHSA-wr49-2q4p-354w), [GHSA-jx83-gwwg-84gf](https://github.com/craftcms/commerce/security/advisories/GHSA-jx83-gwwg-84gf), [GHSA-w2cw-phpj-gcgw](https://github.com/craftcms/commerce/security/advisories/GHSA-w2cw-phpj-gcgw), [GHSA-fw8v-h534-cqw2](https://github.com/craftcms/commerce/security/advisories/GHSA-fw8v-h534-cqw2), [GHSA-wfxq-r2hv-px5r](https://github.com/craftcms/commerce/security/advisories/GHSA-wfxq-r2hv-px5r))

## 5.7.3 - 2026-09-02

- Fixed a bug where `craft\commerce\elements\Order::setShippingAddress()` and `setBillingAddress()` weren’t setting custom field values. ([#4353](https://github.com/craftcms/commerce/issues/4353))
- Fixed a bug where variants’ auto-generated SKUs would be incorrect if the SKU Format contained `{id}`.
- Fixed a bug where adding a new site via project config apply could cause additional project config changes. ([#4348](https://github.com/craftcms/commerce/issues/4348))
- Fixed a deprecation warning that was getting logged when accessing `/admin/commerce`. ([#4349](https://github.com/craftcms/commerce/issues/4349))

## 5.7.2 - 2026-08-12

- Fixed a bug where inactive carts’ search index rows weren’t being purged. ([#4344](https://github.com/craftcms/commerce/issues/4344))
- Fixed a bug where saving the transfer field layout would override the order field layout. ([#4345](https://github.com/craftcms/commerce/issues/4345))
- Fixed a bug where generating a PDF or cart-load URL from a console request returned a blank URL. ([#4343](https://github.com/craftcms/commerce/pull/4343))
- Fixed a bug where completed orders could unintentionally have their recalculation mode set to “all”. ([#4342](https://github.com/craftcms/commerce/issues/4342))
- Fixed a [low-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) business logic vulnerability. ([GHSA-gcqr-xrx9-grcf](https://github.com/craftcms/commerce/security/advisories/GHSA-gcqr-xrx9-grcf))

## 5.7.1 - 2026-07-22

- Fixed a bug where guest customers couldn’t load credentialed carts with a valid token. ([#4225](https://github.com/craftcms/commerce/issues/4225))
- Fixed a bug where Quantity fields’ input values could become jumbled within inventory modals. ([#3920](https://github.com/craftcms/commerce/issues/3920))
- Fixed a bug where the “Variant Search” product condition rule wasn’t returning any results. ([#4339](https://github.com/craftcms/commerce/issues/4339))
- Fixed a bug where variant field layout tabs displayed incorrectly within slideouts. ([#4335](https://github.com/craftcms/commerce/issues/4335))
- Fixed a PHP error that could occur when serializing a line item object. ([#4337](https://github.com/craftcms/commerce/issues/4337))
- Fixed a performance issue that occurred when resaving products in multi-site installs. ([#4305](https://github.com/craftcms/commerce/issues/4305))

## 5.7.0 - 2026-07-16

### Store Management

- Order edit screens now show notices to store administrators if there was a fluke with the order, such as a coupon/discount’s total usage being exceeded or inventory dropping below zero.
- Added the “Contains Purchasables” order condition rule. ([#4242](https://github.com/craftcms/commerce/issues/4242))
- Added the “Has Admin Notices” order condition rule.
- Added deletion blockers for users with existing orders or subscriptions.
- The “Share cart…” order element action now generates a secure tokenized URL.
- The inventory screen now has a “View” menu for showing/hiding table columns. ([#4193](https://github.com/craftcms/commerce/pull/4193))

### Administration

- Craft Commerce user permissions are now organized into conceptual groups.
- Product permissions have been split into separate “View”, “Create”, “Save”, and “Delete” permissions.
- Added the `loadCartUrlExpiry` setting, for controlling how long cart load links remain valid (seven days by default).

### Development

- The `commerce/cart/get-cart` action now supports a `peek` param, which returns cart info without creating a new cart or setting cookies. ([#4263](https://github.com/craftcms/commerce/pull/4263))
- The `commerce/cart/load-cart` action now returns JSON responses for `application/json` requests.

### Extensibility

- Added `craft\commerce\base\ShippingMethod::clearMatchingShippingRuleCache()`.
- Added `craft\commerce\controllers\CartController::actionCartChallenge()`.
- Added `craft\commerce\controllers\CartController::actionCartSent()`.
- Added `craft\commerce\controllers\CartController::actionEmailChallenge()`.
- Added `craft\commerce\controllers\OrdersController::actionGetLoadCartUrl()`.
- Added `craft\commerce\controllers\OrdersController::actionGetShippingMethodOptions()`.
- Added `craft\commerce\controllers\OrdersController::actionReassign()`.
- Added `craft\commerce\controllers\OrdersController::actionReassignModal()`.
- Added `craft\commerce\controllers\OrdersController::actionRemoveCustomerData()`.
- Added `craft\commerce\controllers\OrdersController::actionRemoveCustomerDataModal()`.
- Added `craft\commerce\controllers\SubscriptionsController::actionDeleteSubscriptions()`.
- Added `craft\commerce\controllers\SubscriptionsController::actionDeleteSubscriptionsModal()`.
- Added `craft\commerce\db\Table::CATALOG_PRICING_QUEUE`.
- Added `craft\commerce\elements\Order::getAdminNotices()`.
- Added `craft\commerce\elements\Order::getCustomerDeleted()`.
- Added `craft\commerce\elements\Order::hasAdminNotices()`.
- Added `craft\commerce\elements\Order::hasPurchasables()`.
- Added `craft\commerce\elements\Order::hasPurchasables()`.
- Added `craft\commerce\elements\Order::setCustomerDeleted()`.
- Added `craft\commerce\elements\conditions\orders\ContainsPurchasablesConditionRule`.
- Added `craft\commerce\elements\conditions\orders\HasAdminNoticesConditionRule`.
- Added `craft\commerce\elements\db\OrderQuery::$containsPurchasables`.
- Added `craft\commerce\elements\db\OrderQuery::$containsPurchasables`.
- Added `craft\commerce\elements\db\OrderQuery::$hasAdminNotices`.
- Added `craft\commerce\elements\db\OrderQuery::containsPurchasables()`.
- Added `craft\commerce\elements\db\OrderQuery::containsPurchasables()`.
- Added `craft\commerce\elements\db\OrderQuery::hasAdminNotices()`.
- Added `craft\commerce\elements\deletionblockers\OrderCustomersDeletionBlocker`.
- Added `craft\commerce\elements\deletionblockers\SubscriptionCustomersDeletionBlocker`.
- Added `craft\commerce\enums\ContainsPurchasablesMatch`.
- Added `craft\commerce\enums\ContainsPurchasablesMatch`.
- Added `craft\commerce\enums\OrderNoticeType`.
- Added `craft\commerce\events\PaymentCurrencyRateEvent`.
- Added `craft\commerce\models\OrderNotice::$noticeType`.
- Added `craft\commerce\models\Settings::$loadCartUrlExpiry`.
- Added `craft\commerce\records\CatalogPricingQueue`.
- Added `craft\commerce\services\Carts::getLoadCartUrl()`.
- Added `craft\commerce\services\Carts::peekCart()`.
- Added `craft\commerce\services\CatalogPricing::deleteCatalogPricingQueueRowById()`.
- Added `craft\commerce\services\CatalogPricing::releaseCatalogPricingQueueRowById()`.
- Added `craft\commerce\services\CatalogPricing::reserveCatalogPricingQueueRow()`.
- Added `craft\commerce\services\Orders::reassignOrders()`.
- Added `craft\commerce\services\Orders::removeCustomerData()`.
- Added `craft\commerce\services\PaymentCurrencies::EVENT_DEFINE_PAYMENT_CURRENCY_RATE`.
- Added `craft\commerce\services\PaymentCurrencies::getRateFor()`.
- Added `craft\commerce\services\ProductTypes::getCreatableProductTypeIds()`.
- Added `craft\commerce\services\ProductTypes::getViewableProductTypeIds()`.
- Added `craft\commerce\services\ProductTypes::getViewableProductTypes()`.
- Added `craft\commerce\services\ShippingRuleCategories::getAllShippingRuleCategoriesData()`.
- `craft\commerce\elements\Order::clearNotices()` now has a `$noticeTypes` argument.
- `craft\commerce\elements\Order::getLoadCartUrl()` now returns a secure tokenized URL.
- `craft\commerce\elements\Order::getNotices()` no longer returns admin notices. Use `getAdminNotices()` instead.
- `craft\commerce\elements\Subscription::getSubscriber()` now returns `?User` instead of `User`.
- Deprecated `craft\commerce\services\ProductTypes::getEditableProductTypeIds()`. `getViewableProductTypeIds()` should be used instead.
- Deprecated `craft\commerce\services\ProductTypes::getEditableProductTypes()`. `getViewableProductTypes()` should be used instead.
- Deprecated `craft\commerce\services\ProductTypes::hasPermission()`. `$user->can()` should be used instead.

### System

- The `commerce/cart/cart-challenge` and `commerce/downloads/pdf-challenge` actions are now rate-limited based on IP.
- Improved the performance of shipping method and rule matching.
- Improved the performance of catalog pricing queue jobs.
- Cart load URLs are now generated with time-limited security tokens, which are now required when loading carts from non-authenticated requests.
- `craft\commerce\services\Carts::getCart()` now ensures the cart can always be recalculated. ([#4332](https://github.com/craftcms/commerce/issues/4332#issuecomment-4966010281))
- Craft Commerce now requires Craft CMS 5.10.0 or later.
- Craft Commerce now requires `ibericode/vat` 2.0 or later.
- Craft Commerce now supports `dompdf/dompdf` 3.x, in addition to 2.x.
- Fixed a bug where variants with `{id}` in their Variant Title Format weren’t always getting created with the correct generated title. ([#4308](https://github.com/craftcms/commerce/pull/4308))

## 5.6.7 - 2026-07-01

- Fixed [moderate-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) server-side template injection vulnerability.
- Fixed a bug where purchasables’ stock caches weren’t getting cleared after orders were completed.
- Fixed a bug where `InventoryRestockMovement` would incorrectly validate movements with only one invalid transaction type.
- Fixed a bug where inventory search was case-sensitive on PostgreSQL. ([#4326](https://github.com/craftcms/commerce/issues/4326))
- Fixed an error that could occur when creating or editing a shipping rule. ([#4321](https://github.com/craftcms/commerce/issues/4321))
- Fixed a bug where some settings weren’t being saved to the project config. ([#4324](https://github.com/craftcms/commerce/issues/4324))

## 5.6.6.1 - 2026-06-18

- Fixed a bug where Date Range widget settings could break when settings were reopened. ([#4306](https://github.com/craftcms/commerce/issues/4306))

## 5.6.6 - 2026-06-17

- PDF download URLs now use the `code` query param instead of `token` ([#4303](https://github.com/craftcms/commerce/issues/4303)).
- Fixed a bug where the debug toolbar could trigger cart recalculation in multi-site setups, potentially causing some line items to be removed from the cart. ([#4317](https://github.com/craftcms/commerce/issues/4317))
- Fixed a bug where Date Range widget settings could break when settings were reopened. ([#4306](https://github.com/craftcms/commerce/issues/4306))
- Fixed a bug where new orders created in the control panel could default to a non-primary site in multi-site/single-store installs. ([#4310](https://github.com/craftcms/commerce/issues/4310))
- Fixed a PHP error that could occur when opening a product with a provisional draft. ([#4314](https://github.com/craftcms/commerce/issues/4314))
- Fixed a bug where tax zones, shipping categories, and tax categories created via “Create” slideouts were saved to the primary store rather than the current store. ([#4313](https://github.com/craftcms/commerce/issues/4313))
- Fixed a SQL error that could occur when running `project-config/apply` if a PDF had an empty `templatePath`. ([#4316](https://github.com/craftcms/commerce/issues/4316))
- Fixed a bug where fulfilling an order with purchasables in different inventory locations would only fulfill items from one location. ([#4299](https://github.com/craftcms/commerce/issues/4299))
- Fixed a PHP error that could occur when applying project config changes after updating.
- Fixed a [moderate-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) TOCTOU race condition discount code vulnerability. ([GHSA-wjxr-5jcm-hjgj](https://github.com/craftcms/commerce/security/advisories/GHSA-wjxr-5jcm-hjgj))

## 5.6.5 - 2026-05-14

- Cart requests that include a `couponCode` param are now rate-limited.
- Fixed a bug where redundant database queries could be executed when no subscription plans existed. ([#4285](https://github.com/craftcms/commerce/issues/4285))
- Fixed an error that occurred when executing a GraphQL query with `relatedTo*` arguments within `hasProduct` or `hasVariant` fields. ([#4297](https://github.com/craftcms/commerce/issues/4297))
- Fixed [moderate-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) enumeration vulnerability. ([GHSA-h5gm-x9wr-vhcm](https://github.com/craftcms/commerce/security/advisories/GHSA-h5gm-x9wr-vhcm))
- Fixed [low-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) business logic vulnerability. ([GHSA-78vr-q6cf-c7p6](https://github.com/craftcms/cms/security/advisories/GHSA-78vr-q6cf-c7p6))

## 5.6.4 - 2026-05-06

- Fixed a SQL error that occurred when processing a fulfillment on PostgreSQL. ([#4291](https://github.com/craftcms/commerce/issues/4291))
- Fixed a bug where custom field layout tabs were duplicated in the tab overflow menu on order edit pages. ([#4293](https://github.com/craftcms/commerce/issues/4293))
- Fixed a bug where the “Set default variant” action wasn’t immediately reflected in the variant index. ([#4294](https://github.com/craftcms/commerce/issues/4294))
- Fixed a PHP error that occurred when variants were missing an inventory item. ([#3837](https://github.com/craftcms/commerce/issues/3837))

## 5.6.3 - 2026-04-29

- Improved product query performance. ([#4281](https://github.com/craftcms/commerce/issues/4281))
- PDF download tokens now use Craft’s native token expiry.
- Fixed a bug where the “Commerce” page within user account settings wasn’t retaining view options for orders, carts, and subscriptions.
- Fixed a PHP error that could occur when editing field layouts that contained Commerce Products fields. ([#4282](https://github.com/craftcms/commerce/issues/4282))
- Fixed a deadlock that could occur when saving products with many variants concurrently. ([#4287](https://github.com/craftcms/commerce/issues/4287))

## 5.6.2 - 2026-04-15

- Improved the performance of migrations when upgrading to Commerce 5. ([#4277](https://github.com/craftcms/commerce/issues/4277))
- Fixed a bug where variants weren’t getting saved if their auto-generated SKU wasn’t unique. ([#4249](https://github.com/craftcms/commerce/issues/4249))
- Fixed a PHP error that could occur when marking an inventory transfer as pending. ([#4267](https://github.com/craftcms/commerce/issues/4267))
- Fixed a bug where reordering disabled variants wasn’t working properly. ([#4270](https://github.com/craftcms/commerce/issues/4270))
- Fixed a bug where `craft\commerce\services\Carts::forgetCart()` wasn’t working if `getCart()` was subsequently called. ([#4279](https://github.com/craftcms/commerce/issues/4279))

## 5.6.1.1 - 2026-03-27

- Fixed a bug where PDF Link Duration didn’t save. ([#4265](https://github.com/craftcms/commerce/issues/4265))

## 5.6.1 - 2026-03-25

- Gateway edit screens now include billing and shipping address conditions. ([#4259](https://github.com/craftcms/commerce/pull/4259))
- Variant cards can now have “Default”, “Promotable”, and “Available for purchase” attributes.
- Fixed a bug where PDF URLs could have an incorrect domain. ([#4248](https://github.com/craftcms/commerce/issues/4248))
- Fixed a bug where user profile screens weren’t showing suspended and failed-to-start subscriptions. ([#4219](https://github.com/craftcms/commerce/issues/4219))
- Fixed a bug where carts weren’t respecting the `COMMERCE_PAYMENT_CURRENCY` PHP constant.
- Fixed a bug where variants’ tax and shipping category dropdowns weren’t respecting product type restrictions. ([#4258](https://github.com/craftcms/commerce/issues/4258))

## 5.6.0 - 2026-03-11

### Administration
- Added the “UI Label Format” and “Variant UI Label Format” settings to product types. ([#4178](https://github.com/craftcms/commerce/pull/4178))

### Extensibility
- Added `relatedToProducts` and `relatedToVariants` GraphQL query arguments, enabling queries for elements related to specific products or variants. ([#4202](https://github.com/craftcms/commerce/discussions/4202))
- Added `craft\commerce\elements\db\ProductQuery::$savable`.
- Added `craft\commerce\elements\db\ProductQuery::savable()`.
- Added `craft\commerce\elements\db\VariantQuery::$savable`.
- Added `craft\commerce\elements\db\VariantQuery::editable()`.
- Added `craft\commerce\elements\db\VariantQuery::savable()`.
- Added `craft\commerce\helpers\ProductQuery::cleanseQueryCriteria()`.
- Added `craft\commerce\services\ShippingRuleCategories::getShippingRuleCategoriesByRuleIds()`.
- Added `craft\commerce\services\ShippingRuleCategories::getShippingRuleCategoriesByRuleIds()`.
- `craft\commerce\elements\db\ProductQuery::$editable` is now nullable.
- `craft\commerce\elements\db\VariantQuery::$editable` is now nullable.

### System
- Craft Commerce now requires Craft CMS 5.9.15 or later.
- Cart numbers are now generated using a cryptographically secure random number generator.
- Cart controller actions that accept an explicit cart number are now rate limited to mitigate enumeration attacks.
- Fixed a PHP error that could occur when using the manual gateway. ([#4245](https://github.com/craftcms/commerce/pull/4245))
- Fixed [high-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) SQL injection vulnerabilities. ([GHSA-875v-7m49-8x88](https://github.com/craftcms/commerce/security/advisories/GHSA-875v-7m49-8x88))
- Fixed a [low-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) information disclosure vulnerability. ([GHSA-3vxg-x5f8-f5qf](https://github.com/craftcms/commerce/security/advisories/GHSA-3vxg-x5f8-f5qf))

## 5.5.4 - 2026-02-18

- Fixed a bug where subscription plan edit screens weren’t showing their linked description entries, if the entries were disabled. ([#4229](https://github.com/craftcms/commerce/issues/4229))
- Fixed an error that could occur when editing inventory locations. ([#4233](https://github.com/craftcms/commerce/issues/4233))
- Fixed a SQL error that could occur when querying for unfulfilled orders on PostgreSQL. ([#4228](https://github.com/craftcms/commerce/issues/4228))
- Fixed an error that could occur when resaving variants. ([#4226](https://github.com/craftcms/commerce/issues/4226))
- Fixed [high-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) SQL injection vulnerabilities in the control panel. ([GHSA-r54v-qq87-px5r](https://github.com/craftcms/commerce/security/advisories/GHSA-r54v-qq87-px5r))
- Added `craft\commerce\helpers\ProductQuery::cleanseQueryCriteria()`.

## 5.5.3 - 2026-02-09

- Added `craft\commerce\models\LineItemStatus::getDisplayName()`.
- Fixed a bug where Orders tables on user edit pages were showing an incorrect column heading.
- Fixed a bug where product selector modals didn’t have “Add a product” buttons. ([#4205](https://github.com/craftcms/commerce/issues/4205))
- Fixed a bug where order status and line item status names weren’t translatable. ([#4213](https://github.com/craftcms/commerce/issues/4213))
- Fixed a bug where it wasn’t possible to change a variant’s shipping category.
- Fixed an error that occurred when adjusting inventory levels with an adjustment of zero. ([#4212](https://github.com/craftcms/commerce/issues/4212))
- Fixed a SQL error that could occur when querying variants on PostgreSQL. ([#4210](https://github.com/craftcms/commerce/issues/4210))
- Fixed an error that could occur when merging canonical product changes into a draft. ([#4199](https://github.com/craftcms/commerce/issues/4199))
- Fixed a bug where variants weren’t being marked as modified when variants were added, deleted, or reordered. ([#4222](https://github.com/craftcms/commerce/pull/4222))
- Fixed [high-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) SQL injection vulnerabilities in the control panel. ([GHSA-j3x5-mghf-xvfw](https://github.com/craftcms/commerce/security/advisories/GHSA-j3x5-mghf-xvfw), [GHSA-pmgj-gmm4-jh6j](https://github.com/craftcms/commerce/security/advisories/GHSA-pmgj-gmm4-jh6j))
- Fixed a [high-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) XSS vulnerability in the control panel. ([GHSA-cfpv-rmpf-f624](https://github.com/craftcms/commerce/security/advisories/GHSA-cfpv-rmpf-f624))
- Fixed [low-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) XSS vulnerabilities in the control panel. ([GHSA-mqxf-2998-c6cp](https://github.com/craftcms/commerce/security/advisories/GHSA-mqxf-2998-c6cp), [GHSA-wj89-2385-gpx3](https://github.com/craftcms/commerce/security/advisories/GHSA-wj89-2385-gpx3), [GHSA-mj32-r678-7mvp](https://github.com/craftcms/commerce/security/advisories/GHSA-mj32-r678-7mvp))

## 5.5.2 - 2025-12-31

- Improved transaction refund amount validation.
- Fixed a bug where settings were being saved to the project config incorrectly. ([#4006](https://github.com/craftcms/commerce/issues/4006))
- Fixed a PHP error that could occur when saving a shipping rule. ([#4134](https://github.com/craftcms/commerce/issues/4134))
- Fixed a bug where the “New Customers” widget was counting all customers with orders in the date range, rather than only customers whose first order was in the date range.
- Fixed [low, moderate, and high-severity](https://github.com/craftcms/cms/security/policy#severity--remediation) XSS vulnerabilities. ([GHSA-w8gw-qm8p-j9j3](https://github.com/craftcms/commerce/security/advisories/GHSA-w8gw-qm8p-j9j3), [GHSA-h9r9-2pxg-cx9m](https://github.com/craftcms/commerce/security/advisories/GHSA-h9r9-2pxg-cx9m), [GHSA-g92v-wpv7-6w22](https://github.com/craftcms/commerce/security/advisories/GHSA-g92v-wpv7-6w22), [GHSA-p6w8-q63m-72c8](https://github.com/craftcms/commerce/security/advisories/GHSA-p6w8-q63m-72c8), [GHSA-wqc5-485v-3hqh](https://github.com/craftcms/commerce/security/advisories/GHSA-wqc5-485v-3hqh), [GHSA-v585-mf6r-rqrc](https://github.com/craftcms/commerce/security/advisories/GHSA-v585-mf6r-rqrc), [GHSA-frj9-9rwc-pw9j](https://github.com/craftcms/commerce/security/advisories/GHSA-frj9-9rwc-pw9j), [GHSA-8478-rmjg-mjj5](https://github.com/craftcms/commerce/security/advisories/GHSA-frj9-9rwc-pw9j), [GHSA-2h2m-v2mg-656c](https://github.com/craftcms/commerce/security/advisories/GHSA-2h2m-v2mg-656c), [GHSA-wq2m-r96q-crrf](https://github.com/craftcms/commerce/security/advisories/GHSA-wq2m-r96q-crrf))

## 5.5.1 - 2025-12-04

- Added `craft\commerce\models\CatalogPricingRule::afterPreparePurchasableQuery()`.
- Fixed a bug where tax and shipping categories weren’t getting saved from the Edit variant screen. ([#4180](https://github.com/craftcms/commerce/issues/4180))
- Fixed a bug where newly-created variants weren’t visible on product edit screens. 
- Fixed a SQL error that could occur when viewing product indexes.
- Fixed a PHP error that could occur when applying project config changes after updating. ([#4185](https://github.com/craftcms/commerce/issues/4185))
- Fixed a bug where an order’s origin could be set incorrectly if it was created in the control panel.
- Fixed a bug where order edit screens weren’t formatting prices using the user’s preferred formatting locale.
- Fixed a SQL error that could occur when generating the pricing catalog. ([#4175](https://github.com/craftcms/commerce/issues/4175))

## 5.5.0.1 - 2025-11-24

- Fixed an error that could occur when querying for products via GraphQL. ([#4122](https://github.com/craftcms/commerce/issues/4122)) 

## 5.5.0 - 2025-11-18

### Store Management
- Added the ability to suppress order emails when marking an order as complete in the control panel. ([#4144](https://github.com/craftcms/commerce/issues/4144))
- PDF download URLs are now generated with time-limited security tokens.
- Anonymous users attempting to download a PDF with an expired or missing token are now shown an email verification form.
- Added a new system message for customizing PDF download emails.
- Added the ability to select multiple products in variant conditions. ([#4166](https://github.com/craftcms/commerce/pull/4166))
- Added the ability to select multiple variants in pricing rules’ “Match Variant” conditions. ([#4167](https://github.com/craftcms/commerce/issues/4167))
- Added the ability to select multiple users in pricing rules’ “Match Customer” conditions. ([#4167](https://github.com/craftcms/commerce/issues/4167))

### Administration
- Added billing and shipping address conditions to payment gateways. ([#4100](https://github.com/craftcms/commerce/pull/4100))
- Added preview targets for products. ([#4128](https://github.com/craftcms/commerce/pull/4128))
- Added slug translation options to product types. ([#4088](https://github.com/craftcms/commerce/pull/4088))
- Gateway condition rules now allow multiple gateways to be selected. ([#4112](https://github.com/craftcms/commerce/issues/4112))
- Product action menus now have a “Product type settings” action, for admin users on environments that allow admin changes. ([#4157](https://github.com/craftcms/commerce/issues/4157))
- Added the “Link Duration” setting to PDF settings.

### Development
- Orders now have a `dateFirstPaid` property that records the date and time when the order was first paid in full.
- Improved product and variant query performance.
- Improved the performance of retrieving a line item’s catalog pricing rule ID.
- Added the `children`, `parent`, `ancestors` and `descendants` fields to products’ GraphQL data. ([#4122](https://github.com/craftcms/commerce/issues/4122))
- Added the `productStatus` variant query param. ([#4158](https://github.com/craftcms/commerce/issues/4158))
- Added the `productStatus` GraphQL variant query argument. ([#4158](https://github.com/craftcms/commerce/issues/4158))
- Added the `--force` option to the `commerce/reset-data` command. ([#4115](https://github.com/craftcms/commerce/discussions/4115))

### Extensibility
- Added `craft\commerce\controllers\BaseStoreManagementController::asStoreManagementCpScreen()`.
- Added `craft\commerce\controllers\DownloadsController::actionEmailChallenge()`.
- Added `craft\commerce\controllers\DownloadsController::actionPdfChallenge()`.
- Added `craft\commerce\controllers\DownloadsController::actionPdfSent()`.
- Added `craft\commerce\elements\Order::$dateFirstPaid`.
- Added `craft\commerce\elements\Order::getMaskedEmail()`.
- Added `craft\commerce\elements\conditions\customers\CatalogPricingRuleCustomerConditionRule`.
- Added `craft\commerce\elements\conditions\variants\CatalogPricingRuleVariantConditionRule`.
- Added `craft\commerce\elements\conditions\variants\VariantConditionRule`.
- Added `craft\commerce\elements\db\OrderQuery::$dateFirstPaid`.
- Added `craft\commerce\elements\db\OrderQuery::dateFirstPaid()`.
- Added `craft\commerce\events\InventoryMovementEvent`. ([#4063](https://github.com/craftcms/commerce/pull/4063))
- Added `craft\commerce\events\UpdateInventoryLevelEvent`. ([#4063](https://github.com/craftcms/commerce/pull/4063))
- Added `craft\commerce\helpers\Cp::shippingCategoryFieldHtml()`.
- Added `craft\commerce\helpers\Cp::shippingMethodFieldHtml()`.
- Added `craft\commerce\helpers\Cp::shippingZoneFieldHtml()`.
- Added `craft\commerce\helpers\Cp::taxCategoryFieldHtml()`.
- Added `craft\commerce\helpers\Cp::taxZoneFieldHtml()`.
- Added `craft\commerce\helpers\Gql::getSchemaContainedProductTypes()`.
- Added `craft\commerce\helpers\ProductQuery`.
- Added `craft\commerce\models\Email::$renderSiteId`.
- Added `craft\commerce\models\Email::getRenderSite()`.
- Added `craft\commerce\models\Pdf::$linkExpiry`.
- Added `craft\commerce\queue\jobs\ResaveProductVariants`.
- Added `craft\commerce\records\Email::$renderSiteId`.
- Added `craft\commerce\records\Order::$dateFirstPaid`.
- Added `craft\commerce\services\CatalogPricingRules::hasCatalogPricingRules()`.
- Added `craft\commerce\services\Discounts::appendCouponCode()`. ([#4084](https://github.com/craftcms/commerce/pull/4084))
- Added `craft\commerce\services\Inventory::EVENT_AFTER_EXECUTE_INVENTORY_MOVEMENT`. ([#3835](https://github.com/craftcms/commerce/discussions/3835))
- Added `craft\commerce\services\Inventory::EVENT_AFTER_EXECUTE_UPDATE_INVENTORY_LEVEL`. ([#3835](https://github.com/craftcms/commerce/discussions/3835))
- Added `craft\commerce\services\Pdfs::getPdfUrl()` now generates secure tokenized URLs with expiry timestamps.

### System
- Fixed a bug where purchasables could have a shipping category that was no longer available to their product type. ([#4018](https://github.com/craftcms/commerce/issues/4018))
- Fixed a bug where order emails weren’t always getting rendered for the correct site.
- Fixed a bug where variant titles were being incorrectly generated for draft products. ([#4173](https://github.com/craftcms/commerce/pull/4173), [#4126](https://github.com/craftcms/commerce/issues/4126))
- Fixed a PHP error that occurred when retrieving an order that referenced an archived payment gateway. ([#4172](https://github.com/craftcms/commerce/issues/4172))
- Fixed a bug where variants with inactive products were being returned in GraphQL variant queries. ([#4158](https://github.com/craftcms/commerce/issues/4158))

## 5.4.10 - 2025-11-12

- Fixed a bug where variants were not getting the default shipping category set when the currently set category was no longer available. ([#4018](https://github.com/craftcms/commerce/issues/4018))
- Fixed a SQL error that could occur when viewing unfulfilled orders on PostgreSQL. ([#4171](https://github.com/craftcms/commerce/issues/4171))
- Fixed a bug where duplicate pricing catalog jobs could be queued. ([#4136](https://github.com/craftcms/commerce/issues/4136))
- Fixed a bug where the `commerce_catalogpricing` table could be missing indexes. ([#4160](https://github.com/craftcms/commerce/issues/4160))
- Deprecated `craft\commerce\services\CatalogPricing::afterSavePurchasableHandler()`.

## 5.4.9 - 2025-10-29

- Fixed a bug where line items could display values in the wrong currency on Edit Order pages. ([#4147](https://github.com/craftcms/commerce/issues/4147))
- Fixed a PHP error that could occur when saving a discount. ([#4146](https://github.com/craftcms/commerce/issues/4146), [#4059](https://github.com/craftcms/commerce/issues/4059))
- Fixed a PHP error that occurred when applying project config changes after adding a new site. 

## 5.4.8 - 2025-10-15

- Fixed a PHP error that could occur when saving a discount. ([#4134](https://github.com/craftcms/commerce/issues/4134))
- Fixed a PHP error that could occur when editing an order. ([#4139](https://github.com/craftcms/commerce/issues/4139))

## 5.4.7.1 - 2025-10-09

- Fixed a PHP error that could occur when querying variants. ([#4129](https://github.com/craftcms/commerce/pull/4129))

## 5.4.7 - 2025-10-08

- Fixed a bug where catalog pricing rules could generate promotional prices for non-promotable purchasables. ([#4118](https://github.com/craftcms/commerce/issues/4118))
- Fixed a bug where variants weren’t getting duplicated correctly. ([#4125](https://github.com/craftcms/commerce/issues/4125))
- Fixed a SQL error that could occur when deleting a shipping method.


## 5.4.6 - 2025-09-04

- Fixed a bug where the `commerce/cart/update-cart` action could return unnecessary validation errors. ([3873](https://github.com/craftcms/commerce/issues/3873))
- Added `craft\commerce\helpers\Order::normalizeLineItemPurchasableAvailability()`.

## 5.4.5.1 - 2025-08-20

- Fixed a PHP type error.

## 5.4.5 - 2025-08-20

- Fixed a bug where order indexes didn’t have customizable table columns when an order status’ source was selected.
- Fixed a bug where the current cart could be lost when registering a new user during checkout. ([#4089](https://github.com/craftcms/commerce/issues/4089))
- Fixed a bug where variant titles weren’t being generated for product types with a Variant Title Format that referenced the product when a product was saved. ([#4090](https://github.com/craftcms/commerce/issues/4090))
- Fixed a bug where empty variant collections could be incorrectly memoized when duplicating products. ([#4075](https://github.com/craftcms/commerce/issues/4075))
- Fixed a PHP error that could occur when saving an order from an `EVENT_ORDER_STATUS_CHANGE` event handler. ([#4101](https://github.com/craftcms/commerce/issues/4101))

## 5.4.4 - 2025-07-31

- Improved the performance of loading Edit Order pages. ([#4056](https://github.com/craftcms/commerce/issues/4056))
- Fixed a bug where cart errors weren’t being returned in `commerce/payments/pay` action requests. ([#4026](https://github.com/craftcms/commerce/issues/4026))
- Fixed a bug where the `EVENT_BEFORE_DEFINE_URL` and `EVENT_DEFINE_URL` events weren’t getting triggered for variants.
- Fixed a PHP error that could occur when submitting a partial payment using the example templates. ([#3989](https://github.com/craftcms/commerce/issues/3989))
- Fixed a bug where shipping adjustments weren’t getting applied to carts that used a custom shipping method.

## 5.4.3 - 2025-07-23

- Fixed a PHP error that could occur when upgrading to Commerce 5. ([#4077](https://github.com/craftcms/commerce/issues/4077))
- Fixed a bug where shipping rules weren’t saving their customer conditions correctly. ([#4079](https://github.com/craftcms/commerce/issues/4079))
- Fixed a bug where outdated transaction data could be used when completing a payment. ([craftcms/commerce-stripe#353](https://github.com/craftcms/commerce-stripe/issues/353))

## 5.4.2 - 2025-07-16

- Fixed a bug where the control panel trigger was exposed when copying a load-cart URL. ([#4073](https://github.com/craftcms/commerce/issues/4073))
- Fixed a SQL error that could occur when updating to Craft Commerce 5.4.1. ([#4074](https://github.com/craftcms/commerce/issues/4074))
- Fixed a bug where purchasable selector modals for discounts didn’t have site menus. ([#4059](https://github.com/craftcms/commerce/issues/4059))

## 5.4.1.1 - 2025-07-10

- Fixed a bug where the pricing catalog wasn’t getting updated when saving a product. ([#4054](https://github.com/craftcms/commerce/issues/4054))
- Fixed a bug where unavailable gateways were being automatically set on orders.
- Fixed a bug where product type configs were missing their structure properties after rebuilding the project config.

## 5.4.1 - 2025-07-09

- Improved the performance of loading carts via Ajax. ([#4056](https://github.com/craftcms/commerce/issues/4056))
- Improved the performance of saving variants. ([#4064](https://github.com/craftcms/commerce/issues/4064))
- Fixed a PHP error that could occur when viewing variant indexes on Craft CMS 5.6.17 or earlier. ([#4060](https://github.com/craftcms/commerce/issues/4060))
- Fixed a bug where currency-based order condition rules were incorrectly listed under “Fields” in the selection menu.
- Fixed a SQL error that could occur when restoring soft-deleted variants. ([#4065](https://github.com/craftcms/commerce/issues/4065))
- Fixed a bug where subscription and inventory transfer elements’ field layouts weren’t getting deleted on uninstall.
- Fixed a PHP error that could occur when editing discounts. ([#4069](https://github.com/craftcms/commerce/issues/4069))

## 5.4.0 - 2025-06-23

### Store Management
- It’s now possible to set variants’ statuses from Edit Product screens. ([#3953](https://github.com/craftcms/commerce/discussions/3953))
- Coupon validation errors now provide an explanation when invalid due to order, customer, or address conditions. ([#3935](https://github.com/craftcms/commerce/issues/3935))
- Catalog Pricing Rule screens now display custom metadata. ([#3975](https://github.com/craftcms/commerce/pull/3975))
- Product indexes now have a “Promotional Price” column.

### Administration
- It’s now possible to set a variants’ default “Promotable”, “Track Inventory”, “Allow out of stock purchases”, and “Available for purchase” values when configuring variant field layouts. ([#3571](https://github.com/craftcms/commerce/issues/3571))
- Shipping methods and shipping rules now support flexible customer matching, based on a customer condition. ([#3925](https://github.com/craftcms/commerce/issues/3925))
- Gateways now have a “Match Order” condition that determines which orders the gateway should be available for. ([#3913](https://github.com/craftcms/commerce/discussions/3913))
- All native order attributes are now available as card attributes. ([#4019](https://github.com/craftcms/commerce/issues/4019))
- Added the `resave/variants` command.

### Development
- Line item snapshots now contain a `catalogPricingRuleId` field. ([#3910](https://github.com/craftcms/commerce/issues/3910))
- Added the `localized` field to products’ GraphQL data. ([#3783](https://github.com/craftcms/commerce/discussions/3783))

### Extensibility
- Added `craft\commerce\base\Gateway::getConfig()`.
- Added `craft\commerce\base\Gateway::getOrderCondition()`.
- Added `craft\commerce\base\Gateway::hasOrderCondition()`.
- Added `craft\commerce\base\Gateway::setOrderCondition()`.
- Added `craft\commerce\base\Purchasable::$catalogPricingRuleId`.
- Added `craft\commerce\base\Purchasable::getCatalogPricingRule()`.
- Added `craft\commerce\controllers\OrdersController::actionCopyAddressToUser()`.
- Added `craft\commerce\elements\Product::$defaultBasePromotionalPrice`
- Added `craft\commerce\elements\conditions\customers\ShippingMethodCustomerCondition`.
- Added `craft\commerce\elements\conditions\customers\ShippingRuleCustomerCondition`.
- Added `craft\commerce\models\ShippingMethod::getCustomerCondition()`.
- Added `craft\commerce\models\ShippingMethod::setCustomerCondition()`.
- Added `craft\commerce\models\ShippingRule::getCustomerCondition()`.
- Added `craft\commerce\models\ShippingRule::setCustomerCondition()`.
- Added `craft\commerce\taxidvalidators\EuVatIdValidator::API_URL`.

### System
- Improved store query performance. ([#4029](https://github.com/craftcms/commerce/issues/4029))
- Fixed a bug where the purchasable cache was not cleared when stock was updated.
- Fixed a PHP error that could occur when sending emails. ([#4017](https://github.com/craftcms/commerce/issues/4017))
- Fixed a bug where order emails weren’t always getting rendered for the correct site.
- Fixed a SQL error that could occur when upgrading to Commerce 5. ([#4044](https://github.com/craftcms/commerce/issues/4044))
- Fixed a bug where duplicate order references could be generated. ([#4050](https://github.com/craftcms/commerce/issues/4050))
- Fixed a bug where purchasables’ `shippingCategoryId` and `taxCategoryId` properties couldn’t be set via `setAttributes()`. ([#4046](https://github.com/craftcms/commerce/issues/4046))
- Fixed a bug where gateway settings weren’t storing project config values consistently. ([#3941](https://github.com/craftcms/commerce/issues/3941))
- Fixed a bug where new line items did not expose their submitted quantity to the `craft\commerce\services\LineItems::EVENT_POPULATE_LINE_ITEM` event. ([#3883](https://github.com/craftcms/commerce/issues/3883))
- Fixed a PHP error that could occur when saving an order. ([#3283](https://github.com/craftcms/commerce/issues/3283))

## 5.3.13 - 2025-05-21

- Fixed a bug where the “Recipient”, “BCC’d Recipient”, and “CC’d Recipient” email settings weren’t working properly if set to environment variables. ([#4004](https://github.com/craftcms/commerce/issues/4004), [#4002](https://github.com/craftcms/commerce/issues/4002))
- Fixed a bug where discounts’ related entries weren’t being returned for non-primary sites. ([#4010](https://github.com/craftcms/commerce/issues/4010))
- Fixed a bug where Edit Order pages weren’t displaying the “Send Email” button.

## 5.3.12 - 2025-05-07

- Fixed a PHP error that could occur when calculating discount adjustments. ([#3997](https://github.com/craftcms/commerce/issues/3997))
- Fixed a PHP error that could occur on Edit Plan pages. ([#3998](https://github.com/craftcms/commerce/issues/3998))
- Fixed a PHP error that could occur when upgrading to Commerce 5. ([#3933](https://github.com/craftcms/commerce/pull/3933))
- Fixed a bug where some purchasables weren’t selectable when adding new line items on Edit Order pages. ([#3986](https://github.com/craftcms/commerce/issues/3986))

## 5.3.11 - 2025-05-01

- Fixed a bug where line item quantity validation wasn’t accounting for the whole cart. ([#3990](https://github.com/craftcms/commerce/issues/3990))
- Fixed a bug where it wasn’t possible to create a guest cart with a credentialed user’s email address. ([#3960](https://github.com/craftcms/commerce/issues/3960))

## 5.3.10 - 2025-04-24

- Fixed a PHP error that occurred when applying project config changes after deleting a store. ([#3969](https://github.com/craftcms/commerce/issues/3969))
- Fixed a SQL error that could occur when upgrading to Commerce 5. ([#3741](https://github.com/craftcms/commerce/issues/3741))
- Fixed a bug where it was possible to retrieve a credentialed user’s cart based on the cart cookie, even if the user was no longer signed in. ([#3960](https://github.com/craftcms/commerce/issues/3960))
- Fixed a bug where the Address field action’s UI displayed incorrectly on Edit Order pages.

## 5.3.9 - 2025-04-15

- Fixed a bug where the customer selection menu on Edit Order pages could be hidden behind an address card. ([#3968](https://github.com/craftcms/commerce/issues/3968))
- Fixed a PHP error that could occur when rendering a PDF. ([#3967](https://github.com/craftcms/commerce/issues/3967))
- Fixed a bug where account activation emails weren’t always getting rendered for the correct site.

## 5.3.8 - 2025-04-02

- Fixed a bug where it wasn’t possible to override the PDF paper size via `craft\commerce\services\Pdf::EVENT_MODIFY_RENDER_OPTIONS`.
- Fixed a bug where SKUs with auto formats weren’t getting generated. ([#3958](https://github.com/craftcms/commerce/issues/3958))

## 5.3.7 - 2025-03-26

- Fixed a PHP error that could occur when editing a variant. ([#3951](https://github.com/craftcms/commerce/issues/3951))
- Fixed a bug where catalog pricing rules’ purchasables could be returned incorrectly. ([#3954](https://github.com/craftcms/commerce/issues/3954))

## 5.3.6 - 2025-03-19

- Fixed a bug where SKUs were being generated for provisional drafts. ([#3932](https://github.com/craftcms/commerce/issues/3932))
- Fixed a PHP error that occurred if a Postal Code Formula condition rule had invalid Twig code. ([#3943](https://github.com/craftcms/commerce/issues/3943))
- Fixed a SQL error that could occur when there were structured product types. ([#3944](https://github.com/craftcms/commerce/issues/3944))
- Fixed a bug where catalog pricing rules’ purchasables could be returned incorrectly. ([#3917](https://github.com/craftcms/commerce/issues/3917))
- Fixed a PHP error that could occur when making payments on Edit Order pages. ([#3919](https://github.com/craftcms/commerce/issues/3919))
- Fixed a bug where custom field data could go missing when creating `VariantCollection` instances. ([#3931](https://github.com/craftcms/commerce/issues/3931))
- Fixed a PHP error that could occur when registering a custom shipping method.

## 5.3.5 - 2025-03-12

- Fixed a bug where line items’ sale prices could be calculated incorrectly. ([#3928](https://github.com/craftcms/commerce/issues/3928))
- Fixed a bug where catalog pricing rules’ element selector modals didn’t have site selection menus. ([#3917](https://github.com/craftcms/commerce/issues/3917))
- Fixed a bug where payment modals on Edit Order pages were showing incorrect payment currencies. ([#3919](https://github.com/craftcms/commerce/issues/3919))
- Fixed a SQL error that could occur when querying inventory transfers.

## 5.3.4 - 2025-02-26

- Fixed a bug where discounts weren’t applying if an order was recalculated more than once in the same request. ([#3896](https://github.com/craftcms/commerce/issues/3896))
- Fixed a bug where shipping rules weren’t saving their shipping category conditions in non-primary stores. ([#3851](https://github.com/craftcms/commerce/issues/3851))
- Fixed a PHP error that could occur on order completion, for orders with disabled variants in the non-primary store.
- Fixed a bug where Edit Gateway pages were showing duplicate settings.

## 5.3.3 - 2025-02-19

- Fixed a bug where line item totals could be formatted in the wrong currency on Edit Order pages. ([#3891](https://github.com/craftcms/commerce/issues/3891))
- Fixed a bug where email and order status change events weren’t getting triggered in non-primary stores.

## 5.3.2.2 - 2025-02-10

- Fixed a bug where carts’ adjustment totals could be calculated incorrectly. ([#3888](https://github.com/craftcms/commerce/issues/3888))
- Fixed a styling issue on the Edit Order page. ([#3889](https://github.com/craftcms/commerce/issues/3889))

## 5.3.2.1 - 2025-02-07

- Fixed a bug where tax and shipping totals weren’t being recalculated in `commerce/cart/*` action requests. ([#3888](https://github.com/craftcms/commerce/issues/3888))

## 5.3.2 - 2025-02-06

- Added `craft\commerce\collections\InventoryMovementCollection::getPurchasables()`.
- Added `craft\commerce\base\Gateway::transactionSupportsRefund()`.
- Fixed a bug where product variants weren’t getting restored when soft-deleted products were restored. ([#3815](https://github.com/craftcms/commerce/issues/3815))
- Fixed a bug where purchasables’ cached per-store stock totals weren’t getting updated when inventory was moved.
- Fixed a bug where it wasn’t possible to update inventory transfers that contained deleted inventory items.
- Fixed a bug where the `commerce/cart/update-cart` action could return unnecessary validation errors. ([3873](https://github.com/craftcms/commerce/issues/3873))

## 5.3.1 - 2025-02-03

- Improved logging when a user deletion is prevented due to the user having Commerce orders. ([#3686](https://github.com/craftcms/commerce/issues/3686))
- Fixed a PHP error that could occur when calculating tax adjustments. ([#3822](https://github.com/craftcms/commerce/issues/3822))
- Fixed a PHP error that could occur when updating an order’s status from the CLI. ([#3858](https://github.com/craftcms/commerce/issues/3858))
- Fixed a bug where additional tax ID validators where not being checked when a store’s “Validate Business Tax ID as Vat ID” setting was enabled.
- Fixed a bug where the deprecated `craft\commerce\models\TaxRate::$isVat` property was still being set. ([#3874](https://github.com/craftcms/commerce/issues/3874))
- Fixed a bug where emails could be rendered in the wrong language when sent manually from the control panel. ([#3852](https://github.com/craftcms/commerce/issues/3852))
- Fixed an error that occurred when rendering a Link field with a product selected on the front end. ([#3833](https://github.com/craftcms/commerce/issues/3833))

## 5.3.0.2 - 2025-01-31

- Fixed a bug where gateways weren’t ensuring handle uniqueness. ([#3839](https://github.com/craftcms/commerce/issues/3839))

## 5.3.0.1 - 2025-01-30

- Fixed a bug where the `craft\commerce\events\CartPurgeEvent` could not be used in any event. ([#2721](https://github.com/craftcms/commerce/issues/2721))
- Added `craft\commerce\services\Carts::EVENT_BEFORE_PURGE_INACTIVE_CARTS`. ([#3684](https://github.com/craftcms/commerce/discussions/3684))

## 5.3.0 - 2025-01-30

### Store Management
- Archived gateways are now listed on the Gateways index page. ([#3839](https://github.com/craftcms/commerce/issues/3839))
- Added card view designers for products and variants. ([#3809](https://github.com/craftcms/commerce/pull/3809))
- Order conditions can now have “Coupon Code” and “Payment Gateway” rules. ([#3776](https://github.com/craftcms/commerce/discussions/3776), [#3722](https://github.com/craftcms/commerce/discussions/3722))
- Product variant conditions can now have a “Product” rule.
- Tax rates now have statuses. ([#3790](https://github.com/craftcms/commerce/discussions/3790))
- It’s now possible to restore soft-deleted product variants.
- Improved Craft Commerce navigation and breadcrumb labels.
- Added an “Allow out of stock purchases” option to purchasables. ([#3649](https://github.com/craftcms/commerce/discussions/3649))

### Administration
- The “Recipient”, “BCC’d Recipient”, and “CC’d Recipient” email settings now support being set to environment variables. ([#3738](https://github.com/craftcms/commerce/issues/3738))
- It’s now possible to view (but not edit) system and plugin settings on environments where `allowAdminChanges` is disabled.

### Development
- Added the `couponCode` order query param.
- Orders’ `makePrimaryShippingAddress` and `makePrimaryBillingAddress` property values now persist during checkout.
- The `commerce/update-cart` action now includes an `originalCart` key in JSON responses. ([#430](https://github.com/craftcms/commerce/issues/430))

### Extensibility
- Added support for registering custom tax ID validators.
- Added `craft\commerce\base\InventoryItemTrait`.
- Added `craft\commerce\base\InventoryItemTrait`.
- Added `craft\commerce\base\InventoryLocationTrait`.
- Added `craft\commerce\base\InventoryLocationTrait`.
- Added `craft\commerce\base\Purchasable::hasInventory()`.
- Added `craft\commerce\base\Purchasable::loadSales()`.
- Added `craft\commerce\base\TaxIdValidatorInterface`.
- Added `craft\commerce\controllers\BaseStoreManagementController::getStoreSwitch()`.
- Added `craft\commerce\elements\Purchasable::$allowOutOfStockPurchases`.
- Added `craft\commerce\elements\Purchasable::getIsOutOfStockPurchasingAllowed()`.
- Added `craft\commerce\elements\conditions\orders\CouponCodeConditionRule`.
- Added `craft\commerce\elements\conditions\variants\ProductConditionRule`.
- Added `craft\commerce\elements\db\OrderQuery::$couponCode`.
- Added `craft\commerce\elements\db\OrderQuery::couponCode()`.
- Added `craft\commerce\events\CartPurgeEvent`.
- Added `craft\commerce\events\PurchasableOutOfStockPurchasesAllowedEvent`.
- Added `craft\commerce\services\Gateways\getAllArchivedGateways()`.
- Added `craft\commerce\services\Inventory::updateInventoryLevel()`.
- Added `craft\commerce\services\Inventory::updatePurchasableInventoryLevel()`.
- Added `craft\commerce\services\Purchasables::EVENT_PURCHASABLE_OUT_OF_STOCK_PURCHASES_ALLOWED`.
- Added `craft\commerce\services\Purchasables::isPurchasableOutOfStockPurchasingAllowed()`.
- Added `craft\commerce\services\Taxes::EVENT_REGISTER_TAX_ID_VALIDATORS`.
- Added `craft\commerce\services\Taxes::getEnabledTaxIdValidators()`.
- Added `craft\commerce\services\Taxes::getTaxIdValidators()`.
- Added `craft\commerce\taxidvalidators\EuVatIdValidator`.

### System
- Craft Commerce now requires Craft CMS 5.6.0 or later.
- Fixed a bug where orders’ promotional prices could be calculated incorrectly when using sales.
- Fixed a bug where the `commerce/cart/update-cart` action wasn’t respecting `makePrimaryShippingAddress` and `makePrimaryBillingAddress` params for newly-created addresses. ([#3864](https://github.com/craftcms/commerce/pull/3864))
- Fixed a PHP error that could occur when viewing discounts. ([#3844](https://github.com/craftcms/commerce/issues/3844))

## 5.2.12.1 - 2025-01-23

- Fixed a JavaScript error that occurred when updating an order’s status for a non-primary store on order indexes.

## 5.2.12 - 2025-01-22

- Fixed a bug where product types’ “Max Variants” settings weren’t being respected. ([#3845](https://github.com/craftcms/commerce/issues/3845))
- Fixed a bug where products could be duplicated by users without the “Create products” permission for the product type. ([#3838](https://github.com/craftcms/commerce/issues/3838))
- Fixed a PHP error that could occur when updating a cart. ([#3842](https://github.com/craftcms/commerce/issues/3842))
- Fixed a PHP error that could occur when adding an invalid address to a cart. ([#3848](https://github.com/craftcms/commerce/issues/3848))

## 5.2.11 - 2025-01-02

- Fixed an error that occurred when rendering a Link field with a product selected on the front end. ([#3833](https://github.com/craftcms/commerce/issues/3833))

## 5.2.10 - 2024-12-18

- Fixed a PHP error that could occur when eager-loading variants’ owners. ([#3817](https://github.com/craftcms/commerce/issues/3817))
- Fixed a bug where variant chips weren’t rendering correctly. ([#3813](https://github.com/craftcms/commerce/issues/3813))

## 5.2.9.1 - 2024-12-13

- Fixed a bug where line item promotional prices weren’t updated when upgrading to Commerce 5.

## 5.2.9 - 2024-12-11

- Fixed a PHP error that could occur when updating the inventory of a purchasable for a non-primary site. ([#3788](https://github.com/craftcms/commerce/issues/3788))
- Fixed a PHP error that occurred when making a partial payment on an order from the control panel. ([#3804](https://github.com/craftcms/commerce/issues/3804))
- Fixed a PHP error that could occur when calculating order totals. ([#3802](https://github.com/craftcms/commerce/issues/3802))
- Fixed a bug where product indexes weren’t always showing the correct price. ([#3807](https://github.com/craftcms/commerce/issues/3807))
- Fixed a bug where changes to inline-editable Matrix fields weren’t getting saved for product variants. ([#3805](https://github.com/craftcms/commerce/issues/3805))
- Fixed a bug where the Edit Order page wasn’t showing order errors.

## 5.2.8 - 2024-12-04

- Fixed a bug where line items weren’t getting hyperlinked within Edit Order pages. ([#3792](https://github.com/craftcms/commerce/issues/3792))
- Fixed a bug where Inventory pages were showing draft purchasables.
- Fixed a PHP error that could occur when creating inventory transfers. ([#3696](https://github.com/craftcms/commerce/issues/3696))
- Fixed a bug where prices weren’t getting formatted per the user’s formatting locale, in payment models on Edit Order pages. ([#3789](https://github.com/craftcms/commerce/issues/3789))
- Fixed a bug where store settings weren’t respecting environment variables. ([#3786](https://github.com/craftcms/commerce/issues/3786))

## 5.2.7 - 2024-12-02

- Fixed an error that occurred on the Orders index page when running Craft CMS 5.5.4 or later. ([#3793](https://github.com/craftcms/commerce/issues/3793))
- Fixed a bug where a structured product type’s “Max Levels” setting wasn’t being respected. ([#3785](https://github.com/craftcms/commerce/issues/3785))
- Fixed an information disclosure vulnerability.

## 5.2.6 - 2024-11-26

- Fixed a bug where variant prices could be displayed incorrectly when inline editing. ([#3768](https://github.com/craftcms/commerce/issues/3768))
- Fixed a performance degradation bug with variant queries. ([#3758](https://github.com/craftcms/commerce/issues/3758))
- Fixed a PHP error that could occur when managing store settings. ([#3780](https://github.com/craftcms/commerce/issues/3780))

## 5.2.5 - 2024-11-20

- The `resave/products`, `resave/orders`, and `resave/carts` commands now support the `--with-fields` option.
- Fixed a SQL error that could occur when updating. ([#3778](https://github.com/craftcms/commerce/issues/3778))

## 5.2.4 - 2024-11-14

- Improved the performance of `craft\commerce\elements\Product::getVariants()`. ([#3578](https://github.com/craftcms/commerce/issues/3758))
- Fixed a SQL error that could occur when creating a variant. ([#3763](https://github.com/craftcms/commerce/issues/))

## 5.2.3 - 2024-11-13

- Fixed a performance degradation bug with variant queries. ([#3758](https://github.com/craftcms/commerce/issues/3758))
- Fixed a bug where it was possible to select purchasables that didn’t belong to an order’s site, from Edit Order pages. ([#3756](https://github.com/craftcms/commerce/issues/3756))

## 5.2.2.1 - 2024-11-08

- Fixed a PHP error that could occur when retrieving a variant. ([#3754](https://github.com/craftcms/commerce/issues/3754))

## 5.2.2 - 2024-11-06

- Fixed a bug where product revisions weren’t storing variant relations.
- Fixed a PHP error that occurred when calling a product or variant’s `render()` method. ([#3742](https://github.com/craftcms/commerce/issues/3742))
- Fixed a bug where inventory data wasn’t getting saved when creating a new variant. ([#3661](https://github.com/craftcms/commerce/issues/3661))

## 5.2.1 - 2024-10-23

- Fixed a bug where the Commerce subnav could be missing the “Product” nav item. ([#3735](https://github.com/craftcms/commerce/issues/3735))
- Fixed PHP errors that could occur when completing an order. ([#3733](https://github.com/craftcms/commerce/issues/3733), [#3736](https://github.com/craftcms/commerce/issues/3736))

## 5.2.0 - 2024-10-16

### Store Management
- Products can now be structured, per product type.
- It’s now possible for discounts to explicitly require a coupon code. ([#3132](https://github.com/craftcms/commerce/issues/3132))
- New order addresses now default to the store’s country on Order Edit screens. ([#3306](https://github.com/craftcms/commerce/issues/3306))
- Product conditions can now have a “Variant Search” rule. ([#3689](https://github.com/craftcms/commerce/issues/3689))

### Development
- Added the `onPromotion` purchasable query param.
- Added the `onPromotion` GraphQL variant query argument.

### Extensibility
- Added `craft\commerce\console\controllers\UpgradeController::$v3droppableColumns`
- Added `craft\commerce\console\controllers\UpgradeController::EVENT_BEFORE_DROP_V3_DATABASE_ENTITIES`.
- Added `craft\commerce\elements\Product::EVENT_DEFINE_PARENT_SELECTION_CRITERIA`.
- Added `craft\commerce\elements\conditions\products\ProductVariantSearchConditionRule`.
- Added `craft\commerce\elements\db\Purchasable::$onPromotion`.
- Added `craft\commerce\elements\db\Purchasable::onPromotion()`.
- Added `craft\commerce\events\UpgradeEvent`.
- Added `craft\commerce\models\Discount::$requireCouponCode`.
- Added `craft\commerce\models\ProductType::$isStructure`.
- Added `craft\commerce\models\ProductType::$maxLevels`.
- Added `craft\commerce\models\ProductType::$structureId`.
- Added `craft\commerce\models\ProductType::DEFAULT_PLACEMENT_BEGINNING`.
- Added `craft\commerce\models\ProductType::DEFAULT_PLACEMENT_END`.
- Added `craft\commerce\models\ProductType::getConfig()`.

### System
- Improved the performance of adding items to the cart.
- Improved the performance of shipping rule matching when an order condition formula is used. ([3653](https://github.com/craftcms/commerce/pull/3653))
- Craft Commerce now requires Money PHP 4.2 or later.
- Fixed a bug where outstanding order balances could be calculated incorrectly. ([#3403](https://github.com/craftcms/commerce/issues/3403))

## 5.1.4 - 2024-10-16

- Fixed a PHP error that could occur when creating a subscription. ([#3710](https://github.com/craftcms/commerce/issues/3710))
- Fixed a bug where inventory items could appear with blank descriptions on the Inventory management screen. ([#3706](https://github.com/craftcms/commerce/issues/3706))
- Fixed a bug where additional buttons defined with `craft\commerce\elements\Order::EVENT_DEFINE_ADDITIONAL_BUTTONS` weren’t displayed on Edit Order screens. ([#3692](https://github.com/craftcms/commerce/issues/3692))
- Fixed a bug where email errors weren’t displayed on Edit Order screens. ([#3693](https://github.com/craftcms/commerce/issues/3693))
- Fixed a bug where `craft\commerce\helpers\Currency::formatAsCurrency()` wasn’t stripping zeros. ([#3716](https://github.com/craftcms/commerce/issues/3716))

## 5.1.3 - 2024-10-02

- Fixed a bug where variants weren’t respecting their product’s propagation method.
- Fixed a PHP error that could occur when creating a new product.
- Fixed a bug where Edit Product screens were showing shipping categories that weren’t available to the current store. ([#3690](https://github.com/craftcms/commerce/issues/3690))
- Fixed a bug where Edit Product screens were showing tax categories that weren’t available to the product type. ([#3690](https://github.com/craftcms/commerce/issues/3690))
- Fixed a bug where Edit Order screens were displaying the store name twice.
- Fixed a bug where `craft\commerce\models\CatalogPricingRule::$description` was not being populated. ([#3699](https://github.com/craftcms/commerce/issues/3699))
- Fixed a bug where catalog pricing rules were generating prices incorrectly. ([#3700](https://github.com/craftcms/commerce/issues/3700))
- Fixed a PHP error that could occur when deleting a user with orders. ([#3686](https://github.com/craftcms/commerce/issues/3686))

## 5.1.2 - 2024-09-19

- Fixed a bug where shipping methods weren’t validating if a shipping method in a different store had the same name. ([#3676](https://github.com/craftcms/commerce/issues/3676))
- Fixed a bug where any modifications to `craft\commerce\events\CreateSubscriptionEvent::$parameters` weren’t being passed to the gateway’s `subscribe()` method.
- Fixed a bug where stores’ aggregate stock levels weren’t getting updated when inventory changed. ([#3668](https://github.com/craftcms/commerce/issues/3668))
- Fixed a bug where addresses weren’t being automatically added on Edit Order screens. ([#3673](https://github.com/craftcms/commerce/issues/3673))
- Fixed a PHP error that could occur when viewing an Edit Order screen after deleting a purchasable. ([#3677](https://github.com/craftcms/commerce/issues/3677))
- Fixed a bug where some strings weren’t getting translated on Edit Order screens.
- Fixed a JavaScript error that could occur when editing an order.

## 5.1.1 - 2024-09-10

- Fixed XSS vulnerabilities.

## 5.1.0.1 - 2024-09-05

- Fixed a bug where catalog pricing rules weren’t respecting product conditions. ([#3544](https://github.com/craftcms/commerce/issues/3544))

## 5.1.0 - 2024-09-04

### Store Management
- It’s now possible to manage transfers between inventory locations.
- Catalog pricing rules now support flexible matching based on product and variant conditions. ([#3544](https://github.com/craftcms/commerce/issues/3544))
- Variant conditions can now have an “SKU” rule.

### Administration
- It’s now possible to create custom line items. ([#2301](https://github.com/craftcms/commerce/discussions/2301), [#2233](https://github.com/craftcms/commerce/discussions/2233), [#2345](https://github.com/craftcms/commerce/discussions/2345))
- Added the “Propagation Method” setting to product types. ([#3537](https://github.com/craftcms/commerce/discussions/3537), [#3296](https://github.com/craftcms/commerce/discussions/3296), [#3372](https://github.com/craftcms/commerce/discussions/3372), [#2375](https://github.com/craftcms/commerce/discussions/2375))
- Added “Title Translation Method” settings to product types, for products and variants. ([#3462](https://github.com/craftcms/commerce/issues/3462), [#2466](https://github.com/craftcms/commerce/discussions/2466))
- Added support for selecting products in Link fields.
- Added the “Manage donation settings” permission.
- Added the “Manage inventory transfers” permission.
- Added the “Manage payment currencies” permission.
- Added the “Manage store general setting” permission.
- Added the “Manage subscription plans” permission.

### Extensibility
- Added `craft\commerce\controllers\TransfersController`.
- Added `craft\commerce\elements\Order::EVENT_AFTER_LINE_ITEMS_REFRESHED`.
- Added `craft\commerce\elements\Order::EVENT_BEFORE_LINE_ITEMS_REFRESHED`.
- Added `craft\commerce\elements\Product::$defaultBasePrice`.
- Added `craft\commerce\elements\Product::$storeId`.
- Added `craft\commerce\elements\Product::getCurrencyAttributes()`.
- Added `craft\commerce\elements\Product::getStore()`.
- Added `craft\commerce\elements\Transfer`.
- Added `craft\commerce\elements\conditions\products\CatalogPricingRuleProductCondition`.
- Added `craft\commerce\elements\conditions\transfers\TransferCondition`.
- Added `craft\commerce\elements\conditions\variants\CatalogPricingRuleVariantCondition`.
- Added `craft\commerce\elements\db\TransferQuery`.
- Added `craft\commerce\enums\LineItemType`.
- Added `craft\commerce\enums\TransferStatusType`.
- Added `craft\commerce\fieldlayoutelements\TransferManagementField`.
- Added `craft\commerce\models\CatalogPricingRule::getProductCondition()`.
- Added `craft\commerce\models\CatalogPricingRule::getVariantCondition()`.
- Added `craft\commerce\models\CatalogPricingRule::setProductCondition()`.
- Added `craft\commerce\models\CatalogPricingRule::setVariantCondition()`.
- Added `craft\commerce\models\LineItem::$type`.
- Added `craft\commerce\models\LineItem::getHasFreeShipping()`.
- Added `craft\commerce\models\LineItem::getIsPromotable()`.
- Added `craft\commerce\models\LineItem::getIsShippable()`.
- Added `craft\commerce\models\LineItem::getIsTaxable()`.
- Added `craft\commerce\models\LineItem::populate()`.
- Added `craft\commerce\models\LineItem::refresh()`.
- Added `craft\commerce\models\LineItem::setHasFreeShipping()`.
- Added `craft\commerce\models\LineItem::setIsPromotable()`.
- Added `craft\commerce\models\LineItem::setIsShippable()`.
- Added `craft\commerce\models\LineItem::setIsTaxable()`.
- Added `craft\commerce\models\ProductType::$productTitleTranslationKeyFormat`.
- Added `craft\commerce\models\ProductType::$productTitleTranslationMethod`.
- Added `craft\commerce\models\ProductType::$propagationMethod`.
- Added `craft\commerce\models\ProductType::$variantTitleTranslationKeyFormat`.
- Added `craft\commerce\models\ProductType::$variantTitleTranslationMethod`.
- Added `craft\commerce\models\ProductType::getSiteIds()`.
- Added `craft\commerce\models\TransferDetail`.
- Added `craft\commerce\record\TransferDetail`.
- Added `craft\commerce\records\ProductType::$productTitleTranslationKeyFormat`.
- Added `craft\commerce\records\ProductType::$productTitleTranslationMethod`.
- Added `craft\commerce\records\ProductType::$propagationMethod`.
- Added `craft\commerce\records\ProductType::$variantTitleTranslationKeyFormat`.
- Added `craft\commerce\records\ProductType::$variantTitleTranslationMethod`.
- Added `craft\commerce\services\CatalogPricing::createCatalogPricesQuery()`
- Added `craft\commerce\services\InventoryLocations::getAllInventoryLocationsAsList`
- Added `craft\commerce\services\LineItems::create()`.
- Added `craft\commerce\services\LineItems::resolveCustomLineItem()`.
- Added `craft\commerce\services\Transfers`.
- Deprecated `craft\commerce\models\LineItem::populateFromPurchasable()`. `populate()` should be used instead.
- Deprecated `craft\commerce\models\LineItem::refreshFromPurchasable()`. `refresh()` should be used instead.
- Deprecated `craft\commerce\services\CatalogPricing::createCatalogPricingQuery()`. `createCatalogPricesQuery()` should be used instead.
- Deprecated `craft\commerce\services\LineItems::createLineItem()`. `create()` should be used instead.
- Removed `craft\commerce\fieldlayoutelements\UserCommerceField`.

### System
- Craft Commerce now requires Craft CMS 5.2 or later.

## 5.0.19 - 2024-09-04

- Fixed a bug where calculated catalog prices weren’t getting rounded to the decimal precision of the store’s currency.
- Fixed a PHP error that occurred when calling `craft\commerce\elements\Variant::getSales()`.
- Fixed a SQL error that could occur when upgrading to Commerce 5.

## 5.0.18 - 2024-08-28

- Fixed a PHP error that could occur when default addresses were set on a cart. ([#3641](https://github.com/craftcms/commerce/issues/3641))
- Fixed a bug were the “Auto Set New Cart Addresses” store setting was not persisting when saved.

## 5.0.17 - 2024-08-21

- Fixed a bug where variant indexes weren’t displaying promotion prices as currency values.
- Fixed a PHP error that could occur when sending an order email. ([#3596](https://github.com/craftcms/commerce/issues/3596))
- Fixed a bug where dimension fields were not displaying values in the correct formatting locale. ([#3636](https://github.com/craftcms/commerce/issues/3636))
- Fixed a bug where users couldn’t access catalog pricing rules when the current user had permission. ([#3639](https://github.com/craftcms/commerce/issues/3639))
- Fixed a bug where available shipping methods were not returned in order of price. ([#3631](https://github.com/craftcms/commerce/issues/3631))

## 5.0.16.2 - 2024-08-16

- Fixed a bug where variants’ `sku` values could be cleared out when saving a product revision.

## 5.0.16.1 - 2024-08-16

- Fixed a bug where variants’ `sku` values could be cleared out when saving a product.
- Fixed a bug where `craft\commerce\elements\Product::getVariants()` wasn’t respecting variants’ site statuses.

## 5.0.16 - 2024-08-14

- It’s now possible to duplicate variants.
- It’s now possible to search for orders by shipping and billing address. ([#3603](https://github.com/craftcms/commerce/pull/3603))
- Fixed a bug where it wasn’t possible to remove the last email from an order status configuration. ([#3621](https://github.com/craftcms/commerce/issues/3621))
- Fixed a bug where the “Create Sale” and “Create Discount” product index actions weren’t working. ([#3611](https://github.com/craftcms/commerce/issues/3611))
- Fixed a bug where `craft\commerce\elements\Order::getOrderStatus()` could incorrectly return `null`. ([#3615](https://github.com/craftcms/commerce/issues/3615))
- Fixed a bug where draft variants became orphaned when products were deleted.
- Fixed a PHP error that occurred when using a custom queue driver. ([#3619](https://github.com/craftcms/commerce/pull/3619))
- Fixed a bug where stat widgets weren’t respecting the user’s preferred week start day. ([#3620](https://github.com/craftcms/commerce/pull/3620))
- Fixed a bug where variants weren’t getting duplicated when duplicating a product. ([#924](https://github.com/craftcms/commerce/issues/924))

## 5.0.15 - 2024-07-31

- Fixed a SQL error that could occur when upgrading to Commerce 5 on PostgreSQL. ([#3600](https://github.com/craftcms/commerce/pull/3600), [#3601](https://github.com/craftcms/commerce/pull/3601))
- Fixed a bug where payment modals weren’t calculating additional payment currencies on Edit Order pages.
- Fixed a PHP error that occurred when retrieving an order that referenced a deleted payment currency.
- Fixed a bug where Edit Variant screens were showing shipping categories that were unrelated to the current store. ([#3608](https://github.com/craftcms/commerce/issues/3608))

## 5.0.14 - 2024-07-24

- Fixed a bug where account activation emails weren’t being sent on order completion. ([#3226](https://github.com/craftcms/commerce/issues/3226))
- Fixed a bug where email previewing wasn’t working on installs with multiple stores. ([#3595](https://github.com/craftcms/commerce/issues/3595))
- Fixed a bug where emails sent via the control panel could be rendered with the wrong language.
- Fixed a SQL error that occurred when exporting order line items. ([#3592](https://github.com/craftcms/commerce/issues/3592))
- Fixed a PHP error that could occur when generating catalog prices. ([#3591](https://github.com/craftcms/commerce/issues/3591))

## 5.0.13 - 2024-07-18

- Fixed a SQL error that could occur when updating Commerce on PostgreSQL. ([#3588](https://github.com/craftcms/commerce/pull/3588))
- Fixed a SQL error that could occur when saving a payment currency. ([#3563](https://github.com/craftcms/commerce/issues/3563))
- Fixed a bug where SCA payment sources prevented subscriptions from starting. ([#3590](https://github.com/craftcms/commerce/pull/3590))
- Fixed PHP error that occurred when saving an estimated billing address. ([#3549](https://github.com/craftcms/commerce/pull/3549))
- Fixed a bug where variant indexes were including table columns for all custom fields added to variant field layouts, across all product types. ([#15373](https://github.com/craftcms/cms/issues/15373))
- Fixed a bug where the “Ignore promotional prices” discount setting wasn’t getting saved correctly. ([#3573](https://github.com/craftcms/commerce/issues/3573))
- Fixed a bug where setting a new default variant wouldn’t persist. ([#3565](https://github.com/craftcms/commerce/issues/3565), [#3564](https://github.com/craftcms/commerce/issues/3564), [#3589](https://github.com/craftcms/commerce/issues/3589))

## 5.0.12.2 - 2024-07-12

- Fixed a bug where shipping rule descriptions weren’t being saved. ([#3580](https://github.com/craftcms/commerce/issues/3580))
- Fixed a SQL error that could occur when updating. ([#3581](https://github.com/craftcms/commerce/issues/3581))

## 5.0.12.1 - 2024-07-12

- Fixed a SQL error that occurred when updating.

## 5.0.12 - 2024-07-11

- Variant index tables can now have a “Promotable” column. ([#3571](https://github.com/craftcms/commerce/issues/3571))
- Added `craft\commerce\base\Purchasable::availableShippingCategories()`.
- Added `craft\commerce\base\Purchasable::availableTaxCategories()`.
- Added `craft\commerce\base\Purchasable::shippingCategoryFieldHtml()`.
- Added `craft\commerce\base\Purchasable::taxCategoryFieldHtml()`.
- Added `craft\commerce\elements\Variant::availableShippingCategories()`.
- Added `craft\commerce\elements\Variant::availableTaxCategories()`.
- Added `craft\commerce\events\PdfRenderEvent::$sourcePdf`. ([#3543](https://github.com/craftcms/commerce/issues/3543))
- Fixed a SQL error that occurred when reordering order statuses on PostgreSQL. ([#3554](https://github.com/craftcms/commerce/issues/3554))
- Fixed a SQL error that could occur when saving a payment currency. ([#3563](https://github.com/craftcms/commerce/issues/3563))
- Fixed a bug where it was possible to select shipping and tax categories that weren’t allowed for the product type. ([#3557](https://github.com/craftcms/commerce/issues/3557))
- Fixed a bug where payment currencies, shipping categories, and tax categories weren’t deletable. ([#3548](https://github.com/craftcms/commerce/issues/3548))
- Fixed a bug where variant field layouts could render incorrectly. ([#3570](https://github.com/craftcms/commerce/issues/3570))
- Fixed a bug where address custom fields weren’t visible on Edit Inventory Location pages. ([#3569](https://github.com/craftcms/commerce/issues/3569))
- Fixed a SQL error that could occur when fixing foreign keys.

## 5.0.11.1 - 2024-06-20

- Fixed a PHP error that could occur on app initialization.

## 5.0.11 - 2024-06-18

- Added `craft\commerce\elements\Product::getDefaultPrice()`.
- Added `craft\commerce\elements\Product::setDefaultPrice()`.
- Fixed a bug where `craft\commerce\elements\Product::$defaultPrice` could return an incorrect value.
- Fixed a bug where default variant attributes weren’t being saved on products.
- Fixed a bug where search wasn’t working on user indexes.

## 5.0.10.1 - 2024-06-14

- Fixed a bug where duplicate Store location addresses were being created.
- Fixed a bug where a customers’ primary address selections weren’t being saved.

## 5.0.10 - 2024-06-13

- `craft\elements\User::toArray()` now includes `primaryBillingAddressId` and `primaryShippingAddressId` values in response arrays.
- `craft\elements\Address::toArray()` now includes `isPrimaryBilling` and `isPrimaryShipping` values in response arrays for user addresses.
- Fixed a PHP error that could occur when saving a discount. ([#3538](https://github.com/craftcms/commerce/issues/3538))
- Fixed a bug where the “Edit” action could be incorrectly shown when managing inventory locations.

## 5.0.9 - 2024-06-05

- Product Title fields are no longer shown when “Show the Title field” is disabled and there’s a validation error on the `title` attribute. ([craftcms/cms#13876](https://github.com/craftcms/cms/issues/13876))
- Fixed a PHP error that occurred when saving donation settings on multi-store installs. ([#3521](https://github.com/craftcms/commerce/issues/3521))

## 5.0.8 - 2024-05-29

- Fixed a bug where orders’ `shippingMethodName` values could be cleared out when saving a completed order with a plugin-provided shipping method. ([#3519](https://github.com/craftcms/commerce/issues/3519))
- Fixed a PHP error that could occur on app initialization.
- Fixed missing validation for Inventory Location handles. ([#3511](https://github.com/craftcms/commerce/issues/3511))
- Fixed a SQL error that could occur when switching sites with a cart cookie set. ([#3522](https://github.com/craftcms/commerce/issues/3522))
- Fixed an error that could occur when attempting to save a variant with special characters. ([#3516](https://github.com/craftcms/commerce/issues/3516))

## 5.0.7 - 2024-05-22

- Improved store query performance. ([#3481](https://github.com/craftcms/commerce/issues/3481))
- Added `craft\commerce\gql\types\input\IntFalse`.
- Fixed a bug where disclosure menus on the Stores index page weren’t listing all their items.
- Fixed an SQL error that occurred when querying for purchasables with the `hasStock` param. ([#3505](https://github.com/craftcms/commerce/issues/3505))
- Fixed an error that could occur when querying for products or variants via GraphQL.
- Fixed a SQL error that could occur when generating the pricing catalog. ([#3513](https://github.com/craftcms/commerce/issues/3513))
- Fixed a bug where untracked stock items weren’t displaying correctly in the example templates. ([#3510](https://github.com/craftcms/commerce/issues/3510))
- Fixed a bug where the pricing catalog wasn’t getting updated after a pricing rule was disabled. ([#3515](https://github.com/craftcms/commerce/issues/3515))
- Fixed an SQL error that could occur when switching stores. ([#3501](https://github.com/craftcms/commerce/issues/3501))

## 5.0.6 - 2024-05-15

- Fixed an error that occurred when deleting or duplicating a shipping rule on the Edit Shipping Rule screen. ([#3490](https://github.com/craftcms/commerce/issues/3490))
- Fixed a bug where dimension fields did not respect their product type visibility settings. ([#3493](https://github.com/craftcms/commerce/issues/3493))
- Fixed a SQL error that occurred when updating. ([#3495](https://github.com/craftcms/commerce/pull/3495),[#3496](https://github.com/craftcms/commerce/issues/3496))

## 5.0.5 - 2024-05-09

- Fixed a SQL error that could occur during installation. ([#3492](https://github.com/craftcms/commerce/issues/3492), [#3488](https://github.com/craftcms/commerce/issues/3488))

## 5.0.4 - 2024-05-08

- Fixed a SQL error that could occur on the Edit Store screen. ([#3482](https://github.com/craftcms/commerce/issues/3482))
- Fixed a SQL error that could that occurred when using the `hasSales` variant query param. ([#3483](https://github.com/craftcms/commerce/issues/3483))
- Fixed SQL errors that could occur during installation. ([#3486](https://github.com/craftcms/commerce/issues/3486), [#3488](https://github.com/craftcms/commerce/issues/3488))

## 5.0.3 - 2024-05-02

- Added `craft\commerce\helpers\ProjectConfigData::ensureAllStoresProcessed()`.
- Added `craft\commerce\models\OrderStatus::getConfig()`.
- Fixed a bug where it wasn’t possible to download PDFs from the Orders index page. ([#3477](https://github.com/craftcms/commerce/issues/3477))
- Fixed an error that could occur when installing Craft CMS + Craft Commerce with an existing project config. ([#3472](https://github.com/craftcms/commerce/issues/3472))
- Fixed a bug where order status configs were missing their store assignments after rebuilding the project config.

## 5.0.2 - 2024-05-01

- Fixed a bug where setting a default tax zone would unset the default zone for all other stores. ([#3473](https://github.com/craftcms/commerce/issues/3473))
- Fixed a bug where email queue jobs weren’t completing. ([#3476](https://github.com/craftcms/commerce/issues/3476))
- Fixed a bug where it wasn’t possible to create a new order for a non-primary store from the control panel. ([#3474](https://github.com/craftcms/commerce/issues/3474))

## 5.0.1 - 2024-05-01

- Fixed a bug where the “Commerce” Edit User screen wasn’t showing.
- Added `craft\commerce\controllers\UsersController`.
- Deprecated `craft\commerce\fields\UserCommerceField`.

## 5.0.0 - 2024-04-30

### Store Management
- It’s now possible to manage multiple stores (up to five). ([#2283](https://github.com/craftcms/commerce/discussions/2283))
- It’s now possible to manage multiple inventory locations (up to five). ([#2286](https://github.com/craftcms/commerce/discussions/2286), [#2669](https://github.com/craftcms/commerce/discussions/2669))
- Added support for catalog pricing of purchasables, improving scalability and pricing flexibility for high-volume stores.
- Products now support drafts, autosaving, and versioning. ([#2358](https://github.com/craftcms/commerce/discussions/2358))
- Product variants are now managed via nested element indexes rather than inline-editable blocks.
- Product variants’ field layouts now support multiple tabs.
- Product pages’ breadcrumbs now include a menu that links to each editable product type.
- It’s now possible to create new products from product select modals when a custom source is selected, if the source is configured to only show products of one type.
- The Products index page now shows a primary “New product” button when a custom source is selected, if the source is configured to only show products of one type.
- Order conditions can now have a “Total Weight” rule.
- Shipping methods and shipping rules now support flexible order matching, based on an order condition.
- Users’ orders, carts, and subscriptions are now managed on a dedicated “Commerce” screen within Edit User sections.

### Administration
- Added a new “Manage inventory stock levels” permission.
- Added a new “Manage inventory locations” permission.

### Development
- Added the `currentStore` Twig variable.
- Added `commerce/pricing-catalog/generate` command.
- Deprecated the `hasUnlimitedStock` variant query param. `inventoryTracked` should be used instead.
- Removed the `shippingCategory`, `shippingCategoryId`, `taxCategory`, and `taxCategoryId` product query params. The corresponding variant query params can be used instead.
- Removed the `showEditUserCommerceTab` config setting.

### Extensibility
- Added `craft\commerce\base\CatalogPricingConditionRuleInterface`.
- Added `craft\commerce\base\EnumHelpersTrait`
- Added `craft\commerce\base\HasStoreInterface`.
- Added `craft\commerce\base\InventoryMovementInterface`.
- Added `craft\commerce\base\InventoryMovement`.
- Added `craft\commerce\base\Purchasable::$availableForPurchase`.
- Added `craft\commerce\base\Purchasable::$freeShipping`.
- Added `craft\commerce\base\Purchasable::$height`.
- Added `craft\commerce\base\Purchasable::$inventoryTracked`
- Added `craft\commerce\base\Purchasable::$length`.
- Added `craft\commerce\base\Purchasable::$maxQty`.
- Added `craft\commerce\base\Purchasable::$minQty`.
- Added `craft\commerce\base\Purchasable::$promotable`.
- Added `craft\commerce\base\Purchasable::$shippingCategoryId`.
- Added `craft\commerce\base\Purchasable::$stock`
- Added `craft\commerce\base\Purchasable::$taxCategoryId`.
- Added `craft\commerce\base\Purchasable::$weight`.
- Added `craft\commerce\base\Purchasable::$width`.
- Added `craft\commerce\base\Purchasable::getInventoryItem()`.
- Added `craft\commerce\base\Purchasable::getInventoryLevels()`.
- Added `craft\commerce\base\Purchasable::getOnPromotion()`.
- Added `craft\commerce\base\Purchasable::getPrice()`.
- Added `craft\commerce\base\Purchasable::getPromotionalPrice()`.
- Added `craft\commerce\base\Purchasable::getStock()`
- Added `craft\commerce\base\Purchasable::getStore()`
- Added `craft\commerce\base\Purchasable::setPrice()`.
- Added `craft\commerce\base\Purchasable::setPromotionalPrice()`.
- Added `craft\commerce\base\StoreRecordTrait`.
- Added `craft\commerce\base\StoreTrait`.
- Added `craft\commerce\behaviors\StoreBehavior`.
- Added `craft\commerce\collections\InventoryMovementCollection`
- Added `craft\commerce\collections\UpdateInventoryLevelCollection`
- Added `craft\commerce\console\controllers\CatalogPricingController`.
- Added `craft\commerce\controllers\CatalogPricingController`.
- Added `craft\commerce\controllers\CatalogPricingRulesController`.
- Added `craft\commerce\controllers\InventoryLocationsController`
- Added `craft\commerce\controllers\InventoryLocationsStoresController`
- Added `craft\commerce\controllers\VariantsController`.
- Added `craft\commerce\db\Table::CATALOG_PRICING_RULES_USERS`.
- Added `craft\commerce\db\Table::CATALOG_PRICING_RULES`.
- Added `craft\commerce\db\Table::CATALOG_PRICING`.
- Added `craft\commerce\db\Table::INVENTORYITEMS`.
- Added `craft\commerce\db\Table::INVENTORYLOCATIONS_STORES`.
- Added `craft\commerce\db\Table::INVENTORYLOCATIONS`.
- Added `craft\commerce\db\Table::INVENTORYMOVEMENTS`.
- Added `craft\commerce\db\Table::PURCHASABLES_STORES`.
- Added `craft\commerce\db\Table::STORESETTINGS`.
- Added `craft\commerce\db\Table::STORES`.
- Added `craft\commerce\db\Table::TRANSFERS_INVENTORYITEMS`.
- Added `craft\commerce\db\Table::TRANSFERS`.
- Added `craft\commerce\elements\Product::getVariantManager()`.
- Added `craft\commerce\elements\Variant::getProductSlug()`.
- Added `craft\commerce\elements\Variant::getProductTypeHandle()`.
- Added `craft\commerce\elements\Variant::setProductSlug()`.
- Added `craft\commerce\elements\Variant::setProductTypeHandle()`.
- Added `craft\commerce\elements\VariantCollection`.
- Added `craft\commerce\elements\actions\SetDefaultVariant`.
- Added `craft\commerce\elements\conditions\customer\CatalogPricingCustomerCondition`.
- Added `craft\commerce\elements\conditions\orders\DiscountedItemSubtotalConditionRule`.
- Added `craft\commerce\elements\conditions\orders\ShippingAddressZoneConditionRule`.
- Added `craft\commerce\elements\conditions\orders\ShippingMethodOrderCondition`.
- Added `craft\commerce\elements\conditions\orders\ShippingRuleOrderCondition`.
- Added `craft\commerce\elements\conditions\orders\TotalWeightConditionRule`.
- Added `craft\commerce\elements\conditions\products\ProductVariantInventoryTrackedConditionRule`.
- Added `craft\commerce\elements\conditions\purchasables\CatalogPricingCondition`.
- Added `craft\commerce\elements\conditions\purchasables\CatalogPricingCustomerConditionRule`.
- Added `craft\commerce\elements\conditions\purchasables\CatalogPricingPurchasableConditionRule`.
- Added `craft\commerce\elements\conditions\purchasables\PurchasableConditionRule`.
- Added `craft\commerce\elements\db\OrderQuery::$totalWeight`.
- Added `craft\commerce\elements\db\OrderQuery::totalWeight()`.
- Added `craft\commerce\elements\traits\OrderValidatorsTrait::validateOrganizationTaxIdAsVatId()`.
- Added `craft\commerce\enums\InventoryTransactionType`.
- Added `craft\commerce\enums\InventoryUpdateQuantityType`.
- Added `craft\commerce\events\RegisterAvailableShippingMethodsEvent::getShippingMethods()`.
- Added `craft\commerce\events\RegisterAvailableShippingMethodsEvent::setShippingMethods()`.
- Added `craft\commerce\fieldlayoutelements\PurchasabaleAllowedQtyField`.
- Added `craft\commerce\fieldlayoutelements\PurchasabaleAvailableForPurchaseField`.
- Added `craft\commerce\fieldlayoutelements\PurchasabaleDimensionsField`.
- Added `craft\commerce\fieldlayoutelements\PurchasabaleFreeShippingField`.
- Added `craft\commerce\fieldlayoutelements\PurchasabalePriceField`.
- Added `craft\commerce\fieldlayoutelements\PurchasabalePromotableField`.
- Added `craft\commerce\fieldlayoutelements\PurchasabaleSkuField`.
- Added `craft\commerce\fieldlayoutelements\PurchasabaleStockField`.
- Added `craft\commerce\fieldlayoutelements\PurchasabaleWeightField`.
- Added `craft\commerce\helpers\Cp`.
- Added `craft\commerce\helpers\Currency::moneyInputHtml()`.
- Added `craft\commerce\helpers\Purchasable::catalogPricingRulesTableByPurchasableId()`.
- Added `craft\commerce\models\CatalogPricingRule`.
- Added `craft\commerce\models\Discount::$storeId`.
- Added `craft\commerce\models\InventoryItem`.
- Added `craft\commerce\models\InventoryLocation`.
- Added `craft\commerce\models\InventoryTransaction`.
- Added `craft\commerce\models\Level`.
- Added `craft\commerce\models\LineItem::getSnapshot()`.
- Added `craft\commerce\models\LineItem::setSnapshot()`.
- Added `craft\commerce\models\LineItems::getFulfilledTotalQuantity()`.
- Added `craft\commerce\models\PaymentSources::getStore()`.
- Added `craft\commerce\models\ProductType::$maxVariants`.
- Added `craft\commerce\models\PurchasableStore`.
- Added `craft\commerce\models\Store::getInventoryLocations()`.
- Added `craft\commerce\models\Store::getInventoryLocationsOptions()`.
- Added `craft\commerce\models\inventory\InventoryCommittedMovement`
- Added `craft\commerce\models\inventory\InventoryLocationDeactivatedMovement`.
- Added `craft\commerce\models\inventory\InventoryManualMovement`.
- Added `craft\commerce\models\inventory\UpdateInventoryLevel`.
- Added `craft\commerce\plugin\Services::getVat()`.
- Added `craft\commerce\records\CatalogPricingRulePurchasable`.
- Added `craft\commerce\records\CatalogPricingRuleUser`.
- Added `craft\commerce\records\CatalogPricingRule`.
- Added `craft\commerce\records\CatalogPricing`.
- Added `craft\commerce\records\InventoryItem`.
- Added `craft\commerce\records\InventoryLocation`.
- Added `craft\commerce\records\PurchasableStore`.
- Added `craft\commerce\services\CatalogPricingRules`.
- Added `craft\commerce\services\CatalogPricing`.
- Added `craft\commerce\services\Discounts::getAllDiscountsByStoreId()`.
- Added `craft\commerce\services\InventoryLocations`.
- Added `craft\commerce\services\Inventory`.
- Added `craft\commerce\services\OrderStatuses::getOrderStatusByUid()`.
- Added `craft\commerce\services\Purchasables::updateStoreStockCache()`
- Added `craft\commerce\services\Sales::canUseSales()`.
- Added `craft\commerce\services\ShippingCategories::clearCaches()`.
- Added `craft\commerce\services\Stores`.
- Added `craft\commerce\services\Vat`.
- Added `craft\commerce\web\assets\inventory\InventoryAsset`.
- Deprecated `craft\commerce\base\Purchasable::getOnSale()`. `getOnPromotion()` should be used instead.
- Deprecated `craft\commerce\base\Variant::hasUnlimitedStock()`. `craft\commerce\base\Purchasable::$inventoryTracked` should be used instead.
- Deprecated `craft\commerce\elements\Order::$totalSaleAmount`. `$totalPromotionalAmount` should be used instead.
- Deprecated `craft\commerce\elements\Variant::getProduct()`. `getOwner()` should be used instead.
- Deprecated `craft\commerce\elements\Variant::getProductId()`. `getOwnerId()` should be used instead.
- Deprecated `craft\commerce\elements\Variant::setProduct()`. `setOwner()` should be used instead.
- Deprecated `craft\commerce\elements\Variant::setProductId()`. `setOwnerId()` should be used instead.
- Deprecated `craft\commerce\elements\conditions\products\ProductVariantHasUnlimitedStockConditionRule`. `ProductVariantInventoryTrackedConditionRule` should be used instead.
- Deprecated `craft\commerce\models\Store::getCountries()`. `craft\commerce\models\Store::getSettings()->getCountries()` should be used instead.
- Deprecated `craft\commerce\models\Store::getMarketAddressCondition()`. `craft\commerce\models\Store::getSettings()->getMarketAddressCondition()` should be used instead.
- Deprecated `craft\commerce\models\Store::setCountries()`. `craft\commerce\models\Store::getSettings()->setCountries()` should be used instead.
- Removed `craft\commerce\base\PurchasableInterface::getId()`.
- Removed `craft\commerce\base\Variant::$unlimitedStock`. `craft\commerce\base\Purchasable::$inventoryTracked` can be used instead.
- Removed `craft\commerce\console\controllers\UpgradeController`.
- Removed `craft\commerce\controllers\LiteShippingController`.
- Removed `craft\commerce\controllers\LiteTaxController`.
- Removed `craft\commerce\controllers\ProductsController::actionDeleteProduct()`.
- Removed `craft\commerce\controllers\ProductsController::actionDuplicateProduct()`.
- Removed `craft\commerce\controllers\ProductsController::actionVariantIndex()`.
- Removed `craft\commerce\controllers\ProductsPreviewController`.
- Removed `craft\commerce\elements\Product::$availableForPurchase`. `craft\commerce\base\Purchasable::$availableForPurchase` can be used instead.
- Removed `craft\commerce\elements\Product::$promotable`. `craft\commerce\base\Purchasable::$promotable` can be used instead.
- Removed `craft\commerce\elements\Product::$shippingCategoryId`. `craft\commerce\base\Purchasable::$shippingCategoryId` can be used instead.
- Removed `craft\commerce\elements\Product::$taxCategoryId`. `craft\commerce\base\Purchasable::$taxCategoryId` can be used instead.
- Removed `craft\commerce\elements\Variant::$stock`. `craft\commerce\base\Purchasable::getStock()` can be used instead.
- Removed `craft\commerce\helpers\Product`.
- Removed `craft\commerce\helpers\VariantMatrix`.
- Removed `craft\commerce\helpers\VariantMatrix`.
- Removed `craft\commerce\models\Currency`.
- Removed `craft\commerce\models\Discount::$baseDiscountType`.
- Removed `craft\commerce\models\LiteShippingSettings`.
- Removed `craft\commerce\models\LiteTaxSettings`.
- Removed `craft\commerce\models\ProductType::$hasVariants`. `$maxVariants` can be used instead.
- Removed `craft\commerce\models\Settings::$allowCheckoutWithoutPayment`. `craft\commerce\models\Store::getAllowCheckoutWithoutPayment()` can be used instead.
- Removed `craft\commerce\models\Settings::$allowEmptyCartOnCheckout`. `craft\commerce\models\Store::getAllowEmptyCartOnCheckout()` can be used instead.
- Removed `craft\commerce\models\Settings::$allowPartialPaymentOnCheckout`. `craft\commerce\models\Store::getAllowPartialPaymentOnCheckout()` can be used instead.
- Removed `craft\commerce\models\Settings::$autoSetCartShippingMethodOption`. `craft\commerce\models\Store::getAutoSetCartShippingMethodOption()` can be used instead.
- Removed `craft\commerce\models\Settings::$autoSetNewCartAddresses`. `craft\commerce\models\Store::getAutoSetNewCartAddresses()` can be used instead.
- Removed `craft\commerce\models\Settings::$autoSetPaymentSource`. `craft\commerce\models\Store::getAutoSetPaymentSource()` can be used instead.
- Removed `craft\commerce\models\Settings::$emailSenderAddressPlaceholder`.
- Removed `craft\commerce\models\Settings::$emailSenderAddress`. `craft\commerce\models\Email::$senderAddress` can be used instead.
- Removed `craft\commerce\models\Settings::$emailSenderNamePlaceholder`.
- Removed `craft\commerce\models\Settings::$emailSenderName`. `craft\commerce\models\Email::$senderName` can be used instead.
- Removed `craft\commerce\models\Settings::$freeOrderPaymentStrategy`. `craft\commerce\models\Store::getFreeOrderPaymentStrategy()` can be used instead.
- Removed `craft\commerce\models\Settings::$minimumTotalPriceStrategy`. `craft\commerce\models\Store::getMinimumTotalPriceStrategy()` can be used instead.
- Removed `craft\commerce\models\Settings::$pdfPaperOrientation`. `craft\commerce\models\Pdf::$paperOrientation` can be used instead.
- Removed `craft\commerce\models\Settings::$pdfPaperSize`. `craft\commerce\models\Pdf::$paperSize` can be used instead.
- Removed `craft\commerce\models\Settings::$requireBillingAddressAtCheckout`. `craft\commerce\models\Store::getRequireBillingAddressAtCheckout()` can be used instead.
- Removed `craft\commerce\models\Settings::$requireShippingAddressAtCheckout`. `craft\commerce\models\Store::getRequireShippingAddressAtCheckout()` can be used instead.
- Removed `craft\commerce\models\Settings::$requireShippingMethodSelectionAtCheckout`. `craft\commerce\models\Store::getRequireShippingMethodSelectionAtCheckout()` can be used instead.
- Removed `craft\commerce\models\Settings::$useBillingAddressForTax`. `craft\commerce\models\Store::getUseBillingAddressForTax()` can be used instead.
- Removed `craft\commerce\models\Settings::$validateBusinessTaxIdasVatId`. `craft\commerce\models\Store::getValidateOrganizationTaxIdasVatId()` can be used instead.
- Removed `craft\commerce\models\Settings::FREE_ORDER_PAYMENT_STRATEGY_COMPLETE`. `craft\commerce\models\Store::FREE_ORDER_PAYMENT_STRATEGY_COMPLETE` can be used instead.
- Removed `craft\commerce\models\Settings::FREE_ORDER_PAYMENT_STRATEGY_PROCESS`. `craft\commerce\models\Store::FREE_ORDER_PAYMENT_STRATEGY_PROCESS` can be used instead.
- Removed `craft\commerce\models\Settings::MINIMUM_TOTAL_PRICE_STRATEGY_DEFAULT`. `craft\commerce\models\Store::MINIMUM_TOTAL_PRICE_STRATEGY_DEFAULT` can be used instead.
- Removed `craft\commerce\models\Settings::MINIMUM_TOTAL_PRICE_STRATEGY_SHIPPING`. `craft\commerce\models\Store::MINIMUM_TOTAL_PRICE_STRATEGY_SHIPPING` can be used instead.
- Removed `craft\commerce\models\Settings::MINIMUM_TOTAL_PRICE_STRATEGY_ZERO`. `craft\commerce\models\Store::MINIMUM_TOTAL_PRICE_STRATEGY_ZERO` can be used instead.
- Removed `craft\commerce\models\ShippingRule::$maxQty`.
- Removed `craft\commerce\models\ShippingRule::$maxTotal`.
- Removed `craft\commerce\models\ShippingRule::$maxWeight`.
- Removed `craft\commerce\models\ShippingRule::$minMaxTotalType`.
- Removed `craft\commerce\models\ShippingRule::$minQty`.
- Removed `craft\commerce\models\ShippingRule::$minTotal`.
- Removed `craft\commerce\models\ShippingRule::$minWeight`.
- Removed `craft\commerce\models\ShippingRule::$shippingZoneId`.
- Removed `craft\commerce\models\ShippingRule::getShippingZone()`.
- Removed `craft\commerce\records\Discount::BASE_DISCOUNT_TYPE_PERCENT_ITEMS_DISCOUNTED`.
- Removed `craft\commerce\records\Discount::BASE_DISCOUNT_TYPE_PERCENT_ITEMS`.
- Removed `craft\commerce\records\Discount::BASE_DISCOUNT_TYPE_PERCENT_TOTAL_DISCOUNTED`.
- Removed `craft\commerce\records\Discount::BASE_DISCOUNT_TYPE_PERCENT_TOTAL`.
- Removed `craft\commerce\records\Discount::BASE_DISCOUNT_TYPE_VALUE`.
- Removed `craft\commerce\records\ShippingRule::TYPE_MIN_MAX_TOTAL_SALEPRICE_WITH_DISCOUNTS`.
- Removed `craft\commerce\records\ShippingRule::TYPE_MIN_MAX_TOTAL_SALEPRICE`.
- Removed `craft\commerce\records\ShippingRule::getShippingZone()`.
- Removed `craft\commerce\services\Customers::addEditUserCommerceTab()`.
- Removed `craft\commerce\services\Customers::addEditUserCommerceTabContent()`.
- Removed `craft\commerce\services\PaymentSources::getAllGatewayPaymentSourcesByUserId()`.
- Removed `craft\commerce\services\PaymentSources::getAllPaymentSourcesByUserId()`.
- Removed `craft\commerce\services\TaxRates::getTaxRatesForZone()`.
- Removed `craft\commerce\validators\StoreCountryValidator`.
- Removed `craft\commerce\widgets\Orders::$orderStatusId`. `$orderStatuses` can be used instead.
- `craft\commerce\base\PurchasableInterface` now extends `craft\base\ElementInterface`.
- `craft\commerce\elements\Product::getVariants()` now returns a collection.
- `craft\commerce\elements\Variant` now implements `craft\base\NestedElementTrait`.
- `craft\commerce\elements\db\PurchasableQuery` is now abstract.
- `craft\commerce\services\Discounts::getAllDiscounts()` now returns a collection.
- `craft\commerce\services\Gateways::getAllCustomerEnabledGateways()` now returns a collection.
- `craft\commerce\services\Gateways::getAllGateways()` now returns a collection.
- `craft\commerce\services\PaymentSources::getAllGatewayPaymentSourcesByCustomerId()` now returns a collection.
- `craft\commerce\services\PaymentSources::getAllPaymentSourcesByCustomerId()` now returns a collection.
- `craft\commerce\services\PaymentSources::getAllPaymentSourcesByGatewayId()` now returns a collection.
- `craft\commerce\services\ShippingCategories::getAllShippingCategories()` now returns a collection.
- `craft\commerce\services\ShippingMethods::getAllShippingMethods()` now returns a collection.
- `craft\commerce\services\ShippingRules::getAllShippingRules()` now returns a collection.
- `craft\commerce\services\ShippingRules::getAllShippingRulesByShippingMethodId()` now returns a collection.
- `craft\commerce\services\TaxRates::getAllTaxRates()` now returns a collection.
- `craft\commerce\services\TaxRates::getTaxRatesByTaxZoneId()` now returns a collection.
- `craft\commerce\services\TaxZones::getAllTaxZones()` now returns a collection.
- Renamed `craft\commerce\base\Purchasable::tableAttributeHtml()` to `attributeHtml()`.
- Renamed `craft\commerce\controllers\BaseStoreSettingsController` to `BaseStoreManagementController`.
- Renamed `craft\commerce\controllers\StoreSettingsController` to `StoreManagementController`.
- Renamed `craft\commerce\elements\Subscription::tableAttributeHtml()` to `attributeHtml()`.
- Renamed `craft\commerce\elements\Variant::tableAttributeHtml()` to `attributeHtml()`.
- Renamed `craft\commerce\elements\traits\OrderElementTrait::tableAttributeHtml()` to `attributeHtml()`.

### System
- Craft Commerce now requires Craft CMS 5.1 or later.
- Craft Commerce now strictly requires Craft CMS Pro edition.

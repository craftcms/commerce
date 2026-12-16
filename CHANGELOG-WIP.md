# Release Notes for Craft Commerce 5.8 (WIP)

### Store Management

- Added the “Line Item SKU” order condition rule. ([#4486](https://github.com/craftcms/commerce/pull/4486))
- Fixed a bug where concurrent inventory updates could leave stock levels incorrect. ([#4500](https://github.com/craftcms/commerce/pull/4500))
- Fixed a bug where catalog pricing rules’ “Purchasable Categories” conditions lost entries and disabled categories when saved. ([#4510](https://github.com/craftcms/commerce/pull/4510))

### Administration

- Added the “View other users’ drafts”, “Save other users’ drafts”, and “Delete other users’ drafts” product type permissions. ([#4501](https://github.com/craftcms/commerce/pull/4501))

### Development

- GraphQL requests authenticated with OAuth access tokens can now query and mutate Commerce data that the authenticated user has access to. ([craftcms/cms#20147](https://github.com/craftcms/cms/pull/20147))
- Users can query their own orders via authenticated GraphQL requests. Users with the “Manage orders” permission can query all orders.
- Users can query live products and variants via authenticated GraphQL requests, at their own catalog prices. Disabled products, drafts, and revisions still require permission to view the product type.
- Added the `productTypes` and `productType` GraphQL queries, and a `productType` field to products’ GraphQL data, enabled via the new “Query for product types” schema component.
- Added the `stores` and `store` GraphQL queries, enabled via the new “Query for stores” schema component.
- Added the `orderStatuses` and `orderStatus` GraphQL queries, enabled via the new “Query for order statuses” schema component.
- Added the `orders`, `order`, and `orderCount` GraphQL queries, enabled via new per-store “Query for orders” schema components.
- Added the `donation` GraphQL query and the `save_Donation` mutation, enabled via new “Donations” schema components.
- Added the `transfers`, `transfer`, and `transferCount` GraphQL queries, and the `save_Transfer` and `deleteTransfer` mutations, enabled via new “Inventory Transfers” schema components. Draft transfers can be marked as pending via `save_Transfer`.
- Added the `save_<productType>_Product`, `save_<productType>_Variant`, `deleteProduct`, and `deleteVariant` GraphQL mutations, enabled via new per-product-type “Edit products” schema components. Product save mutations accept `sortOrder` and `variants` arguments for creating, updating, reordering, and removing the product’s variants, which work like Matrix fields’ `sortOrder` and `entries` mutation arguments.
- Added the `save_<productType>_ProductDraft`, `createProductDraft`, and `publishProductDraft` GraphQL mutations, which work like their entry counterparts.
- Products’ GraphQL data now includes `drafts`, `draftCreator`, `revisions`, `revisionCreator`, `currentRevision`, and other draft and revision fields, when drafts or revisions can be queried.
- Added the `save_Order` and `deleteOrder` GraphQL mutations, enabled via new per-store “Edit orders” schema components. Orders’ line items, addresses, customers, and custom fields can be set, and orders can be marked as complete.
- Added a storefront cart GraphQL API, enabled via new per-store “Carts” schema components meant for the public schema. It adds the `cart` and `currentCart` queries, a `Cart` type, and the `cartCreate`, `cartLinesAdd`, `cartLinesUpdate`, `cartLinesRemove`, `cartCouponCodeUpdate`, `cartEmailUpdate`, `cartAddressesUpdate`, `cartNoticesClear`, `cartShippingMethodUpdate`, `cartGatewayUpdate`, and `cartFieldsUpdate` mutations, which return the cart along with any `userErrors`. Guest carts can be used by anyone with their number; carts that belong to a customer with an account can only be used by that customer.
- Added the `commerce/storefront/graphql` action, which runs the storefront cart API as the current session’s user and cart, for front ends that don’t use OAuth. Signed-in customers can also manage their address book there with Craft’s `save_Address` and `deleteAddress` mutations.
- The storefront cart API now uses the session’s cart on Craft’s `graphql/api` action, for front ends whose domains are listed in the `statefulDomains` config setting. ([craftcms/cms#21627](https://github.com/craftcms/cms/pull/21627))

### Extensibility

- Added `craft\commerce\elements\Donation::canSave()`.
- Added `craft\commerce\elements\Donation::GQL_TYPE_NAME`.
- Added `craft\commerce\elements\Order::GQL_TYPE_NAME`.
- Added `craft\commerce\elements\Transfer::GQL_TYPE_NAME`.
- Added `craft\commerce\gql\arguments\elements\Donation`.
- Added `craft\commerce\gql\arguments\elements\Order`.
- Added `craft\commerce\gql\arguments\elements\Transfer`.
- Added `craft\commerce\gql\arguments\mutations\Product`.
- Added `craft\commerce\gql\arguments\mutations\Variant`.
- Added `craft\commerce\gql\interfaces\elements\Donation`.
- Added `craft\commerce\gql\interfaces\elements\Order`.
- Added `craft\commerce\gql\interfaces\elements\Transfer`.
- Added `craft\commerce\controllers\StorefrontController`.
- Added `craft\commerce\gql\mutations\Cart`.
- Added `craft\commerce\gql\mutations\Donation`.
- Added `craft\commerce\gql\mutations\Order`.
- Added `craft\commerce\gql\mutations\Product`.
- Added `craft\commerce\gql\mutations\Transfer`.
- Added `craft\commerce\gql\queries\Cart`.
- Added `craft\commerce\gql\queries\Donation`.
- Added `craft\commerce\gql\queries\Order`.
- Added `craft\commerce\gql\queries\Settings`.
- Added `craft\commerce\gql\queries\Transfer`.
- Added `craft\commerce\gql\resolvers\elements\Donation`.
- Added `craft\commerce\gql\resolvers\elements\Order`.
- Added `craft\commerce\gql\resolvers\elements\Transfer`.
- Added `craft\commerce\gql\resolvers\mutations\Cart`.
- Added `craft\commerce\gql\resolvers\mutations\Donation`.
- Added `craft\commerce\gql\resolvers\mutations\Order`.
- Added `craft\commerce\gql\resolvers\mutations\Product`.
- Added `craft\commerce\gql\resolvers\mutations\Transfer`.
- Added `craft\commerce\gql\resolvers\mutations\Variant`.
- Added `craft\commerce\gql\types\Cart`.
- Added `craft\commerce\gql\types\CartPayload`.
- Added `craft\commerce\gql\types\elements\Donation`.
- Added `craft\commerce\gql\types\elements\Order`.
- Added `craft\commerce\gql\types\elements\Transfer`.
- Added `craft\commerce\gql\types\generators\DonationType`.
- Added `craft\commerce\gql\types\generators\OrderType`.
- Added `craft\commerce\gql\types\generators\ProductType::generateType()`.
- Added `craft\commerce\gql\types\generators\TransferType`.
- Added `craft\commerce\gql\types\generators\VariantType::generateType()`.
- Added `craft\commerce\gql\types\input\Address`.
- Added `craft\commerce\gql\types\input\CartLine`.
- Added `craft\commerce\gql\types\input\LineItem`.
- Added `craft\commerce\gql\types\input\TransferDetail`.
- Added `craft\commerce\gql\types\LineItem`.
- Added `craft\commerce\gql\types\OrderStatus`.
- Added `craft\commerce\gql\types\ProductType`.
- Added `craft\commerce\gql\types\Store`.
- Added `craft\commerce\gql\types\TransferDetail`.
- Added `craft\commerce\helpers\Gql::canQueryOrders()`.
- Added `craft\commerce\helpers\Gql::storefrontSchema()`.
- Added `craft\commerce\helpers\Gql::getQueryableProductTypeIds()`.
- Added `craft\commerce\services\Transfers::eagerLoadDetailsForTransfers()`.
- Added `craft\commerce\elements\conditions\orders\LineItemSkuConditionRule`. ([#4486](https://github.com/craftcms/commerce/pull/4486))
- Added `craft\commerce\elements\db\OrderQuery::lineItemSku()`. ([#4486](https://github.com/craftcms/commerce/pull/4486))

### Deprecated

- Deprecated the `commerce/storefront/graphql` action. Craft’s `graphql/api` action with the `statefulDomains` config setting should be used instead. ([craftcms/cms#21627](https://github.com/craftcms/cms/pull/21627))
- Deprecated `craft\commerce\controllers\StorefrontController`.
- Deprecated `craft\commerce\helpers\Gql::storefrontSchema()`.

### System

- `productType` is now a reserved product field handle.
- `lineItems`, `orderStatus`, and `store` are now reserved order field handles.
- Craft Commerce now requires Craft CMS 5.13.0 or later.
- Added Arabic, Croatian, Czech, Danish, Greek, Hebrew, Hungarian, Icelandic, Indonesian, Korean, Kyrgyz, Norwegian Nynorsk, Persian, Polish, Russian, Simplified Chinese, Spanish, Swedish, Swiss German, Thai, Turkish, Ukrainian, and Welsh translations.

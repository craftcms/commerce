<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\helpers;

use craft\behaviors\DraftBehavior;
use craft\commerce\db\Table;
use craft\commerce\elements\Product;
use craft\commerce\gql\resolvers\mutations\Cart as CartResolver;
use craft\commerce\models\ProductType;
use craft\commerce\Plugin;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\Gql as GqlHelper;
use craft\helpers\StringHelper;
use craft\models\GqlSchema;
use yii\base\InvalidConfigException;

/**
 * Class Commerce Gql
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0
 */
class Gql extends GqlHelper
{
    /**
     * Return true if active schema can query products.
     */
    public static function canQueryProducts(): bool
    {
        $allowedEntities = self::extractAllowedEntitiesFromSchema();
        return isset($allowedEntities['productTypes']);
    }

    /**
     * Returns the IDs of the product types a product or variant query can include.
     *
     * Those are the schema’s product types. Every signed-in user can read their live products, but other products,
     * such as disabled ones, drafts and revisions, are limited to the product types the user can view.
     *
     * @param bool $liveOnly Whether the query only includes live, published products
     * @return int[]
     * @since 5.8.0
     */
    public static function getQueryableProductTypeIds(bool $liveOnly): array
    {
        $uids = self::extractAllowedEntitiesFromSchema()['productTypes'] ?? [];
        $ids = Db::idsByUids(Table::PRODUCTTYPES, $uids);

        $user = static::getSchemaUser();
        if ($user && !$liveOnly) {
            $ids = array_filter($ids, fn(string $uid) => $user->can("commerce-viewProductType:$uid"), ARRAY_FILTER_USE_KEY);
        }

        return array_values($ids);
    }

    /**
     * Whether the schema user can access a product's draft data.
     * Saved drafts are shared, but provisional drafts belong to their creator.
     *
     * @since 5.8.0
     */
    public static function canAccessProductDraft(Product $product): bool
    {
        /** @var Product|DraftBehavior $product */
        $user = static::getSchemaUser();
        return !$user || !$product->isProvisionalDraft || $product->creatorId === $user->id;
    }

    /**
     * Return true if active schema can query orders.
     *
     * @since 5.8.0
     */
    public static function canQueryOrders(): bool
    {
        $allowedEntities = self::extractAllowedEntitiesFromSchema();
        return isset($allowedEntities['orders']);
    }

    /**
     * @param GqlSchema|null $schema
     * @return array|ProductType[]
     * @throws InvalidConfigException
     * @since 5.5.0
     */
    public static function getSchemaContainedProductTypes(?GqlSchema $schema = null): array
    {
        return array_filter(
            Plugin::getInstance()->getProductTypes()->getAllProductTypes(),
            fn(ProductType $productType) => static::isSchemaAwareOf("productTypes.$productType->uid", $schema),
        );
    }

    /**
     * Returns the schema the storefront cart API runs with on the session endpoint (`commerce/storefront/graphql`).
     *
     * It has every store’s cart scopes. Signed-in customers can also manage their own address book with Craft’s
     * `save_Address` and `deleteAddress` mutations, as they can with an OAuth token.
     *
     * @param User|null $user The session’s user
     * @return GqlSchema
     * @since 5.8.0
     * @deprecated in 5.8.0. Craft’s `graphql/api` action runs session requests from the domains in the
     * `statefulDomains` config setting.
     */
    public static function storefrontSchema(?User $user): GqlSchema
    {
        $scope = [CartResolver::SESSION_SCOPE];
        foreach (Plugin::getInstance()->getStores()->getAllStores() as $store) {
            $scope[] = "carts.$store->uid:read";
            $scope[] = "carts.$store->uid:save";
        }

        if ($user) {
            $scope[] = 'addresses.all:save';
            $scope[] = 'addresses.all:delete';
        }

        return new GqlSchema([
            'name' => 'Commerce Storefront',
            'uid' => StringHelper::UUID(),
            'scope' => $scope,
            'user' => $user,
        ]);
    }
}

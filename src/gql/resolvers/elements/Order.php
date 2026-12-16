<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\gql\resolvers\elements;

use craft\commerce\db\Table;
use craft\commerce\elements\Order as OrderElement;
use craft\commerce\helpers\Gql as GqlHelper;
use craft\commerce\Plugin;
use craft\elements\db\ElementQuery;
use craft\elements\ElementCollection;
use craft\gql\base\ElementResolver;
use craft\helpers\Db;
use GraphQL\Type\Definition\ResolveInfo;
use yii\base\UnknownMethodException;

/**
 * Class Order
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.8.0
 */
class Order extends ElementResolver
{
    /**
     * @inheritdoc
     */
    public static function resolve(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): mixed
    {
        $orders = parent::resolve($source, $arguments, $context, $resolveInfo);

        // Load the selected customers and addresses for every order at once instead of one query per order
        if (is_array($orders) && $orders) {
            $selection = $resolveInfo->getFieldSelection();
            if (isset($selection['email'])) {
                $orders = Plugin::getInstance()->getCustomers()->eagerLoadCustomerForOrders($orders);
            }
            if (isset($selection['billingAddress']) || isset($selection['shippingAddress'])) {
                $orders = Plugin::getInstance()->getOrders()->eagerLoadAddressesForOrders($orders);
            }
        }

        return $orders;
    }

    /**
     * @inheritdoc
     */
    public static function prepareQuery(mixed $source, array $arguments, ?string $fieldName = null): mixed
    {
        // If this is the beginning of a resolver chain, start fresh
        if ($source === null) {
            // Eager-load line items to avoid a query per order
            $query = OrderElement::find()->withLineItems();
        // If not, get the prepared element query
        } else {
            $query = $source->$fieldName;
        }

        // If it's preloaded, it's preloaded.
        if (!$query instanceof ElementQuery) {
            return $query;
        }

        foreach ($arguments as $key => $value) {
            try {
                $query->$key($value);
            } catch (UnknownMethodException $e) {
                if ($value !== null) {
                    throw $e;
                }
            }
        }

        if (!GqlHelper::canQueryOrders()) {
            return ElementCollection::empty();
        }

        $pairs = GqlHelper::extractAllowedEntitiesFromSchema();
        $query->andWhere(['commerce_orders.storeId' => array_values(Db::idsByUids(Table::STORES, $pairs['orders']))]);

        // Limit authenticated queries to the user’s own orders, unless they can manage orders
        $user = GqlHelper::getSchemaUser();
        if ($user && !$user->can('commerce-manageOrders')) {
            $query->andWhere(['commerce_orders.customerId' => $user->id]);
        }

        return $query;
    }
}

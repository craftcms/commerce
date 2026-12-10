<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\gql\types;

use Craft;
use craft\commerce\base\GatewayInterface;
use craft\commerce\elements\Order;
use craft\commerce\models\OrderAdjustment;
use craft\commerce\models\OrderNotice;
use craft\commerce\models\ShippingMethodOption;
use craft\commerce\Plugin;
use craft\errors\GqlException;
use craft\gql\base\ObjectType;
use craft\gql\base\SingularTypeInterface;
use craft\gql\GqlEntityRegistry;
use craft\gql\interfaces\elements\Address;
use craft\gql\types\DateTime;
use GraphQL\Type\Definition\ObjectType as GqlObjectType;
use GraphQL\Type\Definition\Type;

/**
 * The storefront’s view of an incomplete order.
 *
 * Unlike the `Order` element type, it only has what a customer may see about their own cart.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.8.0
 */
class Cart extends ObjectType implements SingularTypeInterface
{
    /**
     * @inheritdoc
     */
    public static function getName(): string
    {
        return 'Cart';
    }

    /**
     * @inheritdoc
     */
    public static function getType(): Type
    {
        return GqlEntityRegistry::getOrCreate(self::getName(), fn() => new self([
            'name' => self::getName(),
            'fields' => self::class . '::getFieldDefinitions',
            'description' => 'A customer’s cart.',
        ]));
    }

    /**
     * Returns the type’s field definitions, including the order field layout’s custom fields.
     *
     * @return array
     */
    public static function getFieldDefinitions(): array
    {
        $money = fn(string $description) => ['type' => Type::nonNull(Type::float()), 'description' => $description];

        $fields = [
            'number' => ['type' => Type::nonNull(Type::string()), 'description' => 'The cart number, which identifies the cart in other cart operations.'],
            'email' => ['type' => Type::string(), 'description' => 'The customer’s email address.'],
            'storeId' => ['type' => Type::nonNull(Type::int()), 'description' => 'The ID of the store the cart belongs to.'],
            'currency' => ['type' => Type::nonNull(Type::string()), 'description' => 'The store’s currency.'],
            'paymentCurrency' => ['type' => Type::string(), 'description' => 'The currency the cart will be paid in.'],
            'couponCode' => ['type' => Type::string(), 'description' => 'The applied coupon code.'],
            'shippingMethodHandle' => ['type' => Type::string(), 'description' => 'The handle of the selected shipping method.'],
            'gatewayId' => ['type' => Type::int(), 'description' => 'The ID of the selected payment gateway.'],
            'isEmpty' => [
                'type' => Type::nonNull(Type::boolean()),
                'description' => 'Whether the cart has no line items.',
                'resolve' => fn(Order $cart) => $cart->getIsEmpty(),
            ],
            'requiresShipping' => [
                'type' => Type::nonNull(Type::boolean()),
                'description' => 'Whether any line item needs to be shipped.',
                'resolve' => fn(Order $cart) => $cart->hasShippableItems(),
            ],
            'totalQty' => ['type' => Type::nonNull(Type::int()), 'description' => 'The total quantity of items.'],
            'totalWeight' => ['type' => Type::nonNull(Type::float()), 'description' => 'The total weight of items.'],
            'itemSubtotal' => $money('The total of the line items’ subtotals.'),
            'itemTotal' => $money('The total of the line items’ totals.'),
            'totalDiscount' => $money('The total discount.'),
            'totalShippingCost' => $money('The total shipping cost.'),
            'totalTax' => $money('The total tax added to the price.'),
            'totalTaxIncluded' => $money('The total tax included in the price.'),
            'total' => $money('The cart total.'),
            'totalPrice' => $money('The cart total, rounded to the currency.'),
            'outstandingBalance' => $money('The amount still to be paid.'),
            'lineItems' => [
                'type' => Type::nonNull(Type::listOf(Type::nonNull(LineItem::getType()))),
                'description' => 'The cart’s line items.',
                'resolve' => fn(Order $cart) => $cart->getLineItems(),
            ],
            'adjustments' => [
                'type' => Type::nonNull(Type::listOf(Type::nonNull(self::adjustmentType()))),
                'description' => 'The discounts, shipping costs and taxes applied to the cart.',
                'resolve' => fn(Order $cart) => $cart->getAdjustments(),
            ],
            'shippingAddress' => [
                'type' => Address::getType(),
                'description' => 'The shipping address.',
                'resolve' => fn(Order $cart) => $cart->getShippingAddress(),
            ],
            'billingAddress' => [
                'type' => Address::getType(),
                'description' => 'The billing address.',
                'resolve' => fn(Order $cart) => $cart->getBillingAddress(),
            ],
            'estimatedShippingAddress' => [
                'type' => Address::getType(),
                'description' => 'The partial address shipping and tax are estimated with, until the cart has a shipping address.',
                'resolve' => fn(Order $cart) => $cart->getEstimatedShippingAddress(),
            ],
            'availableShippingMethods' => [
                'type' => Type::nonNull(Type::listOf(Type::nonNull(self::shippingMethodType()))),
                'description' => 'The shipping methods that can be used for the cart.',
                'resolve' => fn(Order $cart) => array_values(array_filter(
                    $cart->getAvailableShippingMethodOptions(),
                    fn(ShippingMethodOption $option) => $option->matchesOrder,
                )),
            ],
            'availableGateways' => [
                'type' => Type::nonNull(Type::listOf(Type::nonNull(self::gatewayType()))),
                'description' => 'The payment gateways that can be used for the cart.',
                'resolve' => fn(Order $cart) => Plugin::getInstance()->getGateways()->getAllCustomerEnabledGatewaysAndAvailableForUseWithOrder($cart)->values()->all(),
            ],
            'notices' => [
                'type' => Type::nonNull(Type::listOf(Type::nonNull(self::noticeType()))),
                'description' => 'Notices about changes Commerce made to the cart, such as a removed coupon or an adjusted quantity.',
                'resolve' => fn(Order $cart) => $cart->getNotices(),
            ],
            'dateUpdated' => ['type' => DateTime::getType(), 'description' => 'When the cart was last updated.'],
        ];

        return Craft::$app->getGql()->prepareFieldDefinitions(array_merge($fields, self::customFields()), self::getName());
    }

    /**
     * Returns the order field layout’s custom fields that the active schema includes.
     */
    private static function customFields(): array
    {
        try {
            $schema = Craft::$app->getGql()->getActiveSchema();
        } catch (GqlException) {
            return [];
        }

        $fields = [];
        foreach (Craft::$app->getFields()->getLayoutByType(Order::class)->getCustomFields() as $field) {
            if ($field->includeInGqlSchema($schema)) {
                $fields[$field->handle] = $field->getContentGqlType();
            }
        }

        return $fields;
    }

    private static function adjustmentType(): Type
    {
        return GqlEntityRegistry::getOrCreate('CartAdjustment', fn() => new GqlObjectType([
            'name' => 'CartAdjustment',
            'fields' => [
                'type' => Type::nonNull(Type::string()),
                'name' => Type::string(),
                'description' => Type::string(),
                'amount' => Type::nonNull(Type::float()),
                'included' => Type::nonNull(Type::boolean()),
                'lineItemId' => ['type' => Type::int(), 'resolve' => fn(OrderAdjustment $adjustment) => $adjustment->getLineItem()?->id],
            ],
        ]));
    }

    private static function shippingMethodType(): Type
    {
        return GqlEntityRegistry::getOrCreate('CartShippingMethod', fn() => new GqlObjectType([
            'name' => 'CartShippingMethod',
            'fields' => [
                'handle' => ['type' => Type::nonNull(Type::string()), 'resolve' => fn(ShippingMethodOption $option) => $option->getHandle()],
                'name' => ['type' => Type::nonNull(Type::string()), 'resolve' => fn(ShippingMethodOption $option) => $option->getName()],
                'price' => Type::nonNull(Type::float()),
            ],
        ]));
    }

    private static function gatewayType(): Type
    {
        return GqlEntityRegistry::getOrCreate('CartGateway', fn() => new GqlObjectType([
            'name' => 'CartGateway',
            'fields' => [
                'id' => ['type' => Type::nonNull(Type::int()), 'resolve' => fn(GatewayInterface $gateway) => $gateway->id],
                'handle' => ['type' => Type::nonNull(Type::string()), 'resolve' => fn(GatewayInterface $gateway) => $gateway->handle],
                'name' => ['type' => Type::nonNull(Type::string()), 'resolve' => fn(GatewayInterface $gateway) => $gateway->name],
            ],
        ]));
    }

    private static function noticeType(): Type
    {
        return GqlEntityRegistry::getOrCreate('CartNotice', fn() => new GqlObjectType([
            'name' => 'CartNotice',
            'fields' => [
                'type' => ['type' => Type::nonNull(Type::string()), 'resolve' => fn(OrderNotice $notice) => $notice->type],
                'attribute' => ['type' => Type::nonNull(Type::string()), 'resolve' => fn(OrderNotice $notice) => $notice->attribute],
                'message' => ['type' => Type::nonNull(Type::string()), 'resolve' => fn(OrderNotice $notice) => $notice->message],
            ],
        ]));
    }
}

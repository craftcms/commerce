<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\gql\mutations;

use Craft;
use craft\commerce\elements\Order;
use craft\commerce\gql\resolvers\mutations\Cart as CartResolver;
use craft\commerce\gql\types\CartPayload;
use craft\commerce\gql\types\input\Address;
use craft\commerce\gql\types\input\CartLine;
use craft\commerce\helpers\Gql as GqlHelper;
use craft\gql\base\ElementMutationResolver;
use craft\gql\base\Mutation;
use GraphQL\Type\Definition\Type;

/**
 * The storefront’s cart mutations.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.8.0
 */
class Cart extends Mutation
{
    /**
     * @inheritdoc
     */
    public static function getMutations(): array
    {
        if (empty(GqlHelper::extractAllowedEntitiesFromSchema('save')['carts'])) {
            return [];
        }

        /** @var CartResolver $resolver */
        $resolver = Craft::createObject(CartResolver::class);
        static::prepareResolver($resolver, Craft::$app->getFields()->getLayoutByType(Order::class)->getCustomFields());

        $number = [
            'number' => [
                'type' => Type::string(),
                'description' => 'The cart number. On the session endpoint, leave it out to use the session’s cart.',
            ],
        ];

        $mutations = [
            'cartCreate' => [
                'description' => 'Creates a cart. Signed-in customers become its customer.',
                'args' => [
                    'storeId' => ['type' => Type::int(), 'description' => 'The store. Defaults to the current site’s store.'],
                    'email' => ['type' => Type::string(), 'description' => 'A guest customer’s email address.'],
                    'lines' => Type::listOf(Type::nonNull(CartLine::getType())),
                ],
            ],
            'cartLinesAdd' => [
                'description' => 'Adds purchasables to the cart. A purchasable with the same options is added to its existing line.',
                'args' => $number + ['lines' => Type::nonNull(Type::listOf(Type::nonNull(CartLine::getType())))],
            ],
            'cartLinesUpdate' => [
                'description' => 'Updates line items’ quantities, options and notes. A quantity of 0 removes the line item.',
                'args' => $number + ['lines' => Type::nonNull(Type::listOf(Type::nonNull(CartLine::getUpdateType())))],
            ],
            'cartLinesRemove' => [
                'description' => 'Removes line items from the cart.',
                'args' => $number + ['lineItemIds' => Type::nonNull(Type::listOf(Type::nonNull(Type::int())))],
            ],
            'cartCouponCodeUpdate' => [
                'description' => 'Applies a coupon code to the cart. Null or an empty string removes it.',
                'args' => $number + ['couponCode' => Type::string()],
            ],
            'cartEmailUpdate' => [
                'description' => 'Sets a guest customer’s email address. Signed-in customers’ carts use their account’s.',
                'args' => $number + ['email' => Type::nonNull(Type::string())],
            ],
            'cartAddressesUpdate' => [
                'description' => 'Sets the cart’s addresses. Null clears an address; arguments that are left out leave it alone.',
                'args' => $number + [
                    'shippingAddress' => Address::getType(),
                    'billingAddress' => Address::getType(),
                    'shippingAddressId' => ['type' => Type::int(), 'description' => 'The ID of an address in the signed-in customer’s address book.'],
                    'billingAddressId' => ['type' => Type::int(), 'description' => 'The ID of an address in the signed-in customer’s address book.'],
                    'billingSameAsShipping' => Type::boolean(),
                    'shippingSameAsBilling' => Type::boolean(),
                    'estimatedShippingAddress' => [
                        'type' => Address::getType(),
                        'description' => 'A partial address, such as a country and postal code, to estimate shipping and tax with before the customer gives a full address.',
                    ],
                ],
            ],
            'cartNoticesClear' => [
                'description' => 'Clears the notices Commerce added to the cart, such as a removed coupon.',
                'args' => $number,
            ],
            'cartShippingMethodUpdate' => [
                'description' => 'Selects one of the cart’s available shipping methods.',
                'args' => $number + ['shippingMethodHandle' => Type::nonNull(Type::string())],
            ],
            'cartGatewayUpdate' => [
                'description' => 'Selects one of the cart’s available payment gateways.',
                'args' => $number + ['gatewayId' => Type::nonNull(Type::int())],
            ],
            'cartFieldsUpdate' => [
                'description' => 'Sets the cart’s custom field values.',
                'args' => $number + $resolver->getResolutionData(ElementMutationResolver::CONTENT_FIELD_KEY),
            ],
        ];

        foreach ($mutations as $name => &$mutation) {
            $mutation += [
                'name' => $name,
                'type' => Type::nonNull(CartPayload::getType()),
                'resolve' => [$resolver, $name],
            ];
        }

        return $mutations;
    }
}

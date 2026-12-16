<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\gql\types;

use craft\gql\GqlEntityRegistry;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;

/**
 * The result of a cart mutation: the cart, and anything the customer needs to fix.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.8.0
 */
class CartPayload
{
    /**
     * @return Type
     */
    public static function getType(): Type
    {
        return GqlEntityRegistry::getOrCreate('CartPayload', fn() => new ObjectType([
            'name' => 'CartPayload',
            'description' => 'The result of a cart mutation. When `userErrors` isn’t empty, nothing was changed and `cart` is the cart as it was.',
            'fields' => [
                'cart' => [
                    'type' => Cart::getType(),
                    'description' => 'The cart.',
                ],
                'userErrors' => [
                    'type' => Type::nonNull(Type::listOf(Type::nonNull(self::userErrorType()))),
                    'description' => 'Problems with the submitted values, such as an invalid quantity or an unavailable shipping method.',
                ],
            ],
        ]));
    }

    private static function userErrorType(): Type
    {
        return GqlEntityRegistry::getOrCreate('CartUserError', fn() => new ObjectType([
            'name' => 'CartUserError',
            'fields' => [
                'field' => [
                    'type' => Type::string(),
                    'description' => 'The attribute the error is about, such as `lineItems.0.qty` or `email`.',
                ],
                'message' => Type::nonNull(Type::string()),
            ],
        ]));
    }
}

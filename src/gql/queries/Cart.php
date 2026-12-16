<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\gql\queries;

use craft\commerce\gql\resolvers\mutations\Cart as CartResolver;
use craft\commerce\gql\types\Cart as CartType;
use craft\commerce\helpers\Gql as GqlHelper;
use craft\gql\base\Query;
use GraphQL\Type\Definition\Type;

/**
 * Class Cart
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.8.0
 */
class Cart extends Query
{
    /**
     * @inheritdoc
     */
    public static function getQueries(bool $checkToken = true): array
    {
        if ($checkToken && empty(GqlHelper::extractAllowedEntitiesFromSchema()['carts'])) {
            return [];
        }

        return [
            'cart' => [
                'type' => CartType::getType(),
                'args' => [
                    'number' => Type::nonNull(Type::string()),
                ],
                'resolve' => [CartResolver::class, 'resolveCart'],
                'description' => 'Returns an incomplete cart by its number, if the requester can use it.',
            ],
            'currentCart' => [
                'type' => CartType::getType(),
                'args' => [
                    'storeId' => [
                        'type' => Type::int(),
                        'description' => 'Only return a cart from this store.',
                    ],
                ],
                'resolve' => [CartResolver::class, 'resolveCurrentCart'],
                'description' => 'Returns the session’s cart, or the signed-in customer’s most recently updated cart.',
            ],
        ];
    }
}

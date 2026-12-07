<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\gql\types\input;

use craft\gql\GqlEntityRegistry;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\Type;

/**
 * Input types for adding and updating cart lines.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.8.0
 */
class CartLine extends InputObjectType
{
    /**
     * Returns the input type for adding a line to a cart.
     */
    public static function getType(): Type
    {
        return GqlEntityRegistry::getOrCreate('CartLineInput', fn() => new InputObjectType([
            'name' => 'CartLineInput',
            'fields' => [
                'purchasableId' => [
                    'type' => Type::nonNull(Type::int()),
                    'description' => 'The ID of the purchasable to add.',
                ],
                'qty' => [
                    'type' => Type::int(),
                    'description' => 'The quantity to add. Defaults to 1.',
                ],
            ] + self::sharedFields(),
        ]));
    }

    /**
     * Returns the input type for updating a line in a cart.
     */
    public static function getUpdateType(): Type
    {
        return GqlEntityRegistry::getOrCreate('CartLineUpdateInput', fn() => new InputObjectType([
            'name' => 'CartLineUpdateInput',
            'fields' => [
                'id' => [
                    'type' => Type::nonNull(Type::int()),
                    'description' => 'The ID of the line item.',
                ],
                'qty' => [
                    'type' => Type::int(),
                    'description' => 'The new quantity. 0 removes the line item.',
                ],
            ] + self::sharedFields(),
        ]));
    }

    private static function sharedFields(): array
    {
        return [
            'options' => [
                'type' => Type::string(),
                'description' => 'The line item’s options, JSON-encoded.',
            ],
            'note' => [
                'type' => Type::string(),
                'description' => 'The customer’s note for the line item.',
            ],
        ];
    }
}

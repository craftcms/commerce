<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\gql\resolvers\elements;

use craft\commerce\elements\Product as ProductElement;
use craft\commerce\helpers\Gql as GqlHelper;
use craft\elements\db\ElementQuery;
use craft\gql\base\ElementResolver;

/**
 * Class Product
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0
 */
class Product extends ElementResolver
{
    /**
     * @inheritdoc
     */
    public static function prepareQuery(mixed $source, array $arguments, $fieldName = null): mixed
    {
        // If this is the beginning of a resolver chain, start fresh
        if ($source === null) {
            $query = ProductElement::find();
        // If not, get the prepared element query
        } else {
            $query = $source->$fieldName;
        }

        // If it's preloaded, it's preloaded.
        if (!$query instanceof ElementQuery) {
            return $query;
        }
        
        foreach ($arguments as $key => $value) {
            if (method_exists($query, $key)) {
                $query->$key($value);
            } elseif (property_exists($query, $key)) {
                $query->$key = $value;
            } else {
                // Catch custom field queries
                $query->$key($value);
            }
        }

        if (!GqlHelper::canQueryProducts()) {
            return [];
        }

        $liveOnly = (array)$query->status === [ProductElement::STATUS_LIVE] &&
            $query->drafts === false &&
            $query->revisions === false &&
            !$query->trashed;
        $query->andWhere(['in', 'typeId', GqlHelper::getQueryableProductTypeIds($liveOnly)]);

        // Authenticated users can only see their own provisional drafts, like in the control panel
        $user = GqlHelper::getSchemaUser();
        if ($user && $query->drafts !== false && $query->provisionalDrafts !== false) {
            $query->andWhere([
                'or',
                ['elements.draftId' => null],
                ['drafts.provisional' => false],
                ['drafts.creatorId' => $user->id],
            ]);
        }

        return $query;
    }
}

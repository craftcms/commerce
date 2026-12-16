<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\gql\resolvers\elements;

use craft\commerce\db\Table;
use craft\commerce\elements\db\VariantQuery;
use craft\commerce\elements\Product as ProductElement;
use craft\commerce\elements\Variant as VariantElement;
use craft\commerce\helpers\Gql as GqlHelper;
use craft\db\Table as CmsTable;
use craft\elements\db\ElementQuery;
use craft\gql\base\ElementResolver;

/**
 * Class Variant
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.1
 */
class Variant extends ElementResolver
{
    /**
     * @inheritdoc
     */
    public static function prepareQuery(mixed $source, array $arguments, $fieldName = null): mixed
    {
        // If this is the beginning of a resolver chain, start fresh
        if ($source === null) {
            $query = VariantElement::find();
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

        // For variant queries make sure we are only return those that have live products
        // unless the schema allows querying inactive elements
        if (!GqlHelper::canQueryInactiveElements() && $query instanceof VariantQuery) {
            $query->productStatus(ProductElement::STATUS_LIVE);
        }

        $query->innerJoin(Table::PRODUCTS . ' p', '[[p.id]] = [[commerce_variants.primaryOwnerId]]');
        $liveOnly = $query instanceof VariantQuery &&
            (array)$query->productStatus === [ProductElement::STATUS_LIVE] &&
            (array)$query->status === [VariantElement::STATUS_ENABLED] &&
            $query->drafts === false &&
            $query->revisions === false &&
            !$query->trashed;
        $query->andWhere(['in', '[[p.typeId]]', GqlHelper::getQueryableProductTypeIds($liveOnly)]);

        // Modified variants are owned by a product draft; unchanged variants can still have a draft contextual owner.
        // Hide them unless the schema can query drafts, and limit authenticated users to their own provisional drafts.
        $user = GqlHelper::getSchemaUser();
        $canQueryDrafts = GqlHelper::canQueryDrafts();
        if ($user || !$canQueryDrafts) {
            foreach (['variantOwner' => 'commerce_variants.primaryOwnerId', 'variantContextOwner' => 'elements_owners.ownerId'] as $alias => $ownerColumn) {
                $query->innerJoin(CmsTable::ELEMENTS . " $alias", "[[$alias.id]] = [[$ownerColumn]]");

                if (!$canQueryDrafts) {
                    $query->andWhere(["$alias.draftId" => null]);
                    continue;
                }

                $draftAlias = $alias . 'Draft';
                $query->leftJoin(CmsTable::DRAFTS . " $draftAlias", "[[$draftAlias.id]] = [[$alias.draftId]]");
                $query->andWhere([
                    'or',
                    ["$alias.draftId" => null],
                    ["$draftAlias.provisional" => false],
                    ["$draftAlias.creatorId" => $user->id],
                ]);
            }
        }

        return $query;
    }
}

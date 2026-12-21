<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\helpers;

use craft\commerce\Plugin;
use yii\db\conditions\ConditionInterface;
use yii\db\Expression;
use yii\db\Query;

/**
 * Catalog pricing helper for purchasable and product queries.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.7.12
 * @internal
 */
class CatalogPricing
{
    /**
     * Returns whether a query’s columns, conditions, joins, or ordering mention any of the given column names.
     *
     * The check is loose: any mention of a name counts, so it can return `true` for a query that doesn’t need the column.
     * Subqueries aren’t checked, as they can’t reference columns that aren’t joined to them.
     *
     * @param Query $query
     * @param string[] $columns
     * @return bool
     */
    public static function queryReferencesColumns(Query $query, array $columns): bool
    {
        $pattern = '/\b(?:' . implode('|', array_map(fn(string $column) => preg_quote($column, '/'), $columns)) . ')\b/i';

        return self::_references([
            $query->select,
            $query->where,
            $query->join,
            $query->orderBy,
            $query->groupBy,
            $query->having,
        ], $pattern);
    }

    /**
     * Returns the catalog prices of purchasables in a store, indexed by purchasable ID.
     *
     * @param int[] $purchasableIds
     * @param int $storeId
     * @param int|null $userId
     * @return array<int, array{price: string|null, promotionalPrice: string|null}>
     */
    public static function getPricesByPurchasableId(array $purchasableIds, int $storeId, ?int $userId): array
    {
        $prices = [];

        // Chunk the IDs to stay under the database's limit on bound parameters
        foreach (array_chunk(array_unique($purchasableIds), 1000) as $purchasableIdsChunk) {
            $prices += Plugin::getInstance()->getCatalogPricing()
                ->createCatalogPricesQuery(userId: $userId, storeId: $storeId)
                ->addSelect(['cp.purchasableId'])
                ->andWhere(['cp.purchasableId' => $purchasableIdsChunk])
                ->indexBy('purchasableId')
                ->all();
        }

        return $prices;
    }

    private static function _references(mixed $value, string $pattern): bool
    {
        if (is_string($value)) {
            return (bool)preg_match($pattern, $value);
        }

        if ($value instanceof Expression) {
            return (bool)preg_match($pattern, $value->expression);
        }

        if ($value instanceof ConditionInterface) {
            // Condition objects keep their columns in private properties
            $value = (array)$value;
        }

        if (!is_array($value)) {
            return false;
        }

        foreach ($value as $key => $item) {
            if ((is_string($key) && preg_match($pattern, $key)) || self::_references($item, $pattern)) {
                return true;
            }
        }

        return false;
    }
}

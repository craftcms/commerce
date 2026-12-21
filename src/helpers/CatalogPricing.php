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
     * Returns whether any of the given queries or SQL expressions mention any of the given column names.
     *
     * Queries are checked through their columns, tables, conditions, joins, and ordering, including any nested queries,
     * as correlated subqueries can reference the outer query’s columns.
     * The check is loose: any mention of a name counts, so it can return `true` for a query that doesn’t need the column.
     *
     * @param array $values Queries, expressions, or SQL strings
     * @param string[] $columns
     * @return bool
     */
    public static function referencesColumns(array $values, array $columns): bool
    {
        $pattern = '/\b(?:' . implode('|', array_map(fn(string $column) => preg_quote($column, '/'), $columns)) . ')\b/i';

        return self::_references($values, $pattern);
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

        if ($value instanceof Query) {
            $value = [
                $value->select,
                $value->from,
                $value->where,
                $value->join,
                $value->orderBy,
                $value->groupBy,
                $value->having,
                $value->union,
            ];
        } elseif ($value instanceof ConditionInterface) {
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

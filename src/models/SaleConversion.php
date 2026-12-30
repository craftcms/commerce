<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\models;

use Craft;
use craft\base\Model;
use craft\commerce\elements\conditions\purchasables\CatalogPricingRulePurchasableCategoryConditionRule;
use craft\commerce\elements\conditions\purchasables\PurchasableConditionRule;
use craft\commerce\elements\conditions\purchasables\PurchasableTypeConditionRule;
use craft\commerce\Plugin;
use craft\commerce\records\CatalogPricingRule as CatalogPricingRuleRecord;
use craft\commerce\records\Sale as SaleRecord;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\elements\Category;
use craft\elements\conditions\RelatedToConditionRule;
use craft\elements\conditions\users\GroupConditionRule;
use craft\elements\Entry;

/**
 * The catalog pricing rules that replace a sale, and what didn’t carry over.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.8.0
 */
class SaleConversion extends Model
{
    /**
     * @var Sale The sale being converted
     */
    public Sale $sale;

    /**
     * @var CatalogPricingRule[] The unsaved rules that replace the sale
     */
    public array $rules = [];

    /**
     * @var string[] What didn’t convert exactly
     */
    public array $notes = [];

    /**
     * Creates the catalog pricing rules that replace a sale, without saving them.
     *
     * A sale that uses categories or entries becomes two rules: one for purchasables related to them, and one for
     * purchasables whose product is related to them, as sales match both.
     *
     * @param Sale $sale
     * @param int $storeId The store the rules belong to
     * @return self
     */
    public static function create(Sale $sale, int $storeId): self
    {
        $conversion = new self(['sale' => $sale]);
        $disable = !$sale->enabled;

        $purchasableIdsByType = [];
        if (!$sale->allPurchasables) {
            $purchasableIdsByType = self::_existingElementIdsByType($sale->getPurchasableIds(), $dropped);
            if (!empty($dropped)) {
                $conversion->notes[] = Craft::t('commerce', 'Dropped deleted purchasables: {ids}.', ['ids' => implode(', ', $dropped)]);
            }
            if (empty($purchasableIdsByType)) {
                $disable = $conversion->_disable($disable, Craft::t('commerce', 'The sale has no purchasables, so it never applied.'));
            }
        }

        $relatedIds = [];
        if (!$sale->allCategories) {
            $relatedIds = array_merge(...array_values(self::_existingElementIdsByType($sale->getCategoryIds(), $dropped)));
            if (!empty($dropped)) {
                $conversion->notes[] = Craft::t('commerce', 'Dropped deleted categories and entries: {ids}.', ['ids' => implode(', ', $dropped)]);
            }
            if (empty($relatedIds)) {
                $disable = $conversion->_disable($disable, Craft::t('commerce', 'The sale has no categories or entries, so it never applied.'));
            }
        }

        $groupUids = [];
        if (!$sale->allGroups) {
            $groupUids = (new Query())
                ->select(['uid'])
                ->from(CraftTable::USERGROUPS)
                ->where(['id' => $sale->getUserGroupIds()])
                ->column();
            if (empty($groupUids)) {
                $disable = $conversion->_disable($disable, Craft::t('commerce', 'The sale has no user groups, so it never applied.'));
            }
        }

        if ($sale->stopProcessing || $sale->ignorePrevious) {
            $conversion->notes[] = Craft::t('commerce', 'Catalog pricing rules don’t support “Stop processing” or “Ignore previous sales”. The lowest price applies instead.');
        }

        $description = trim(($sale->description ?? '') . "\n\n" . Craft::t('commerce', 'Converted from sale #{id}.', ['id' => $sale->id]));
        $newRule = function() use ($sale, $storeId, $disable, $description, $purchasableIdsByType, $groupUids): CatalogPricingRule {
            $rule = new CatalogPricingRule([
                'name' => $sale->name,
                'description' => $description,
                'enabled' => !$disable,
                'dateFrom' => $sale->dateFrom,
                'dateTo' => $sale->dateTo,
                'apply' => $sale->apply,
                'applyAmount' => $sale->applyAmount,
                'applyPriceType' => CatalogPricingRuleRecord::APPLY_PRICE_TYPE_PRICE,
                'isPromotionalPrice' => true,
                'storeId' => $storeId,
            ]);

            if (!empty($purchasableIdsByType)) {
                self::_addConditionRule($rule, 'Purchasable', [
                    'class' => PurchasableConditionRule::class,
                    'elementIds' => $purchasableIdsByType,
                ]);
            }

            if (!empty($groupUids)) {
                self::_addConditionRule($rule, 'Customer', [
                    'class' => GroupConditionRule::class,
                    'operator' => 'in',
                    'values' => $groupUids,
                ]);
            }

            return $rule;
        };

        if ($sale->allCategories) {
            $rule = $newRule();
            if ($sale->allPurchasables) {
                // Rules only skip purchasables that aren’t promotable when they have a condition
                self::_addConditionRule($rule, 'Purchasable', [
                    'class' => PurchasableTypeConditionRule::class,
                    'operator' => 'in',
                    'values' => Plugin::getInstance()->getPurchasables()->getAllPurchasableElementTypes(),
                ]);
            }
            $conversion->rules[] = $rule;

            return $conversion;
        }

        // The category condition relates purchasables to the categories, so its source and target are the other way around
        $relationshipType = match ($sale->categoryRelationshipType) {
            SaleRecord::CATEGORY_RELATIONSHIP_TYPE_SOURCE => CatalogPricingRulePurchasableCategoryConditionRule::CATEGORY_RELATIONSHIP_TYPE_TARGET,
            SaleRecord::CATEGORY_RELATIONSHIP_TYPE_TARGET => CatalogPricingRulePurchasableCategoryConditionRule::CATEGORY_RELATIONSHIP_TYPE_SOURCE,
            default => CatalogPricingRulePurchasableCategoryConditionRule::CATEGORY_RELATIONSHIP_TYPE_BOTH,
        };

        $purchasableRule = $newRule();
        self::_addConditionRule($purchasableRule, 'Purchasable', [
            'class' => CatalogPricingRulePurchasableCategoryConditionRule::class,
            'elementIds' => $relatedIds,
            'categoryRelationshipType' => $relationshipType,
        ]);

        $productRule = $newRule();
        $productRule->name = Craft::t('commerce', '{name} (products)', ['name' => $sale->name]);
        self::_addConditionRule($productRule, 'Product', [
            'class' => RelatedToConditionRule::class,
            'elementType' => Category::find()->id($relatedIds)->status(null)->site('*')->exists() ? Category::class : Entry::class,
            'elementIds' => $relatedIds,
        ]);

        if ($sale->categoryRelationshipType !== SaleRecord::CATEGORY_RELATIONSHIP_TYPE_BOTH) {
            $conversion->notes[] = Craft::t('commerce', 'The products rule matches relationships in either direction, as the product condition can’t limit it to one.');
        }

        $conversion->rules = [$purchasableRule, $productRule];

        return $conversion;
    }

    /**
     * Disables the rules and notes why, unless they’re already disabled.
     */
    private function _disable(bool $disabled, string $reason): bool
    {
        if (!$disabled) {
            $this->notes[] = $reason . ' ' . Craft::t('commerce', 'Its rules are disabled.');
        }

        return true;
    }

    /**
     * Groups element IDs by element type, leaving out elements that are trashed.
     *
     * @param int[] $ids
     * @param int[]|null $dropped Set to the IDs that were left out
     * @return array<string, int[]>
     */
    private static function _existingElementIdsByType(array $ids, ?array &$dropped = null): array
    {
        $rows = (new Query())
            ->select(['id', 'type'])
            ->from(CraftTable::ELEMENTS)
            ->where(['id' => $ids, 'dateDeleted' => null])
            ->all();

        $idsByType = [];
        foreach ($rows as $row) {
            $idsByType[$row['type']][] = (int)$row['id'];
        }

        $dropped = array_values(array_diff(array_map('intval', $ids), array_map('intval', array_column($rows, 'id'))));

        return $idsByType;
    }

    /**
     * Adds a condition rule to one of a catalog pricing rule’s conditions.
     *
     * @param CatalogPricingRule $rule
     * @param string $condition `Purchasable`, `Product`, or `Customer`
     * @param array $config
     */
    private static function _addConditionRule(CatalogPricingRule $rule, string $condition, array $config): void
    {
        $elementCondition = $rule->{"get{$condition}Condition"}();
        $elementCondition->addConditionRule($elementCondition->createConditionRule($config));
        $rule->{"set{$condition}Condition"}($elementCondition);
    }
}

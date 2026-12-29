<?php

declare(strict_types=1);

namespace CraftCms\Commerce\CatalogPricing\Conditions;

use CraftCms\Cms\Condition\BaseCondition;
use CraftCms\Cms\Condition\Contracts\ConditionGroupInterface;
use CraftCms\Cms\Condition\Contracts\ConditionRuleInterface;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Json;
use CraftCms\Commerce\CatalogPricing\Contracts\CatalogPricingConditionRuleInterface;
use CraftCms\Commerce\Customer\Customers;
use CraftCms\Commerce\Database\Table;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Override;

class CatalogPricingCondition extends BaseCondition
{
    /**
     * @var string[] The query params that available rules shouldn’t compete with.
     */
    public array $queryParams = [];

    public bool $allPrices = false;

    #[Override]
    public static function createGroup(): ConditionGroupInterface
    {
        return new CatalogPricingConditionGroup();
    }

    #[Override]
    public function getRules(): array
    {
        return array_merge(parent::getRules(), [
            'allPrices' => ['boolean'],
        ]);
    }

    #[Override]
    protected function selectableConditionRules(): array
    {
        return [
            CatalogPricingPurchasableConditionRule::class,
            CatalogPricingCustomerConditionRule::class,
        ];
    }

    #[Override]
    protected function isConditionRuleSelectable(ConditionRuleInterface $rule): bool
    {
        if (!parent::isConditionRuleSelectable($rule)) {
            return false;
        }

        // Make sure the rule doesn't conflict with the existing params
        $queryParams = array_merge($this->queryParams);
        foreach ($this->getConditionRules()->findRules(fn(ConditionRuleInterface $r) => true) as $existingRule) {
            /** @var CatalogPricingConditionRuleInterface $existingRule */
            array_push($queryParams, ...$existingRule->getExclusiveQueryParams());
        }

        $queryParams = array_flip($queryParams);

        if (method_exists($rule, 'getExclusiveQueryParams')) {
            foreach ($rule->getExclusiveQueryParams() as $param) {
                if (isset($queryParams[$param])) {
                    return false;
                }
            }
        }

        return true;
    }

    #[Override]
    public function config(): array
    {
        $config = parent::config();
        $config['allPrices'] = $this->allPrices;

        return $config;
    }

    public function modifyQuery(Builder $query): void
    {
        $rules = $this->getConditionRules()->findRules(fn(ConditionRuleInterface $rule) => true);

        /** @var CatalogPricingCustomerConditionRule|null $customerRule */
        $customerRule = Arr::first($rules, fn(ConditionRuleInterface $rule) => $rule instanceof CatalogPricingCustomerConditionRule);

        if ($customerRule) {
            foreach ($rules as $key => $rule) {
                if ($rule instanceof CatalogPricingCustomerConditionRule) {
                    unset($rules[$key]);

                    // Can break here because there is only one customer condition rule
                    break;
                }
            }
        }

        $hasRestriction = !$this->allPrices || $customerRule !== null;

        if ($hasRestriction) {
            $query->where(function(Builder $q) use ($customerRule) {
                // If we are looking for all prices, we don't need to worry about the user's table
                if (!$this->allPrices) {
                    $q->orWhereNull('catalogPricingRuleId');
                    // Rules with customer conditions only apply to the users that match them, even when nobody does
                    $q->orWhereNotIn('catalogPricingRuleId', $this->customerConditionRuleIds());
                }

                if ($customerRule) {
                    // Sub query to figure out which catalog pricing rules are using user conditions
                    $q->orWhereIn('catalogPricingRuleId', function(Builder $sub) use ($customerRule) {
                        $sub->select('cpr.id')
                            ->from(Table::CATALOG_PRICING_RULES . ' as cpr')
                            ->leftJoin(Table::CATALOG_PRICING_RULES_USERS . ' as cpru', 'cpr.id', '=', 'cpru.catalogPricingRuleId')
                            ->where('cpru.userId', $customerRule->customerId)
                            ->whereNotNull('cpru.id')
                            ->groupBy('cpr.id');

                        if (!app(Customers::class)->isCurrentRequestForCustomer((int)$customerRule->customerId)) {
                            $sub->where('cpr.requireCustomerLogin', false);
                        }
                    });
                }
            });
        }

        // Apply the rest of the rules
        foreach ($rules as $rule) {
            /** @var CatalogPricingConditionRuleInterface $rule */
            $rule->modifyQuery($query);
        }
    }

    /**
     * Returns the IDs of catalog pricing rules in every store that have customer conditions.
     *
     * This reads the stored conditions directly, as creating every rule model on each price query is slow.
     *
     * @return int[]
     */
    private function customerConditionRuleIds(): array
    {
        $ids = [];
        foreach (DB::table(Table::CATALOG_PRICING_RULES)->pluck('customerCondition', 'id') as $id => $customerCondition) {
            $config = $customerCondition ? Json::decodeIfJson($customerCondition) : null;
            // 6.x stores the rules in a group, and Commerce 5 stored them as a list
            $conditionRules = $config['conditionRules'] ?? [];
            if (is_array($conditionRules) && !empty($conditionRules['rules'] ?? (isset($conditionRules['operator']) ? [] : $conditionRules))) {
                $ids[] = (int)$id;
            }
        }

        return $ids;
    }
}

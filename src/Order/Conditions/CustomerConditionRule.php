<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Order\Conditions;

use CraftCms\Cms\Condition\BaseMultiSelectConditionRule;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionRuleInterface;
use CraftCms\Cms\Element\Conditions\Contracts\ElementQueryConditionRuleInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\Controls\ElementSelect;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Commerce\Customer\Customers;
use CraftCms\Commerce\Order\Elements\Order;
use Illuminate\Database\Query\Builder;
use Override;

use function CraftCms\Cms\t;

/**
 * @todo Switch parent class to BaseElementSelectConditionRule in Commerce 6.0 once it supports negative matching (it currently lacks OPERATOR_NOT_IN support that this rule needs)
 */
class CustomerConditionRule extends BaseMultiSelectConditionRule implements ElementConditionRuleInterface, ElementQueryConditionRuleInterface
{
    /**
     * Whether the rule only matches when the customer is signed in. Only used by gateway conditions.
     */
    public bool $requireSignedIn = false;

    #[Override]
    protected bool $reloadOnOperatorChange = true;

    public function getLabel(): string
    {
        return t('Customer', category: 'commerce');
    }

    /** @return list<Node> */
    #[Override]
    protected function inputNodes(): array
    {
        $nodes = [Field::make($this->getLabel(), ElementSelect::make('values')->elementType(User::class)->value($this->getValues()))];

        if ($this->usesSignedInSetting()) {
            $nodes[] = Field::make(t('Must be signed in', category: 'commerce'), Lightswitch::make('requireSignedIn')->value($this->requireSignedIn));
        }

        return $nodes;
    }

    /** @return array<string, mixed> */
    #[Override]
    public function getConfig(): array
    {
        $config = parent::getConfig();

        if ($this->usesSignedInSetting()) {
            $config['requireSignedIn'] = $this->requireSignedIn;
        }

        return $config;
    }

    #[Override]
    public function getRules(): array
    {
        return array_merge(parent::getRules(), [
            'requireSignedIn' => ['boolean'],
        ]);
    }

    /** @return array<never, never> */
    #[Override]
    protected function options(): array
    {
        return [];
    }

    public function getExclusiveQueryParams(): array
    {
        return ['customerId'];
    }

    public function modifyQuery(Builder $query, ElementQueryInterface $elementQuery): void
    {
        $paramValue = $this->paramValue();
        if ($this->operator === self::OPERATOR_NOT_IN) {
            // A plain "not in" doesn't match a null customerId column value, so explicitly
            // include those rows too.
            $query->where(function(Builder $query) use ($paramValue) {
                $query->whereNull('commerce_orders.customerId');
                $query->whereParam('commerce_orders.customerId', $paramValue, boolean: 'or');
            });
        } else {
            $query->whereParam('commerce_orders.customerId', $paramValue);
        }
    }

    public function matchElement(ElementInterface $element): bool
    {
        /** @var Order $element */
        $customerId = $element->getCustomerId();

        // A guest can make any user a cart’s customer by entering their email address
        if (
            $customerId &&
            $this->requireSignedIn &&
            $this->usesSignedInSetting() &&
            !$element->isCompleted &&
            !app(Customers::class)->isCurrentRequestForCustomer($customerId)
        ) {
            return false;
        }

        return $this->matchValue((string)$customerId);
    }

    /**
     * Returns whether the “Must be signed in” setting applies, which is only for gateway conditions using “is one of”.
     */
    private function usesSignedInSetting(): bool
    {
        return $this->operator === self::OPERATOR_IN && $this->getCondition() instanceof GatewayOrderCondition;
    }
}

<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Order\Conditions;

use CraftCms\Cms\Condition\BaseNumberConditionRule;
use CraftCms\Cms\Condition\Contracts\ConditionInterface;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionRuleInterface;
use CraftCms\Cms\Element\Conditions\Contracts\ElementQueryConditionRuleInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Money as MoneyHelper;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\Controls\Money;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Commerce\Order\Queries\OrderQuery;
use CraftCms\Commerce\Payment\Currencies;
use CraftCms\Commerce\Store\Contracts\HasStoreInterface;
use Illuminate\Database\Query\Builder;
use Money\Currency;
use Money\Exception\ParserException;
use Override;

use function CraftCms\Cms\t;

/**
 * @property-read float|int $orderAttributeValue
 */
abstract class OrderCurrencyValuesAttributeConditionRule extends BaseNumberConditionRule implements ElementConditionRuleInterface, ElementQueryConditionRuleInterface
{
    public string $orderAttribute = '';

    public ?Currency $currency = null;

    public ?int $subUnit = null;

    /** @param array<string, mixed>|object $config */
    public function __construct(array|object $config = [])
    {
        $config = (array)$config;
        $moneyValues = [];

        if (array_key_exists('value', $config) && $this->isMoneyInput($config['value'])) {
            $moneyValues['value'] = Arr::pull($config, 'value');
        }

        if (array_key_exists('maxValue', $config) && is_array($config['maxValue'])) {
            $moneyValues['maxValue'] = Arr::pull($config, 'maxValue');
        }

        parent::__construct($config);

        if ($moneyValues !== []) {
            $this->setAttributes($moneyValues);
        }
    }

    /** @param array<string, mixed> $values */
    #[Override]
    public function setAttributes($values): void
    {
        $value = null;
        if (array_key_exists('value', $values) && $this->isMoneyInput($values['value'])) {
            /** @var array<string, mixed> $value */
            $value = Arr::pull($values, 'value');
        }

        $maxValue = null;
        if (array_key_exists('maxValue', $values) && is_array($values['maxValue'])) {
            /** @var array<string, mixed> $maxValue */
            $maxValue = Arr::pull($values, 'maxValue');
        }

        parent::setAttributes($values);

        if ($value !== null) {
            $this->value = $this->normalizeMoneyInput($value);
        }

        if ($maxValue !== null) {
            $this->maxValue = $this->normalizeMoneyInput($maxValue);
        }
    }

    #[Override]
    public function setCondition(ConditionInterface $condition): void
    {
        parent::setCondition($condition);

        if ($condition instanceof HasStoreInterface) {
            $this->currency = $condition->getStore()->getCurrency();
        } else {
            $this->currency = Sites::getCurrentSite()->getStore()->getCurrency();
        }

        if ($this->currency) {
            $this->subUnit = app(Currencies::class)->getSubunitFor($this->currency);
        }
    }

    public function getExclusiveQueryParams(): array
    {
        return [$this->orderAttribute];
    }

    public function getLabel(): string
    {
        return 'Label not implemented';
    }

    public function matchElement(ElementInterface $element): bool
    {
        return $this->matchValue($element->{$this->orderAttribute});
    }

    public function modifyQuery(Builder $query, ElementQueryInterface $elementQuery): void
    {
        OrderQuery::{'apply' . ucfirst($this->orderAttribute)}($query, $this->paramValue());
    }

    /** @return list<Node> */
    #[Override]
    protected function inputNodes(): array
    {
        if (in_array($this->operator, [self::OPERATOR_EMPTY, self::OPERATOR_NOT_EMPTY], true)) {
            return [];
        }

        if (in_array($this->operator, [self::OPERATOR_IN, self::OPERATOR_NOT_IN], true)) {
            return parent::inputNodes();
        }

        $control = fn(string $path, string $value): Money => Money::make($path)
            ->currency($this->currencyCode())
            ->value($this->formatMoneyValue($value));

        if ($this->operator === self::OPERATOR_BETWEEN) {
            return [
                Field::make(t('Min Value'), $control('value', $this->value)),
                Field::make(t('Max Value'), $control('maxValue', $this->maxValue))
                    ->tip(t('The values are matched inclusively.')),
            ];
        }

        return [Field::make($this->getLabel(), $control('value', $this->value))];
    }

    private function isMoneyInput(mixed $value): bool
    {
        return is_array($value) && (array_key_exists('value', $value) || array_key_exists('locale', $value));
    }

    /** @param array<string, mixed> $input */
    private function normalizeMoneyInput(array $input): string
    {
        $rawValue = $input['value'] ?? null;

        if (!is_scalar($rawValue) || trim((string)$rawValue) === '') {
            return '';
        }

        if (isset($input['locale']) && $input['locale'] === '') {
            unset($input['locale']);
        }

        $input['currency'] ??= $this->currencyCode();

        try {
            $money = MoneyHelper::toMoney($input);
            $decimal = $money !== false ? MoneyHelper::toDecimal($money) : false;

            return $decimal !== false ? $decimal : trim((string)$rawValue);
        } catch (ParserException) {
            return trim((string)$rawValue);
        }
    }

    private function formatMoneyValue(string $value): string
    {
        if (!is_numeric($value)) {
            return $value;
        }

        try {
            $money = MoneyHelper::toMoney([
                'value' => $value,
                'currency' => $this->currencyCode(),
            ]);
            $formatted = $money !== false ? MoneyHelper::toNumber($money) : false;

            return $formatted !== false ? $formatted : $value;
        } catch (ParserException) {
            return $value;
        }
    }

    private function currencyCode(): string
    {
        return $this->currency?->getCode() ?? 'USD';
    }
}

<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\Conditions;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Commerce\Order\Conditions\DiscountedItemSubtotalConditionRule;
use CraftCms\Commerce\Order\Conditions\DiscountOrderCondition;
use CraftCms\Commerce\Order\Conditions\ItemSubtotalConditionRule;
use CraftCms\Commerce\Order\Conditions\ItemTotalConditionRule;
use CraftCms\Commerce\Order\Conditions\OrderCurrencyValuesAttributeConditionRule;
use CraftCms\Commerce\Order\Conditions\TotalConditionRule;
use CraftCms\Commerce\Order\Conditions\TotalDiscountConditionRule;
use CraftCms\Commerce\Order\Conditions\TotalPaidConditionRule;
use CraftCms\Commerce\Order\Conditions\TotalPriceConditionRule;
use CraftCms\Commerce\Order\Conditions\TotalTaxConditionRule;
use CraftCms\Commerce\Store\Data\Store;
use Money\Currency;

$match = fn(OrderCurrencyValuesAttributeConditionRule $rule, mixed $value): bool => new ReflectionMethod($rule, 'matchValue')->invoke($rule, $value);
$param = fn(OrderCurrencyValuesAttributeConditionRule $rule): string|array|null => new ReflectionMethod($rule, 'paramValue')->invoke($rule);
$inputNodes = fn(OrderCurrencyValuesAttributeConditionRule $rule): array => new ReflectionMethod($rule, 'inputNodes')->invoke($rule);
$conditionWithCurrency = fn(string $currencyCode): DiscountOrderCondition => new class($currencyCode) extends DiscountOrderCondition {
    public function __construct(private readonly string $currencyCode)
    {
        parent::__construct();
    }

    #[Override]
    public function getStore(): Store
    {
        return new Store(['currency' => $this->currencyCode]);
    }
};

test('normalizes Money control array input on construction and matches numeric amounts', function(
    string $operator,
    string $amount,
    float $orderTotal,
    bool $expected,
) use ($match) {
    $rule = new TotalPriceConditionRule([
        'operator' => $operator,
        'value' => ['value' => $amount, 'locale' => 'en-US'],
    ]);

    expect($rule->value)->toBe($amount)
        ->and($rule->getConfig()['value'])->toBe($amount)
        ->and($match($rule, $orderTotal))->toBe($expected);
})->with([
    '<= $100 does not match $200' => ['<=', '100.00', 200.0, false],
    '<= $100 matches $100' => ['<=', '100.00', 100.0, true],
    '= $200 matches $200' => ['=', '200.00', 200.0, true],
    '>= $100 matches $200' => ['>=', '100.00', 200.0, true],
    '!= $200 does not match $200' => ['!=', '200.00', 200.0, false],
    '< $200 does not match $200' => ['<', '200.00', 200.0, false],
    '> $100 matches $200' => ['>', '100.00', 200.0, true],
]);

test('normalizes Money control arrays for the between operator without throwing a TypeError', function() use ($match, $param) {
    $rule = new TotalPriceConditionRule([
        'operator' => 'between',
        'value' => ['value' => '100.00', 'locale' => 'en-US'],
        'maxValue' => ['value' => '300.00', 'locale' => 'en-US'],
    ]);

    expect($rule->value)->toBe('100.00')
        ->and($rule->maxValue)->toBe('300.00')
        ->and($rule->getConfig()['value'])->toBe('100.00')
        ->and($rule->getConfig()['maxValue'])->toBe('300.00')
        ->and($param($rule))->toBe('and, >= 100.00, <= 300.00')
        ->and($match($rule, 200.0))->toBeTrue()
        ->and($match($rule, 100.0))->toBeTrue()
        ->and($match($rule, 300.0))->toBeTrue()
        ->and($match($rule, 99.99))->toBeFalse()
        ->and($match($rule, 300.01))->toBeFalse();
});

test('setAttributes() normalizes Money control arrays for value and maxValue', function() use ($match) {
    $rule = new TotalPriceConditionRule();
    $rule->setAttributes([
        'operator' => 'between',
        'value' => ['value' => '100.00', 'locale' => 'en-US'],
        'maxValue' => ['value' => '300.00', 'locale' => 'en-US'],
    ]);

    expect($rule->value)->toBe('100.00')
        ->and($rule->maxValue)->toBe('300.00')
        ->and($match($rule, 200.0))->toBeTrue()
        ->and($match($rule, 50.0))->toBeFalse();
});

test('normalizes locale-formatted and currency-specific Money control inputs', function() use ($conditionWithCurrency) {
    $eurRule = new TotalPriceConditionRule([
        'operator' => '>=',
        'value' => ['value' => '1.234,56', 'locale' => 'de-DE'],
        'currency' => new Currency('EUR'),
    ]);

    expect($eurRule->value)->toBe('1234.56');

    $usdRule = new TotalPriceConditionRule([
        'operator' => '>=',
        'value' => ['value' => '1,234.56', 'locale' => 'en-US'],
        'currency' => new Currency('USD'),
    ]);

    expect($usdRule->value)->toBe('1234.56');

    // Condition passed after value must still resolve store currency before normalizing.
    $jpyRule = new TotalPriceConditionRule([
        'operator' => '>=',
        'value' => ['value' => '1,500', 'locale' => 'ja-JP'],
        'condition' => $conditionWithCurrency('JPY'),
    ]);

    expect($jpyRule->value)->toBe('1500');
});

test('keeps empty or null Money inputs as empty strings while preserving explicit zero', function() use ($match, $param) {
    $emptyRule = new TotalPriceConditionRule([
        'operator' => '=',
        'value' => ['value' => '', 'locale' => 'en-US'],
    ]);

    expect($emptyRule->value)->toBe('')
        ->and($param($emptyRule))->toBeNull()
        ->and($match($emptyRule, 200.0))->toBeTrue();

    $nullRule = new TotalPriceConditionRule([
        'operator' => '=',
        'value' => ['value' => null, 'locale' => 'en-US'],
    ]);

    expect($nullRule->value)->toBe('');

    $localeOnlyRule = new TotalPriceConditionRule([
        'operator' => '=',
        'value' => ['locale' => 'en-US'],
    ]);

    expect($localeOnlyRule->value)->toBe('');

    $halfBoundedRule = new TotalPriceConditionRule([
        'operator' => 'between',
        'value' => ['value' => '100.00', 'locale' => 'en-US'],
        'maxValue' => ['value' => '', 'locale' => 'en-US'],
    ]);

    expect($halfBoundedRule->value)->toBe('100.00')
        ->and($halfBoundedRule->maxValue)->toBe('')
        ->and($param($halfBoundedRule))->toBe('>= 100.00')
        ->and($match($halfBoundedRule, 200.0))->toBeTrue()
        ->and($match($halfBoundedRule, 50.0))->toBeFalse();

    $zeroRule = new TotalPriceConditionRule([
        'operator' => '=',
        'value' => ['value' => '0', 'locale' => 'en-US'],
    ]);

    expect($zeroRule->value)->toBe('0.00')
        ->and($match($zeroRule, 0.0))->toBeTrue()
        ->and($match($zeroRule, 10.0))->toBeFalse();
});

test('preserves unparseable Money input strings for validation instead of throwing', function() use ($conditionWithCurrency) {
    $rule = new TotalPriceConditionRule([
        'condition' => $conditionWithCurrency('USD'),
        'operator' => 'between',
        'value' => ['value' => '100.00', 'locale' => 'en-US'],
        'maxValue' => ['value' => 'not-a-number', 'locale' => 'en-US'],
    ]);

    expect($rule->value)->toBe('100.00')
        ->and($rule->maxValue)->toBe('not-a-number')
        ->and($rule->validate())->toBeFalse()
        ->and($rule->errors()->has('maxValue'))->toBeTrue();
});

test('all 8 OrderCurrencyValuesAttributeConditionRule subclasses normalize Money control arrays', function(string $ruleClass) {
    /** @var OrderCurrencyValuesAttributeConditionRule $rule */
    $rule = Conditions::createConditionRule([
        'class' => $ruleClass,
        'operator' => 'between',
        'value' => ['value' => '50.00', 'locale' => 'en-US'],
        'maxValue' => ['value' => '150.00', 'locale' => 'en-US'],
    ]);

    expect($rule)->toBeInstanceOf($ruleClass)
        ->and($rule->value)->toBe('50.00')
        ->and($rule->maxValue)->toBe('150.00');
})->with([
    TotalPriceConditionRule::class,
    ItemSubtotalConditionRule::class,
    ItemTotalConditionRule::class,
    DiscountedItemSubtotalConditionRule::class,
    TotalConditionRule::class,
    TotalDiscountConditionRule::class,
    TotalPaidConditionRule::class,
    TotalTaxConditionRule::class,
]);

test('TotalDiscountConditionRule negates normalized Money control input', function() use ($match, $param) {
    $rule = new TotalDiscountConditionRule([
        'operator' => '=',
        'value' => ['value' => '10.00', 'locale' => 'en-US'],
    ]);

    expect($rule->value)->toBe('10.00')
        ->and($param($rule))->toBe('= -10')
        ->and($match($rule, -10.0))->toBeTrue()
        ->and($match($rule, -5.0))->toBeFalse();
});

test('preserves plain decimal strings, defaults, and IN/NOT IN list values', function() use ($match, $param) {
    $defaultRule = new TotalPriceConditionRule();
    expect($defaultRule->value)->toBe('')
        ->and($defaultRule->maxValue)->toBe('')
        ->and($match($defaultRule, 200.0))->toBeTrue();

    $legacyRule = new TotalPriceConditionRule([
        'operator' => 'between',
        'value' => '100',
        'maxValue' => '300',
    ]);
    expect($legacyRule->value)->toBe('100')
        ->and($legacyRule->maxValue)->toBe('300')
        ->and($match($legacyRule, 200.0))->toBeTrue();

    $inRule = new TotalPriceConditionRule([
        'operator' => 'in',
        'value' => ['100', '200'],
    ]);
    expect($inRule->value)->toBe('["100","200"]')
        ->and($param($inRule))->toBe(['100', '200'])
        ->and($match($inRule, 200.0))->toBeTrue()
        ->and($match($inRule, 150.0))->toBeFalse();
});

test('inputNodes() formats stored numeric decimals for the active formatting locale', function() use ($inputNodes) {
    $previousLocale = app()->getLocale();
    app()->setLocale('de-DE');

    try {
        $rule = new TotalPriceConditionRule([
            'operator' => 'between',
            'currency' => new Currency('EUR'),
            'value' => '100.50',
            'maxValue' => '1234.56',
        ]);

        /** @var list<Field> $nodes */
        $nodes = $inputNodes($rule);
        $renderedMin = $nodes[0]->getControl()->getValue();
        $renderedMax = $nodes[1]->getControl()->getValue();

        expect($renderedMin)->toBe('100,5')
            ->and($renderedMax)->toBe('1.234,56');

        // Re-submitting the rendered localized values must round-trip back to the exact decimals.
        $roundTripped = new TotalPriceConditionRule([
            'operator' => 'between',
            'currency' => new Currency('EUR'),
            'value' => ['value' => $renderedMin, 'locale' => 'de-DE'],
            'maxValue' => ['value' => $renderedMax, 'locale' => 'de-DE'],
        ]);

        expect($roundTripped->value)->toBe('100.50')
            ->and($roundTripped->maxValue)->toBe('1234.56');
    } finally {
        app()->setLocale($previousLocale);
    }
});

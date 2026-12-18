<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\Conditions;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Commerce\Customer\Conditions\ShippingMethodCustomerCondition;
use CraftCms\Commerce\Customer\Conditions\ShippingRuleCustomerCondition;
use CraftCms\Commerce\Customer\Conditions\SignedInConditionRule;
use CraftCms\Commerce\Order\Conditions\CustomerConditionRule;
use CraftCms\Commerce\Order\Conditions\GatewayOrderCondition;
use CraftCms\Commerce\Order\Conditions\OrderCondition;
use CraftCms\Commerce\Order\Elements\Order;
use CraftCms\Commerce\Tests\Support\OrdersFixture;

use function Pest\Laravel\actingAs;

function customerCondition(array $values, string $operator = 'in'): OrderCondition
{
    $condition = Order::createCondition();
    $rule = new CustomerConditionRule();
    $rule->values = $values;
    $rule->operator = $operator;
    $condition->addConditionRule($rule);

    return $condition;
}

beforeEach(function() {
    $this->fixture = OrdersFixture::seed();
    $this->order = $this->fixture->orders['completed-new'];

    $this->otherUser = new User();
    $this->otherUser->username = 'not-customer1';
    $this->otherUser->email = 'not-customer1@crafttest.com';
    $this->otherUser->active = true;
    if (!Elements::saveElement($this->otherUser)) {
        throw new RuntimeException('Could not save user: ' . json_encode($this->otherUser->errors()->all()));
    }
});

test('matchElement (in) matches the order\'s customer', function() {
    $condition = customerCondition([$this->fixture->customer->id]);

    expect($condition->matchElement($this->order))->toBeTrue();
});

test('matchElement (in) does not match a different customer', function() {
    $condition = customerCondition([$this->otherUser->id]);

    expect($condition->matchElement($this->order))->toBeFalse();
});

test('matchElement (not in) matches when the order\'s customer is excluded', function() {
    $condition = customerCondition([$this->otherUser->id], 'ni');

    expect($condition->matchElement($this->order))->toBeTrue();
});

test('matchElement (not in) does not match when the order\'s customer is the excluded one', function() {
    $condition = customerCondition([$this->fixture->customer->id], 'ni');

    expect($condition->matchElement($this->order))->toBeFalse();
});

test('modifyQuery (in) matches the order\'s customer', function() {
    $condition = customerCondition([$this->fixture->customer->id]);

    $query = Order::find();
    $condition->modifyQuery($query);

    expect($query->ids())->toContain($this->order->id);
});

test('modifyQuery (in) does not match a different customer', function() {
    $condition = customerCondition([$this->otherUser->id]);

    $query = Order::find();
    $condition->modifyQuery($query);

    expect($query->ids())->toBeEmpty();
});

test('modifyQuery (not in) matches when the order\'s customer is excluded', function() {
    $condition = customerCondition([$this->otherUser->id], 'ni');

    $query = Order::find();
    $condition->modifyQuery($query);

    expect($query->ids())->toContain($this->order->id);
});

test('modifyQuery (not in) does not match when the order\'s customer is the excluded one', function() {
    $condition = customerCondition([$this->fixture->customer->id], 'ni');

    $query = Order::find();
    $condition->modifyQuery($query);

    expect($query->ids())->not->toContain($this->order->id);
});

function gatewayCustomerCondition(int $customerId, bool $requireSignedIn): GatewayOrderCondition
{
    /** @var GatewayOrderCondition */
    return Conditions::createCondition([
        'class' => GatewayOrderCondition::class,
        'conditionRules' => [
            ['class' => CustomerConditionRule::class, 'operator' => 'in', 'values' => [(string)$customerId], 'requireSignedIn' => $requireSignedIn],
        ],
    ]);
}

test('a gateway customer rule set to “Must be signed in” only matches carts of the signed-in customer', function(bool $requireSignedIn) {
    $customer = $this->fixture->customer;
    $condition = gatewayCustomerCondition($customer->id, $requireSignedIn);
    expect($condition->getConfig()['conditionRules']['rules'][0]['requireSignedIn'])->toBe($requireSignedIn);

    $cart = new Order(['storeId' => $this->order->storeId, 'customerId' => $customer->id]);
    (new ReflectionProperty(app(), 'isRunningInConsole'))->setValue(app(), false);

    // A guest who entered the customer’s email, on a site URL and on a control panel URL
    expect($condition->matchElement($cart))->toBe(!$requireSignedIn);
    request()->attributes->set('isCpRequest', true);
    expect($condition->matchElement($cart))->toBe(!$requireSignedIn);

    // A store manager editing the order in the control panel
    actingAs(User::find()->admin(true)->one(), 'craft');
    expect($condition->matchElement($cart))->toBeTrue();

    // The customer themselves
    request()->attributes->set('isCpRequest', false);
    actingAs($customer, 'craft');
    expect($condition->matchElement($cart))->toBeTrue();
})->with([
    'required' => [true],
    'not required' => [false],
]);

test('a gateway customer rule keeps matching completed orders for guests', function() {
    $condition = gatewayCustomerCondition($this->fixture->customer->id, true);
    (new ReflectionProperty(app(), 'isRunningInConsole'))->setValue(app(), false);

    expect($condition->matchElement($this->order))->toBeTrue();
});

test('“Must be signed in” only applies to gateway conditions', function() {
    $condition = customerCondition([$this->fixture->customer->id]);
    $condition->getConditionRules()->getRules()[0]->requireSignedIn = true;
    (new ReflectionProperty(app(), 'isRunningInConsole'))->setValue(app(), false);

    expect($condition->getConfig()['conditionRules']['rules'][0])->not->toHaveKey('requireSignedIn')
        ->and($condition->matchElement(new Order(['storeId' => $this->order->storeId, 'customerId' => $this->fixture->customer->id])))->toBeTrue();
});

test('shipping customer conditions offer the “Signed In” rule', function(string $conditionClass) {
    $condition = Conditions::createCondition([
        'class' => $conditionClass,
        'elementType' => User::class,
        'conditionRules' => [
            ['class' => SignedInConditionRule::class, 'value' => true],
        ],
    ]);
    // Rules that aren’t selectable are dropped
    expect($condition->getConditionRules()->getRules())->toHaveCount(1);

    $customer = $this->fixture->customer;
    expect($condition->matchElement($customer))->toBeFalse();

    actingAs($customer, 'craft');
    expect($condition->matchElement($customer))->toBeTrue();
})->with([
    'shipping method' => [ShippingMethodCustomerCondition::class],
    'shipping rule' => [ShippingRuleCustomerCondition::class],
]);

<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Commerce\Database\Table;
use CraftCms\Commerce\Helpers\Currency;
use CraftCms\Commerce\Helpers\Purchasable;
use CraftCms\Commerce\Order\Elements\Order;
use CraftCms\Commerce\Shipping\Contracts\ShippingMethodInterface;
use CraftCms\Commerce\Shipping\Events\ShippingMethodsResolving;
use CraftCms\Commerce\Store\Stores;
use CraftCms\Commerce\Tests\Support\OrdersFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

beforeEach(function() {
    $this->withoutVite();
    actingAs(User::find()->admin(true)->one());
    prioritizeCommerceRoutes();
});

/** @return array{order: array<string, mixed>} */
function ordersControllerPayload(Order $order, array $overrides = []): array
{
    return [
        'order' => array_merge([
            'id' => $order->id,
            'recalculationMode' => Order::RECALCULATION_MODE_ALL,
            'reference' => $order->reference,
            'customerId' => $order->getCustomerId(),
            'couponCode' => $order->couponCode,
            'isCompleted' => $order->isCompleted,
            'orderStatusId' => $order->orderStatusId,
            'orderSiteId' => $order->orderSiteId,
            'message' => $order->message,
            'shippingMethodHandle' => $order->shippingMethodHandle,
            'shippingMethodName' => $order->shippingMethodName,
            'notices' => [],
            'dateOrdered' => null,
            'lineItems' => [],
            'orderAdjustments' => [],
        ], $overrides),
    ];
}

it('lists purchasables for the order edit purchasable table', function() {
    OrdersFixture::seed();

    $response = get(cpActionUrl('commerce/orders/purchasables-table', [
        'siteId' => Sites::getPrimarySite()->id,
    ]), ['Accept' => 'application/json'])->assertOk();

    expect($response->json('pagination.total'))->toBe(2);
    expect($response->json('data'))->toHaveCount(2);

    $purchasable = collect($response->json('data'))->last();

    foreach (['id', 'price', 'priceAsCurrency', 'description', 'sku', 'isAvailable', 'detail'] as $key) {
        expect($purchasable)->toHaveKey($key);
    }

    expect($purchasable['sku'])->toBe('hct-blue');
})->group('yii2-adapter'); // TODO: remove from the yii2-adapter group once OrdersController is migrated

it('sorts the purchasable table by the requested column', function() {
    OrdersFixture::seed();

    $response = get(cpActionUrl('commerce/orders/purchasables-table', [
        'siteId' => Sites::getPrimarySite()->id,
        'sort' => 'sku|desc',
    ]), ['Accept' => 'application/json'])->assertOk();

    $purchasable = collect($response->json('data'))->last();

    expect($purchasable['sku'])->toBe('hct-blue');
})->group('yii2-adapter'); // TODO: remove from the yii2-adapter group once OrdersController is migrated

it('searches the purchasable table and hides temporary SKUs', function() {
    $fixture = OrdersFixture::seed();

    $skus = fn(string $search) => collect(get(cpActionUrl('commerce/orders/purchasables-table', [
        'siteId' => Sites::getPrimarySite()->id,
        'search' => $search,
    ]), ['Accept' => 'application/json'])->assertOk()->json('data'))->pluck('sku')->all();

    expect($skus('BLUE'))->toBe(['hct-blue']);
    // `_` is matched literally rather than as a single-character wildcard
    expect($skus('hct_'))->toBe([]);

    DB::table(Table::PURCHASABLES)->where('id', $fixture->blue->id)->update(['sku' => Purchasable::TEMPORARY_SKU_PREFIX . 'blue']);

    expect($skus('hct'))->toBe(['hct-white']);
})->group('yii2-adapter'); // TODO: remove from the yii2-adapter group once OrdersController is migrated

it('searches for customers by email', function() {
    OrdersFixture::seed();

    $response = get(cpActionUrl('commerce/orders/customer-search', [
        'query' => 'customer1',
    ]), ['Accept' => 'application/json'])->assertOk();

    $customers = $response->json('customers');
    expect($customers)->toHaveCount(1);

    foreach (['cpEditUrl', 'email', 'id', 'photo', 'status', 'totalAddresses'] as $key) {
        expect($customers[0])->toHaveKey($key);
    }

    expect($customers[0]['email'])->toBe('customer1@crafttest.com');
});

it('returns order counts per status for the index source badges', function() {
    $fixture = OrdersFixture::seed();

    $response = get(cpActionUrl('commerce/orders/get-index-sources-badge-counts'), ['Accept' => 'application/json'])
        ->assertOk();

    $counts = $response->json('counts');

    expect($counts)->not->toBeEmpty();
    expect($response->json('total'))->toBe(count($fixture->orders));

    $firstCount = collect($counts)->first();
    foreach (['orderStatusId', 'handle', 'orderCount'] as $key) {
        expect($firstCount)->toHaveKey($key);
    }

    $shippedCount = collect($counts)->firstWhere('handle', 'shipped');
    expect($shippedCount['orderCount'])->toBe(1);
})->group('yii2-adapter'); // TODO: remove from the yii2-adapter group once OrdersController is migrated

it('returns matching shipping method options for an order', function() {
    $fixture = OrdersFixture::seed();
    $order = $fixture->orders['completed-new'];

    $response = postJson(
        cpActionUrl('commerce/orders/get-shipping-method-options'),
        ordersControllerPayload($order)
    )->assertOk();

    $options = $response->json('shippingMethodOptions');
    expect($options)->not->toBeEmpty();

    $option = reset($options);
    foreach (['handle', 'name', 'matchesOrder'] as $key) {
        expect($option)->toHaveKey($key);
    }
});

it('fails with a bad request when given an invalid order id', function() {
    postJson(cpActionUrl('commerce/orders/get-shipping-method-options'), [
        'order' => ['id' => 999999],
    ])->assertStatus(400);
});

it('includes a custom runtime shipping method registered via the shipping methods event', function() {
    $fixture = OrdersFixture::seed();
    $order = $fixture->orders['completed-new'];

    $customMethod = Mockery::mock(ShippingMethodInterface::class);
    $customMethod->shouldReceive('getId')->andReturn(null);
    $customMethod->shouldReceive('getName')->andReturn('My Custom Carrier');
    $customMethod->shouldReceive('getHandle')->andReturn('myCustomCarrier');
    $customMethod->shouldReceive('getIsEnabled')->andReturn(true);
    $customMethod->shouldReceive('getPriceForOrder')->andReturn(0.0);
    $customMethod->shouldReceive('getMatchingShippingRule')->andReturn(null);
    $customMethod->shouldReceive('matchOrder')->andReturn(true);

    Event::listen(ShippingMethodsResolving::class, function(ShippingMethodsResolving $event) use ($customMethod) {
        $event->shippingMethods->push($customMethod);
    });

    $response = postJson(
        cpActionUrl('commerce/orders/get-shipping-method-options'),
        ordersControllerPayload($order)
    )->assertOk();

    $options = $response->json('shippingMethodOptions');

    expect($options)->toHaveKey('myCustomCarrier');
    expect($options['myCustomCarrier']['name'])->toBe('My Custom Carrier');
    expect($options['myCustomCarrier']['handle'])->toBe('myCustomCarrier');
});

it('rejects an invalid address type when updating an order address', function() {
    $order = OrdersFixture::seed()->orders['completed-new'];

    get(cpActionUrl('commerce/orders/update-order-address', [
        'orderId' => $order->id,
        'addressId' => 1,
        'addressType' => 'id',
    ]), ['Accept' => 'application/json'])
        ->assertStatus(400)
        ->assertJsonPath('message', 'Not a valid address type');
});

it('rejects an unknown order when updating an order address', function() {
    get(cpActionUrl('commerce/orders/update-order-address', [
        'orderId' => 999999,
        'addressId' => 1,
        'addressType' => 'shippingAddress',
    ]), ['Accept' => 'application/json'])
        ->assertStatus(400)
        ->assertJsonPath('message', 'Bad order ID.');
});

it('requires a control panel request for order actions', function() {
    OrdersFixture::seed();

    get(Url::actionUrl('commerce/orders/customer-search', ['query' => 'test']), ['Accept' => 'application/json'])->assertUnauthorized();
    get(cpActionUrl('commerce/orders/customer-search', ['query' => 'test']), ['Accept' => 'application/json'])->assertOk();
});

it('caps a payment above the outstanding balance, even when the current store’s currency has fewer decimals', function() {
    $order = OrdersFixture::seed()->orders['completed-new'];
    $outstandingBalance = Order::find()->id($order->id)->one()->getOutstandingBalance();
    $paymentAmount = $outstandingBalance + 0.4;

    // Same store, but with a currency that has no decimals, so both amounts round to the same value in it
    $currentStore = clone app(Stores::class)->getCurrentStore();
    $currentStore->setCurrency('JPY');
    expect(Currency::round($paymentAmount, 'JPY'))->toBe(Currency::round($outstandingBalance, 'JPY'));
    $stores = Mockery::mock(Stores::class)->makePartial();
    $stores->shouldReceive('getCurrentStore')->andReturn($currentStore);
    app()->instance(Stores::class, $stores);

    $response = postJson(cpActionUrl('commerce/orders/payment-amount-data'), [
        'paymentCurrency' => $order->currency,
        'paymentAmount' => (string)$paymentAmount,
        'locale' => 'en-US',
        'orderId' => $order->id,
    ])->assertOk();

    expect((float)$response->json('baseCurrencyPaymentAmount'))->toEqualWithDelta($outstandingBalance, 0.00001);
    expect($response->json('message'))->not->toBeEmpty();
});

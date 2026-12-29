<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Commerce\Database\Table;
use CraftCms\Commerce\Promotion\Data\Discount;
use CraftCms\Commerce\Promotion\Discounts;
use CraftCms\Commerce\Shipping\Data\ShippingAddressZone;
use CraftCms\Commerce\Shipping\Data\ShippingMethod;
use CraftCms\Commerce\Shipping\Data\ShippingRule;
use CraftCms\Commerce\Shipping\ShippingMethods;
use CraftCms\Commerce\Shipping\ShippingRules;
use CraftCms\Commerce\Shipping\ShippingZones;
use CraftCms\Commerce\Tests\Support\StoresFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function() {
    actingAs(User::find()->admin(true)->one());
    prioritizeCommerceRoutes();

    $this->stores = StoresFixture::seed();
});

/**
 * Stops the current user from managing the EU store.
 */
function denyEuStoreAccess(StoresFixture $stores): void
{
    Gate::before(fn($user, string $ability) => $ability === 'editSite:' . $stores->euSite->uid ? false : null);
}

function storeAccessDiscount(int $storeId, string $name, int $sortOrder = 0): Discount
{
    $discount = new Discount(['name' => $name, 'storeId' => $storeId, 'allPurchasables' => true, 'allEntries' => true]);
    expect(app(Discounts::class)->saveDiscount($discount))->toBeTrue();

    if ($sortOrder) {
        DB::table(Table::DISCOUNTS)->where('id', $discount->id)->update(['sortOrder' => $sortOrder]);
    }

    return $discount;
}

function storeAccessShippingMethod(int $storeId, string $handle): ShippingMethod
{
    $method = new ShippingMethod(['storeId' => $storeId, 'name' => ucfirst($handle), 'handle' => $handle, 'enabled' => true]);
    expect(app(ShippingMethods::class)->saveShippingMethod($method))->toBeTrue();

    return $method;
}

function storeAccessShippingRule(ShippingMethod $method, string $name): ShippingRule
{
    $rule = new ShippingRule(['storeId' => $method->storeId, 'methodId' => $method->id, 'name' => $name, 'enabled' => true]);
    expect(app(ShippingRules::class)->saveShippingRule($rule))->toBeTrue();

    return $rule;
}

it('won’t save an existing discount into another store', function() {
    $euDiscount = storeAccessDiscount($this->stores->euStore->id, 'EU discount');

    postJson(Url::actionUrl('commerce/discounts/save'), [
        'id' => $euDiscount->id,
        'storeId' => $this->stores->primaryStore->id,
        'name' => 'Moved',
    ])->assertNotFound();

    expect(DB::table(Table::DISCOUNTS)->where('id', $euDiscount->id)->first(['storeId', 'name']))
        ->storeId->toEqual($this->stores->euStore->id)
        ->name->toBe('EU discount');
});

it('checks the store of a record from another store before deleting it', function(string $action, string $table, Closure $create) {
    $id = $create($this->stores);
    denyEuStoreAccess($this->stores);

    postJson(Url::actionUrl($action), ['id' => $id])->assertForbidden();

    expect(DB::table($table)->where('id', $id)->exists())->toBeTrue();
})->with([
    'discount' => ['commerce/discounts/delete', Table::DISCOUNTS, fn(StoresFixture $stores) => storeAccessDiscount($stores->euStore->id, 'EU discount')->id],
    'shipping zone' => ['commerce/shipping-zones/delete', Table::SHIPPINGZONES, function(StoresFixture $stores) {
        $zone = new ShippingAddressZone(['storeId' => $stores->euStore->id, 'name' => 'EU zone']);
        expect(app(ShippingZones::class)->saveShippingZone($zone, false))->toBeTrue();

        return $zone->id;
    }],
]);

it('won’t save a shipping rule with another store’s shipping method', function() {
    $primaryRule = storeAccessShippingRule(storeAccessShippingMethod($this->stores->primaryStore->id, 'primaryShipping'), 'Primary rule');
    $euMethod = storeAccessShippingMethod($this->stores->euStore->id, 'euShipping');

    postJson(Url::actionUrl('commerce/shipping-rules/save'), [
        'id' => $primaryRule->id,
        'storeId' => $this->stores->primaryStore->id,
        'methodId' => $euMethod->id,
        'name' => 'Primary rule',
    ])->assertNotFound();

    expect(app(ShippingRules::class)->getShippingRuleById($primaryRule->id)->methodId)->toBe($primaryRule->methodId);
});

it('won’t reorder shipping rules from a store the user can’t manage', function() {
    $primaryRule = storeAccessShippingRule(storeAccessShippingMethod($this->stores->primaryStore->id, 'primaryShipping'), 'Primary rule');
    $euRule = storeAccessShippingRule(storeAccessShippingMethod($this->stores->euStore->id, 'euShipping'), 'EU rule');
    $priorities = DB::table(Table::SHIPPINGRULES)->pluck('priority', 'id')->all();
    denyEuStoreAccess($this->stores);

    postJson(Url::actionUrl('commerce/shipping-rules/reorder'), ['ids' => json_encode([$euRule->id, $primaryRule->id])])->assertForbidden();

    expect(DB::table(Table::SHIPPINGRULES)->pluck('priority', 'id')->all())->toBe($priorities);
});

it('requires edit permissions to reorder sales and discounts and add purchasables to sales', function(string $permission, string $action, array $body) {
    Gate::before(fn($user, string $ability) => $ability === $permission ? false : null);

    postJson(Url::actionUrl($action), $body)->assertForbidden();
})->with([
    'reorder sales' => ['commerce-editSales', 'commerce/sales/reorder', ['ids' => '[1]']],
    'add a purchasable to a sale' => ['commerce-editSales', 'commerce/sales/add-purchasable-to-sale', ['ids' => [1], 'saleId' => 1]],
    'reorder discounts' => ['commerce-editDiscounts', 'commerce/discounts/reorder', ['ids' => '[1]']],
    'move a discount to a page' => ['commerce-editDiscounts', 'commerce/discounts/move-to-page', ['id' => 1, 'page' => 1]],
]);

it('only moves discounts within the moved discount’s store', function() {
    $euDiscount = storeAccessDiscount($this->stores->euStore->id, 'EU', sortOrder: 1);
    $first = storeAccessDiscount($this->stores->primaryStore->id, 'First', sortOrder: 2);
    $second = storeAccessDiscount($this->stores->primaryStore->id, 'Second', sortOrder: 3);

    postJson(Url::actionUrl('commerce/discounts/move-to-page'), [
        'storeHandle' => $this->stores->primaryStore->handle,
        'id' => $second->id,
        'page' => 1,
    ])->assertOk();

    $sortOrders = DB::table(Table::DISCOUNTS)->pluck('sortOrder', 'id')->map(fn($sortOrder) => (int)$sortOrder);

    expect($sortOrders[$euDiscount->id])->toBe(1)
        ->and($sortOrders[$second->id])->toBeLessThan($sortOrders[$first->id]);
});

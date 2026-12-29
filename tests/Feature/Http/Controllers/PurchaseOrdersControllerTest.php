<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Commerce\Inventory\InventoryLocations;
use CraftCms\Commerce\PurchaseOrder\Data\Supplier;
use CraftCms\Commerce\PurchaseOrder\Elements\PurchaseOrder;
use CraftCms\Commerce\PurchaseOrder\Suppliers;
use CraftCms\Commerce\Store\Stores;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

beforeEach(function() {
    $this->withoutVite();
    actingAs(User::find()->admin(true)->one());
    prioritizeCommerceRoutes();

    $this->cp = '/' . Cms::config()->cpTrigger;
});

it('renders the purchase orders index page', function() {
    get($this->cp . '/commerce/inventory/purchase-orders?viewMode=table')
        ->assertOk()
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->component('commerce::inventory/purchase-orders/Index', false)
            ->where('elementType', PurchaseOrder::class)
            ->where('sourceNavItems.0.label', 'All Purchase Orders')
            ->has('sourceNavItems.1.subnav', 5)
            ->where('newPurchaseOrderUrl', Url::actionUrl('commerce/purchase-orders/create'))
            ->where('suppliersUrl', Url::cpUrl('commerce/inventory/purchase-orders/suppliers'))
        );
});

it('requires the manage purchase orders permission to manage suppliers', function() {
    Gate::before(fn($user, $ability) => $ability === 'commerce-managePurchaseOrders' ? false : null);

    get($this->cp . '/commerce/inventory/purchase-orders/suppliers')->assertForbidden();
    postJson(Url::actionUrl('commerce/suppliers/save'), ['name' => 'Nope'])->assertForbidden();
});

it('shows the index without the create and supplier buttons to users who can only receive', function() {
    Gate::before(fn($user, $ability) => $ability === 'commerce-managePurchaseOrders' ? false : null);

    get($this->cp . '/commerce/inventory/purchase-orders')
        ->assertOk()
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->where('newPurchaseOrderUrl', null)
            ->where('suppliersUrl', null)
        );
});

it('requires a purchase order permission to see the index', function() {
    Gate::before(fn($user, $ability) => in_array($ability, ['commerce-managePurchaseOrders', 'commerce-receivePurchaseOrders'], true) ? false : null);

    get($this->cp . '/commerce/inventory/purchase-orders')->assertForbidden();
});

it('creates a purchase order draft and opens its editor', function() {
    $response = get(Url::actionUrl('commerce/purchase-orders/create'))->assertRedirect();

    $purchaseOrder = PurchaseOrder::find()->drafts()->status(null)->orderBy('elements.id desc')->one();

    // The editor only posts the element's own values, so the defaults it shows must be set on the draft
    expect($purchaseOrder)->not->toBeNull()
        ->and($response->headers->get('Location'))->toContain('commerce/inventory/purchase-orders/' . $purchaseOrder->getCanonicalId())
        ->and($purchaseOrder->destinationLocationId)->toBe(app(InventoryLocations::class)->getAllInventoryLocations()->first()->id)
        ->and($purchaseOrder->currency)->toBe(app(Stores::class)->getPrimaryStore()->getCurrency()->getCode());

    get($purchaseOrder->getCpEditUrl() . '?draftId=' . $purchaseOrder->draftId)
        ->assertOk()
        ->assertInertia(fn(AssertableInertia $page) => $page
            ->component('elements/Edit', false)
            ->where('elementType', PurchaseOrder::class)
            ->has('ui'));
});

it('saves and validates suppliers', function() {
    postJson(Url::actionUrl('commerce/suppliers/save'), ['name' => '', 'email' => 'not-an-email', 'leadTimeDays' => '400'])
        ->assertBadRequest()
        ->assertJsonStructure(['errors' => ['name', 'email', 'leadTimeDays']]);

    postJson(Url::actionUrl('commerce/suppliers/save'), [
        'name' => 'Acme Textiles',
        'email' => 'orders@acme.test',
        'currency' => 'aud',
        'shippingCarrier' => ' DHL Express ',
        'leadTimeDays' => '14',
    ])->assertOk();

    $supplier = app(Suppliers::class)->getAllSuppliers()->firstWhere('name', 'Acme Textiles');

    expect($supplier)->toBeInstanceOf(Supplier::class)
        ->and($supplier->currency)->toBe('AUD')
        ->and($supplier->shippingCarrier)->toBe('DHL Express')
        ->and($supplier->leadTimeDays)->toBe(14);

    get($this->cp . '/commerce/inventory/purchase-orders/suppliers')->assertOk();
    get($this->cp . '/commerce/inventory/purchase-orders/suppliers/' . $supplier->id)->assertOk();
});

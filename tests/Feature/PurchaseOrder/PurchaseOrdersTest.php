<?php

declare(strict_types=1);

use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Http\Controllers\Elements\SaveElementController;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Commerce\Database\Table;
use CraftCms\Commerce\Inventory\Data\DeactivateInventoryLocation;
use CraftCms\Commerce\Inventory\Data\InventoryLocation;
use CraftCms\Commerce\Inventory\Inventory;
use CraftCms\Commerce\Inventory\InventoryLocations;
use CraftCms\Commerce\Product\Variant\Elements\Variant;
use CraftCms\Commerce\PurchaseOrder\Data\Supplier;
use CraftCms\Commerce\PurchaseOrder\Elements\PurchaseOrder;
use CraftCms\Commerce\PurchaseOrder\Enums\PurchaseOrderStatusType;
use CraftCms\Commerce\PurchaseOrder\FieldLayoutElements\PurchaseOrderManagementField;
use CraftCms\Commerce\PurchaseOrder\PurchaseOrders;
use CraftCms\Commerce\PurchaseOrder\Suppliers;
use CraftCms\Commerce\Tests\Support\ProductConditionsFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

function createPurchaseOrderLocation(string $handle): InventoryLocation
{
    $address = new Address();
    $address->countryCode = 'US';
    $address->title = $handle;
    Elements::saveElement($address);

    $location = new InventoryLocation();
    $location->name = ucfirst($handle);
    $location->handle = $handle;
    $location->setAddress($address);

    if (!app(InventoryLocations::class)->saveInventoryLocation($location)) {
        throw new RuntimeException('Could not save inventory location: ' . json_encode($location->errors()->all()));
    }

    return $location;
}

function createSupplier(string $name = 'Acme Textiles'): Supplier
{
    $supplier = new Supplier(['name' => $name, 'currency' => 'USD', 'paymentTerms' => 'Net 30']);

    if (!app(Suppliers::class)->saveSupplier($supplier)) {
        throw new RuntimeException('Could not save supplier: ' . json_encode($supplier->errors()->all()));
    }

    return $supplier;
}

/**
 * @param array<int, array{variant: Variant, quantity: int, unitCost?: float}> $lines
 */
function createDraftPurchaseOrder(Supplier $supplier, InventoryLocation $destination, array $lines): PurchaseOrder
{
    $purchaseOrder = new PurchaseOrder();
    $purchaseOrder->supplierId = $supplier->id;
    $purchaseOrder->destinationLocationId = $destination->id;
    $purchaseOrder->currency = 'USD';
    $purchaseOrder->setDetails(array_map(fn(array $line) => [
        'inventoryItemId' => $line['variant']->inventoryItemId,
        'quantity' => $line['quantity'],
        'unitCost' => $line['unitCost'] ?? 0,
    ], $lines));

    if (!Elements::saveElement($purchaseOrder)) {
        throw new RuntimeException('Could not save purchase order: ' . json_encode($purchaseOrder->errors()->all()));
    }

    return PurchaseOrder::find()->id($purchaseOrder->id)->one();
}

function purchaseOrderStock(Variant $variant, InventoryLocation $location, string $type): int
{
    return (int)DB::table(Table::INVENTORYTRANSACTIONS)
        ->where('inventoryItemId', $variant->inventoryItemId)
        ->where('inventoryLocationId', $location->id)
        ->where('type', $type)
        ->sum('quantity');
}

function reloadPurchaseOrder(PurchaseOrder $purchaseOrder): PurchaseOrder
{
    return PurchaseOrder::find()->id($purchaseOrder->id)->one();
}

beforeEach(function() {
    $this->withoutVite();
    $fixture = ProductConditionsFixture::seed();
    $this->hoodieVariant = $fixture->hoodieVariant;
    $this->tShirtVariant = $fixture->tShirtVariant;
    $this->warehouse = createPurchaseOrderLocation('warehouse');
    $this->supplier = createSupplier();

    foreach ([$this->hoodieVariant, $this->tShirtVariant] as $variant) {
        app(Inventory::class)->updateInventoryLevel($variant->inventoryItemId, 2, [
            'inventoryLocationId' => $this->warehouse->id,
        ]);
    }
});

test('a draft purchase order saves its items, costs and totals', function() {
    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 3, 'unitCost' => 12.5],
        ['variant' => $this->tShirtVariant, 'quantity' => 4, 'unitCost' => 7.25],
    ]);
    $purchaseOrder->setShippingCost(10);
    $purchaseOrder->setTaxTotal(5.5);
    Elements::saveElement($purchaseOrder);

    $saved = reloadPurchaseOrder($purchaseOrder);

    expect($saved->getPurchaseOrderStatus())->toBe(PurchaseOrderStatusType::DRAFT)
        ->and($saved->getDetails())->toHaveCount(2)
        ->and($saved->getSubtotal())->toBe(66.5)
        ->and($saved->getTotal())->toBe(82.0)
        ->and($saved->getSupplier()->name)->toBe('Acme Textiles')
        // A draft doesn't touch stock
        ->and(DB::table(Table::INVENTORYTRANSACTIONS)->where('purchaseOrderId', $purchaseOrder->id)->count())->toBe(0);
});

test('a purchase order needs a supplier and at least one item', function() {
    $purchaseOrder = new PurchaseOrder();
    $purchaseOrder->destinationLocationId = $this->warehouse->id;
    $purchaseOrder->currency = 'USD';

    expect(Elements::saveElement($purchaseOrder))->toBeFalse()
        ->and($purchaseOrder->errors()->keys())->toContain('supplierId', 'details');
});

test('an inventory item can only be listed once', function() {
    $purchaseOrder = new PurchaseOrder();
    $purchaseOrder->supplierId = $this->supplier->id;
    $purchaseOrder->destinationLocationId = $this->warehouse->id;
    $purchaseOrder->currency = 'USD';
    $purchaseOrder->setDetails([
        ['inventoryItemId' => $this->hoodieVariant->inventoryItemId, 'quantity' => 1],
        ['inventoryItemId' => $this->hoodieVariant->inventoryItemId, 'quantity' => 2],
    ]);

    expect(Elements::saveElement($purchaseOrder))->toBeFalse()
        ->and($purchaseOrder->errors()->get('details'))->toContain('Each inventory item can only be listed once.');
});

test('marking a purchase order as ordered puts its items into incoming stock at the destination', function() {
    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 5],
    ]);

    expect(app(PurchaseOrders::class)->markAsOrdered($purchaseOrder))->toBeTrue();

    $saved = reloadPurchaseOrder($purchaseOrder);

    expect($saved->getPurchaseOrderStatus())->toBe(PurchaseOrderStatusType::ORDERED)
        ->and($saved->dateOrdered)->not->toBeNull()
        ->and(purchaseOrderStock($this->hoodieVariant, $this->warehouse, 'incoming'))->toBe(5)
        ->and(purchaseOrderStock($this->hoodieVariant, $this->warehouse, 'available'))->toBe(2)
        ->and(DB::table(Table::INVENTORYTRANSACTIONS)->where('purchaseOrderId', $purchaseOrder->id)->sum('quantity'))->toEqual(5);

    // Ordering twice must not double the incoming stock
    expect(app(PurchaseOrders::class)->markAsOrdered($saved))->toBeFalse()
        ->and(purchaseOrderStock($this->hoodieVariant, $this->warehouse, 'incoming'))->toBe(5);
});

test('receiving moves accepted stock to available and drops rejected stock from incoming', function() {
    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 6],
        ['variant' => $this->tShirtVariant, 'quantity' => 4],
    ]);
    app(PurchaseOrders::class)->markAsOrdered($purchaseOrder);
    $details = collect($purchaseOrder->getDetails())->keyBy('inventoryItemId');

    app(PurchaseOrders::class)->receive($purchaseOrder, [
        $details[$this->hoodieVariant->inventoryItemId]->uid => ['accept' => 3, 'reject' => 1],
        $details[$this->tShirtVariant->inventoryItemId]->uid => ['accept' => '2'],
    ]);

    $saved = reloadPurchaseOrder($purchaseOrder);
    $savedDetails = collect($saved->getDetails())->keyBy('inventoryItemId');

    expect($saved->getPurchaseOrderStatus())->toBe(PurchaseOrderStatusType::PARTIAL)
        ->and($savedDetails[$this->hoodieVariant->inventoryItemId])
        ->quantityAccepted->toBe(3)
        ->quantityRejected->toBe(1)
        ->and($savedDetails[$this->tShirtVariant->inventoryItemId])
        ->quantityAccepted->toBe(2)
        ->quantityRejected->toBe(0)
        ->and(purchaseOrderStock($this->hoodieVariant, $this->warehouse, 'available'))->toBe(2 + 3)
        ->and(purchaseOrderStock($this->hoodieVariant, $this->warehouse, 'incoming'))->toBe(6 - 3 - 1)
        ->and(purchaseOrderStock($this->tShirtVariant, $this->warehouse, 'available'))->toBe(2 + 2)
        ->and(purchaseOrderStock($this->tShirtVariant, $this->warehouse, 'incoming'))->toBe(4 - 2);
});

test('receiving everything marks the purchase order as received', function() {
    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 2],
    ]);
    app(PurchaseOrders::class)->markAsOrdered($purchaseOrder);
    $uid = $purchaseOrder->getDetails()[0]->uid;

    app(PurchaseOrders::class)->receive($purchaseOrder, [$uid => ['accept' => 1]]);
    app(PurchaseOrders::class)->receive(reloadPurchaseOrder($purchaseOrder), [$uid => ['reject' => 1]]);

    $saved = reloadPurchaseOrder($purchaseOrder);

    expect($saved->getPurchaseOrderStatus())->toBe(PurchaseOrderStatusType::RECEIVED)
        ->and($saved->dateCompleted)->not->toBeNull()
        ->and(purchaseOrderStock($this->hoodieVariant, $this->warehouse, 'incoming'))->toBe(0)
        ->and(fn() => app(PurchaseOrders::class)->receive($saved, [$uid => ['accept' => 1]]))
        ->toThrow(InvalidArgumentException::class);
});

test('receiving rejects invalid quantities without changing anything', function(array $quantities, string $message) {
    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 4],
        ['variant' => $this->tShirtVariant, 'quantity' => 3],
    ]);
    app(PurchaseOrders::class)->markAsOrdered($purchaseOrder);
    $details = collect($purchaseOrder->getDetails())->keyBy('inventoryItemId');
    $transactions = DB::table(Table::INVENTORYTRANSACTIONS)->count();

    // The first item is valid, so a partial write would show up on it
    expect(fn() => app(PurchaseOrders::class)->receive($purchaseOrder, [
        $details[$this->hoodieVariant->inventoryItemId]->uid => ['accept' => '1'],
        $details[$this->tShirtVariant->inventoryItemId]->uid => $quantities,
    ]))->toThrow(InvalidArgumentException::class, $message);

    $saved = reloadPurchaseOrder($purchaseOrder);

    expect($saved->getPurchaseOrderStatus())->toBe(PurchaseOrderStatusType::ORDERED)
        ->and($saved->getTotalReceived())->toBe(0)
        ->and(DB::table(Table::INVENTORYTRANSACTIONS)->count())->toBe($transactions);
})->with([
    'negative accept' => [['accept' => '-2'], 'Received quantities must be whole numbers of zero or more.'],
    'fractional reject' => [['reject' => '1.5'], 'Received quantities must be whole numbers of zero or more.'],
    'reject over outstanding' => [['reject' => '4'], 'Rejected quantities can’t exceed the quantity outstanding on the purchase order.'],
    'accept over outstanding' => [['accept' => '4'], 'Accepting more than the quantity outstanding on the purchase order requires the “Manage inventory stock levels” permission.'],
]);

test('receiving nothing is rejected', function() {
    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 4],
    ]);
    app(PurchaseOrders::class)->markAsOrdered($purchaseOrder);

    expect(fn() => app(PurchaseOrders::class)->receive($purchaseOrder, [
        $purchaseOrder->getDetails()[0]->uid => ['accept' => '0', 'reject' => ''],
    ]))->toThrow(InvalidArgumentException::class, 'Enter a quantity to accept or reject.');
});

test('a surplus goes straight to available stock when allowed', function() {
    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 2],
    ]);
    app(PurchaseOrders::class)->markAsOrdered($purchaseOrder);

    app(PurchaseOrders::class)->receive($purchaseOrder, [$purchaseOrder->getDetails()[0]->uid => ['accept' => 3]], allowSurplus: true);

    expect(reloadPurchaseOrder($purchaseOrder)->getPurchaseOrderStatus())->toBe(PurchaseOrderStatusType::RECEIVED)
        ->and(purchaseOrderStock($this->hoodieVariant, $this->warehouse, 'incoming'))->toBe(0)
        ->and(purchaseOrderStock($this->hoodieVariant, $this->warehouse, 'available'))->toBe(2 + 3);
});

test('closing a partially received purchase order cancels only what is outstanding', function() {
    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 5],
    ]);
    app(PurchaseOrders::class)->markAsOrdered($purchaseOrder);
    app(PurchaseOrders::class)->receive($purchaseOrder, [$purchaseOrder->getDetails()[0]->uid => ['accept' => 2]]);

    expect(app(PurchaseOrders::class)->close(reloadPurchaseOrder($purchaseOrder)))->toBeTrue();

    $saved = reloadPurchaseOrder($purchaseOrder);

    expect($saved->getPurchaseOrderStatus())->toBe(PurchaseOrderStatusType::CLOSED)
        ->and($saved->dateCompleted)->not->toBeNull()
        ->and(purchaseOrderStock($this->hoodieVariant, $this->warehouse, 'incoming'))->toBe(0)
        ->and(purchaseOrderStock($this->hoodieVariant, $this->warehouse, 'available'))->toBe(2 + 2)
        ->and(app(PurchaseOrders::class)->close($saved))->toBeFalse();
});

test('a draft purchase order can’t be closed', function() {
    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 1],
    ]);

    expect(app(PurchaseOrders::class)->close($purchaseOrder))->toBeFalse();
});

test('saving from the editor can’t change the status or, once ordered, the items', function() {
    actingAs(User::find()->admin(true)->one());

    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 2, 'unitCost' => 4],
    ]);
    app(PurchaseOrders::class)->markAsOrdered($purchaseOrder);
    $detail = $purchaseOrder->getDetails()[0];

    postJson(action([SaveElementController::class, 'store']), [
        'elementType' => PurchaseOrder::class,
        'elementId' => $purchaseOrder->id,
        'siteId' => $purchaseOrder->siteId,
        'purchaseOrderStatus' => 'received',
        'supplierId' => (string)createSupplier('Other Supplier')->id,
        'trackingNumber' => '1Z999',
        'paymentTerms' => 'Net 90',
        'shippingCost' => ['value' => '999', 'locale' => 'en-US'],
        'details' => [
            $detail->uid => ['id' => $detail->id, 'uid' => $detail->uid, 'inventoryItemId' => $detail->inventoryItemId, 'quantity' => '50', 'unitCost' => '1'],
        ],
    ])->assertOk();

    $saved = reloadPurchaseOrder($purchaseOrder);

    expect($saved->getPurchaseOrderStatus())->toBe(PurchaseOrderStatusType::ORDERED)
        ->and($saved->supplierId)->toBe($this->supplier->id)
        ->and($saved->trackingNumber)->toBe('1Z999')
        ->and($saved->paymentTerms)->toBe('Net 30')
        ->and($saved->shippingCost)->toBe(0.0)
        ->and($saved->getDetails()[0])
        ->quantity->toBe(2)
        ->unitCost->toBe(4.0);
});

test('receiving from the modal applies the posted quantities', function() {
    actingAs(User::find()->admin(true)->one());
    prioritizeCommerceRoutes();

    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 4],
    ]);

    postJson(Url::actionUrl('commerce/purchase-orders/mark-as-ordered'), ['purchaseOrderId' => $purchaseOrder->id])->assertOk();
    $detail = $purchaseOrder->getDetails()[0];

    $modal = getJson(Url::actionUrl('commerce/purchase-orders/prepare-receive-modal', ['purchaseOrderId' => $purchaseOrder->id]))
        ->assertOk()
        ->assertJsonPath('title', 'Receive Purchase Order');

    expect(json_encode($modal->json('ui')))->toContain($detail->uid);

    postJson(Url::actionUrl('commerce/purchase-orders/receive'), [
        'purchaseOrderId' => $purchaseOrder->id,
        'details' => [$detail->uid => ['accept' => '3', 'reject' => '']],
    ])->assertOk();

    expect(reloadPurchaseOrder($purchaseOrder)->getDetails()[0]->quantityAccepted)->toBe(3)
        ->and(purchaseOrderStock($this->hoodieVariant, $this->warehouse, 'available'))->toBe(2 + 3);
});

test('receiving requires the receive purchase orders permission', function() {
    actingAs(User::find()->admin(true)->one());
    prioritizeCommerceRoutes();

    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 4],
    ]);
    app(PurchaseOrders::class)->markAsOrdered($purchaseOrder);
    Gate::before(fn($user, string $ability) => $ability === 'commerce-receivePurchaseOrders' ? false : null);

    getJson(Url::actionUrl('commerce/purchase-orders/prepare-receive-modal', ['purchaseOrderId' => $purchaseOrder->id]))->assertForbidden();
    postJson(Url::actionUrl('commerce/purchase-orders/receive'), [
        'purchaseOrderId' => $purchaseOrder->id,
        'details' => [$purchaseOrder->getDetails()[0]->uid => ['accept' => '1']],
    ])->assertForbidden();

    expect(reloadPurchaseOrder($purchaseOrder)->getTotalReceived())->toBe(0);
});

test('a supplier with an open purchase order can’t be deleted', function() {
    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 1],
    ]);

    // A draft isn't waiting on the supplier yet
    expect(app(Suppliers::class)->hasOpenPurchaseOrders($this->supplier->id))->toBeFalse();

    app(PurchaseOrders::class)->markAsOrdered($purchaseOrder);

    expect(app(Suppliers::class)->deleteSupplierById($this->supplier->id))->toBeFalse()
        ->and(app(Suppliers::class)->getAllSuppliers()->pluck('id'))->toContain($this->supplier->id);

    app(PurchaseOrders::class)->close(reloadPurchaseOrder($purchaseOrder));

    expect(app(Suppliers::class)->deleteSupplierById($this->supplier->id))->toBeTrue()
        ->and(app(Suppliers::class)->getAllSuppliers()->pluck('id'))->not->toContain($this->supplier->id)
        // Existing purchase orders still show their supplier
        ->and(reloadPurchaseOrder($purchaseOrder)->getSupplier()?->name)->toBe('Acme Textiles');
});

test('an incomplete draft can’t be marked as ordered', function() {
    $purchaseOrder = new PurchaseOrder();
    $purchaseOrder->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
    Elements::saveElement($purchaseOrder);

    expect(app(PurchaseOrders::class)->markAsOrdered($purchaseOrder))->toBeFalse()
        ->and($purchaseOrder->getPurchaseOrderStatus())->toBe(PurchaseOrderStatusType::DRAFT)
        ->and(DB::table(Table::INVENTORYTRANSACTIONS)->where('purchaseOrderId', $purchaseOrder->id)->count())->toBe(0);
});

test('saving from the editor accepts the money and date controls’ posted values', function() {
    actingAs(User::find()->admin(true)->one());

    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 2, 'unitCost' => 4],
    ]);
    $detail = $purchaseOrder->getDetails()[0];

    postJson(action([SaveElementController::class, 'store']), [
        'elementType' => PurchaseOrder::class,
        'elementId' => $purchaseOrder->id,
        'siteId' => $purchaseOrder->siteId,
        'currency' => 'USD',
        'shippingCost' => ['value' => '35.00', 'locale' => 'en-US'],
        'taxTotal' => ['value' => '', 'locale' => 'en-US'],
        'expectedDeliveryDate' => ['date' => '2027-01-15', 'time' => '', 'timezone' => 'UTC'],
        'details' => [
            $detail->uid => ['id' => $detail->id, 'uid' => $detail->uid, 'inventoryItemId' => (string)$detail->inventoryItemId, 'quantity' => '24', 'unitCost' => '18.50'],
        ],
    ])->assertOk();

    $saved = reloadPurchaseOrder($purchaseOrder);

    expect($saved->shippingCost)->toBe(35.0)
        ->and($saved->taxTotal)->toBe(0.0)
        ->and($saved->expectedDeliveryDate?->format('Y-m-d'))->toBe('2027-01-15')
        ->and($saved->getTotal())->toBe(24 * 18.5 + 35);
});

test('saving from the editor can’t set the received quantities', function() {
    actingAs(User::find()->admin(true)->one());

    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 5],
    ]);
    $detail = $purchaseOrder->getDetails()[0];

    postJson(action([SaveElementController::class, 'store']), [
        'elementType' => PurchaseOrder::class,
        'elementId' => $purchaseOrder->id,
        'siteId' => $purchaseOrder->siteId,
        'details' => [
            $detail->uid => ['id' => $detail->id, 'uid' => $detail->uid, 'inventoryItemId' => $detail->inventoryItemId, 'quantity' => '5', 'unitCost' => '0', 'quantityAccepted' => '5', 'quantityRejected' => '1'],
        ],
    ])->assertOk();

    expect(reloadPurchaseOrder($purchaseOrder)->getDetails()[0])
        ->quantityAccepted->toBe(0)
        ->quantityRejected->toBe(0);
});

test('a draft with an invalid line can’t be marked as ordered', function() {
    $purchaseOrder = new PurchaseOrder();
    $purchaseOrder->supplierId = $this->supplier->id;
    $purchaseOrder->destinationLocationId = $this->warehouse->id;
    $purchaseOrder->currency = 'USD';
    $purchaseOrder->setDetails([
        ['inventoryItemId' => $this->hoodieVariant->inventoryItemId, 'quantity' => 2, 'unitCost' => -5],
    ]);
    $purchaseOrder->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
    Elements::saveElement($purchaseOrder);

    expect(app(PurchaseOrders::class)->markAsOrdered($purchaseOrder))->toBeFalse()
        ->and(DB::table(Table::INVENTORYTRANSACTIONS)->where('purchaseOrderId', $purchaseOrder->id)->count())->toBe(0);
});

test('receiving keeps lines whose inventory item was deleted', function() {
    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 2],
        ['variant' => $this->tShirtVariant, 'quantity' => 3],
    ]);
    app(PurchaseOrders::class)->markAsOrdered($purchaseOrder);
    [$hoodie, $tShirt] = $purchaseOrder->getDetails();
    DB::table(Table::PURCHASEORDERDETAILS)->where('id', $hoodie->id)->update(['inventoryItemId' => null]);

    app(PurchaseOrders::class)->receive(reloadPurchaseOrder($purchaseOrder), [$tShirt->uid => ['accept' => 3]]);

    expect(DB::table(Table::PURCHASEORDERDETAILS)->where('purchaseOrderId', $purchaseOrder->id)->count())->toBe(2);
});

test('ordering fills in what was left blank from the supplier and numbers the order', function() {
    $this->supplier->shippingCarrier = 'DHL Express';
    $this->supplier->leadTimeDays = 10;
    app(Suppliers::class)->saveSupplier($this->supplier);

    $blank = createDraftPurchaseOrder($this->supplier, $this->warehouse, [['variant' => $this->hoodieVariant, 'quantity' => 1]]);
    $filled = createDraftPurchaseOrder($this->supplier, $this->warehouse, [['variant' => $this->hoodieVariant, 'quantity' => 1]]);
    $filled->reference = 'ACME-7';
    $filled->paymentTerms = 'Prepaid';
    $filled->shippingCarrier = 'FedEx';
    $filled->setExpectedDeliveryDate('2027-03-01');
    Elements::saveElement($filled);
    $incomplete = new PurchaseOrder();
    $incomplete->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
    Elements::saveElement($incomplete);
    $later = createDraftPurchaseOrder($this->supplier, $this->warehouse, [['variant' => $this->tShirtVariant, 'quantity' => 1]]);

    expect(app(PurchaseOrders::class)->markAsOrdered($blank))->toBeTrue()
        ->and(app(PurchaseOrders::class)->markAsOrdered($filled))->toBeTrue()
        // A failed order doesn't use up a number
        ->and(app(PurchaseOrders::class)->markAsOrdered($incomplete))->toBeFalse()
        ->and($incomplete->reference)->toBeNull()
        ->and(app(PurchaseOrders::class)->markAsOrdered($later))->toBeTrue();

    expect(reloadPurchaseOrder($blank))
        ->reference->toBe('PO-0001')
        ->paymentTerms->toBe('Net 30')
        ->shippingCarrier->toBe('DHL Express')
        ->and(reloadPurchaseOrder($blank)->expectedDeliveryDate?->format('Y-m-d'))->toBe(now()->addDays(10)->format('Y-m-d'))
        ->and(reloadPurchaseOrder($filled))
        ->reference->toBe('ACME-7')
        ->paymentTerms->toBe('Prepaid')
        ->shippingCarrier->toBe('FedEx')
        ->and(reloadPurchaseOrder($filled)->expectedDeliveryDate?->format('Y-m-d'))->toBe('2027-03-01')
        ->and(reloadPurchaseOrder($later)->reference)->toBe('PO-0002');
});

test('the editor offers the supplier SKU and unit cost each item was last ordered at from the supplier', function() {
    $order = function(Supplier $supplier, float $unitCost, string $supplierSku, bool $send = true) {
        $purchaseOrder = createDraftPurchaseOrder($supplier, $this->warehouse, [
            ['variant' => $this->hoodieVariant, 'quantity' => 1, 'unitCost' => $unitCost],
        ]);
        $purchaseOrder->getDetails()[0]->supplierSku = $supplierSku;
        Elements::saveElement($purchaseOrder);

        if ($send) {
            app(PurchaseOrders::class)->markAsOrdered($purchaseOrder);
        }
    };

    $order($this->supplier, 10, 'ACME-OLD');
    $order($this->supplier, 12.5, 'ACME-NEW');
    // Not agreed with the supplier yet
    $order($this->supplier, 99, 'ACME-DRAFT', send: false);
    $order(createSupplier('Other Supplier'), 50, 'OTHER');

    expect(app(PurchaseOrders::class)->getLastOrderedTermsBySupplierId($this->supplier->id))->toBe([
        $this->hoodieVariant->id => ['supplierSku' => 'ACME-NEW', 'unitCost' => 12.5],
    ]);
});

test('lines added in the editor are resolved from their variant', function() {
    actingAs(User::find()->admin(true)->one());

    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 2],
    ]);
    $detail = $purchaseOrder->getDetails()[0];

    postJson(action([SaveElementController::class, 'store']), [
        'elementType' => PurchaseOrder::class,
        'elementId' => $purchaseOrder->id,
        'siteId' => $purchaseOrder->siteId,
        'details' => [
            $detail->uid => ['id' => $detail->id, 'uid' => $detail->uid, 'inventoryItemId' => (string)$detail->inventoryItemId, 'quantity' => '2', 'unitCost' => '0'],
            'new-line' => ['id' => null, 'uid' => 'b4c5d6e7-0000-4000-8000-000000000001', 'inventoryItemId' => null, 'variantId' => (string)$this->tShirtVariant->id, 'label' => 'Plain T-Shirt', 'quantity' => '6', 'unitCost' => '3'],
        ],
    ])->assertOk();

    $details = reloadPurchaseOrder($purchaseOrder)->getDetails();

    expect(array_map(fn($detail) => [$detail->inventoryItemId, $detail->quantity], $details))->toBe([
        [$this->hoodieVariant->inventoryItemId, 2],
        [$this->tShirtVariant->inventoryItemId, 6],
    ]);
});

test('a save that started before a receipt can’t restore what the receipt replaced', function() {
    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 4],
    ]);
    app(PurchaseOrders::class)->markAsOrdered($purchaseOrder);

    $stale = reloadPurchaseOrder($purchaseOrder);
    $stale->getDetails();
    app(PurchaseOrders::class)->receive(reloadPurchaseOrder($purchaseOrder), [$stale->getDetails()[0]->uid => ['accept' => 4]]);

    $stale->trackingNumber = '1Z999';
    Elements::saveElement($stale);

    $saved = reloadPurchaseOrder($purchaseOrder);

    expect($saved->getPurchaseOrderStatus())->toBe(PurchaseOrderStatusType::RECEIVED)
        ->and($saved->getDetails()[0]->quantityAccepted)->toBe(4)
        ->and($saved->trackingNumber)->toBe('1Z999');
});

test('an ordered purchase order with several deleted items can still be saved', function() {
    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 2],
        ['variant' => $this->tShirtVariant, 'quantity' => 3],
    ]);
    app(PurchaseOrders::class)->markAsOrdered($purchaseOrder);
    DB::table(Table::PURCHASEORDERDETAILS)->where('purchaseOrderId', $purchaseOrder->id)->update(['inventoryItemId' => null]);

    $saved = reloadPurchaseOrder($purchaseOrder);
    $saved->trackingNumber = '1Z999';

    expect(Elements::saveElement($saved))->toBeTrue();
});

test('a draft can’t be ordered once its supplier or one of its items is deleted', function(string $deleted) {
    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 2],
    ]);

    if ($deleted === 'supplier') {
        app(Suppliers::class)->deleteSupplierById($this->supplier->id);
    } else {
        DB::table(Table::PURCHASEORDERDETAILS)->where('purchaseOrderId', $purchaseOrder->id)->update(['inventoryItemId' => null]);
    }

    $draft = reloadPurchaseOrder($purchaseOrder);

    expect(app(PurchaseOrders::class)->markAsOrdered($draft))->toBeFalse()
        ->and(reloadPurchaseOrder($purchaseOrder)->getPurchaseOrderStatus())->toBe(PurchaseOrderStatusType::DRAFT)
        ->and(DB::table(Table::INVENTORYTRANSACTIONS)->where('purchaseOrderId', $purchaseOrder->id)->count())->toBe(0);
})->with(['supplier', 'item']);

test('the currency must be a supported currency code', function() {
    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 1],
    ]);
    $purchaseOrder->currency = '123';

    expect(Elements::saveElement($purchaseOrder))->toBeFalse()
        ->and($purchaseOrder->errors()->has('currency'))->toBeTrue();
});

test('the expected delivery date keeps its day whatever time zone it’s saved and read in', function() {
    actingAs(User::find()->admin(true)->one());
    Cms::config()->timezone = 'Australia/Sydney';

    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 1],
    ]);

    postJson(action([SaveElementController::class, 'store']), [
        'elementType' => PurchaseOrder::class,
        'elementId' => $purchaseOrder->id,
        'siteId' => $purchaseOrder->siteId,
        'expectedDeliveryDate' => ['date' => '2027-01-15', 'time' => '', 'timezone' => 'Australia/Sydney'],
    ])->assertOk();

    Cms::config()->timezone = 'America/Los_Angeles';
    $saved = reloadPurchaseOrder($purchaseOrder);

    expect($saved->expectedDeliveryDate?->format('Y-m-d'))->toBe('2027-01-15')
        ->and(strip_tags($saved->getAttributeHtml('expectedDeliveryDate')))->toContain('15');
});

test('receiving with a copy loaded before a delivery edit keeps the edit', function() {
    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 4],
    ]);
    app(PurchaseOrders::class)->markAsOrdered($purchaseOrder);

    $stale = reloadPurchaseOrder($purchaseOrder);
    $edited = reloadPurchaseOrder($purchaseOrder);
    $edited->trackingNumber = '1Z999';
    Elements::saveElement($edited);

    app(PurchaseOrders::class)->receive($stale, [$stale->getDetails()[0]->uid => ['accept' => 1]]);

    $saved = reloadPurchaseOrder($purchaseOrder);

    expect($saved->trackingNumber)->toBe('1Z999')
        ->and($saved->getPurchaseOrderStatus())->toBe(PurchaseOrderStatusType::PARTIAL)
        ->and($saved->getDetails()[0]->quantityAccepted)->toBe(1);
});

test('a destination’s deactivation keeps its purchase orders but stops new ones being ordered', function() {
    $other = createPurchaseOrderLocation('overflow');
    $received = createDraftPurchaseOrder($this->supplier, $other, [
        ['variant' => $this->hoodieVariant, 'quantity' => 1],
    ]);
    app(PurchaseOrders::class)->markAsOrdered($received);
    app(PurchaseOrders::class)->receive(reloadPurchaseOrder($received), [$received->getDetails()[0]->uid => ['accept' => 1]]);
    $draft = createDraftPurchaseOrder($this->supplier, $other, [
        ['variant' => $this->hoodieVariant, 'quantity' => 1],
    ]);

    DB::table(Table::INVENTORYLOCATIONS)->where('id', $other->id)->update(['dateDeleted' => now()]);
    app()->forgetInstance(InventoryLocations::class);

    $saved = reloadPurchaseOrder($received);
    $saved->trackingNumber = '1Z999';

    expect($saved->getDestinationLocation()?->id)->toBe($other->id)
        ->and(Elements::saveElement($saved))->toBeTrue()
        ->and(app(PurchaseOrders::class)->markAsOrdered(reloadPurchaseOrder($draft)))->toBeFalse();
});

test('the read-only summary shows the delivery details', function() {
    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 1],
    ]);
    $purchaseOrder->trackingNumber = '1Z999';
    $purchaseOrder->shippingCarrier = 'DHL';

    $html = PurchaseOrderManagementField::renderStaticFieldHtml($purchaseOrder, includeDelivery: true);

    expect($html)->toContain('1Z999')->toContain('DHL')
        ->and(PurchaseOrderManagementField::renderStaticFieldHtml($purchaseOrder))->not->toContain('1Z999');
});

test('suppliers with open purchase orders are found in one query', function() {
    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 1],
    ]);
    $other = createSupplier('Other Supplier');

    expect(app(Suppliers::class)->getSupplierIdsWithOpenPurchaseOrders())->toBe([]);

    app(PurchaseOrders::class)->markAsOrdered($purchaseOrder);

    expect(app(Suppliers::class)->getSupplierIdsWithOpenPurchaseOrders())->toBe([$this->supplier->id])
        ->not->toContain($other->id);
});

test('receiving with a copy loaded before another receipt can’t receive the same units twice', function() {
    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 4],
    ]);
    app(PurchaseOrders::class)->markAsOrdered($purchaseOrder);

    $first = reloadPurchaseOrder($purchaseOrder);
    $second = reloadPurchaseOrder($purchaseOrder);
    $uid = $first->getDetails()[0]->uid;
    $second->getDetails();

    app(PurchaseOrders::class)->receive($first, [$uid => ['accept' => 4]]);

    expect(fn() => app(PurchaseOrders::class)->receive($second, [$uid => ['accept' => 4]]))->toThrow(InvalidArgumentException::class);

    expect(purchaseOrderStock($this->hoodieVariant, $this->warehouse, 'available'))->toBe(2 + 4)
        ->and(reloadPurchaseOrder($purchaseOrder)->getDetails()[0]->quantityAccepted)->toBe(4);
});

test('ordering with a copy loaded before the order was sent does nothing', function() {
    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 4],
    ]);
    $stale = reloadPurchaseOrder($purchaseOrder);

    app(PurchaseOrders::class)->markAsOrdered($purchaseOrder);

    expect(app(PurchaseOrders::class)->markAsOrdered($stale))->toBeFalse()
        ->and(purchaseOrderStock($this->hoodieVariant, $this->warehouse, 'incoming'))->toBe(4);
});

test('ordering with a copy loaded before another edit sends the saved draft', function() {
    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $this->warehouse, [
        ['variant' => $this->hoodieVariant, 'quantity' => 4],
    ]);
    $stale = reloadPurchaseOrder($purchaseOrder);
    $stale->getDetails();

    $edited = reloadPurchaseOrder($purchaseOrder);
    $detail = $edited->getDetails()[0];
    $detail->quantity = 9;
    $edited->setDetails([$detail]);
    Elements::saveElement($edited);

    expect(app(PurchaseOrders::class)->markAsOrdered($stale))->toBeTrue()
        ->and(purchaseOrderStock($this->hoodieVariant, $this->warehouse, 'incoming'))->toBe(9)
        ->and(reloadPurchaseOrder($purchaseOrder)->getDetails()[0]->quantity)->toBe(9);
});

test('a location with stock incoming for a trashed variant can’t be deactivated', function() {
    $other = createPurchaseOrderLocation('overflow');
    $purchaseOrder = createDraftPurchaseOrder($this->supplier, $other, [
        ['variant' => $this->hoodieVariant, 'quantity' => 3],
    ]);
    app(PurchaseOrders::class)->markAsOrdered($purchaseOrder);
    Elements::deleteElement($this->hoodieVariant);

    $deactivate = new DeactivateInventoryLocation([
        'inventoryLocation' => $other,
        'destinationInventoryLocation' => $this->warehouse,
    ]);

    expect($deactivate->hasOutStandingIncomingStock())->toBeTrue();
});

test('a posted form can’t mark its save as a workflow change', function() {
    $purchaseOrder = new PurchaseOrder();
    $purchaseOrder->setAttributesFromRequest(['savingWorkflowChange' => true, 'trackingNumber' => '1Z999']);

    expect($purchaseOrder->savingWorkflowChange)->toBeFalse()
        ->and($purchaseOrder->trackingNumber)->toBe('1Z999');
});

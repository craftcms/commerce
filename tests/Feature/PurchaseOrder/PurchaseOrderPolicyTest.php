<?php

declare(strict_types=1);

use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\UserPermissions;
use CraftCms\Commerce\PurchaseOrder\Elements\PurchaseOrder;
use CraftCms\Commerce\PurchaseOrder\Enums\PurchaseOrderStatusType;
use Illuminate\Support\Facades\Gate;

/**
 * @param string[] $permissions
 */
function grantPurchaseOrderPolicyTestPermissions(array $permissions): User
{
    $mock = Mockery::mock(UserPermissions::class)->makePartial();
    $mock->shouldReceive('doesUserHavePermission')
        ->andReturnUsing(fn(int $userId, string $permission): bool => in_array($permission, $permissions, true));
    app()->instance(UserPermissions::class, $mock);

    $user = new User();
    $user->id = 1;

    return $user;
}

function purchaseOrderPolicyTestPurchaseOrder(PurchaseOrderStatusType $status): PurchaseOrder
{
    $purchaseOrder = new PurchaseOrder();
    $purchaseOrder->id = 100;
    $purchaseOrder->setPurchaseOrderStatus($status);

    return $purchaseOrder;
}

test('a user without the manage purchase orders permission can’t view or save', function() {
    $user = grantPurchaseOrderPolicyTestPermissions(['commerce-receivePurchaseOrders']);
    $purchaseOrder = purchaseOrderPolicyTestPurchaseOrder(PurchaseOrderStatusType::ORDERED);

    expect($purchaseOrder->canView($user))->toBeFalse()
        ->and($purchaseOrder->canSave($user))->toBeFalse()
        ->and(Gate::forUser($user)->allows('receive', $purchaseOrder))->toBeFalse();
});

test('only drafts can be deleted', function(PurchaseOrderStatusType $status, bool $deletable) {
    $user = grantPurchaseOrderPolicyTestPermissions(['commerce-managePurchaseOrders']);

    expect(purchaseOrderPolicyTestPurchaseOrder($status)->canDelete($user))->toBe($deletable);
})->with([
    [PurchaseOrderStatusType::DRAFT, true],
    [PurchaseOrderStatusType::ORDERED, false],
    [PurchaseOrderStatusType::PARTIAL, false],
    [PurchaseOrderStatusType::RECEIVED, false],
    [PurchaseOrderStatusType::CLOSED, false],
]);

test('receiving needs both permissions and an order waiting on a delivery', function(array $permissions, PurchaseOrderStatusType $status, bool $allowed) {
    $user = grantPurchaseOrderPolicyTestPermissions($permissions);

    expect(Gate::forUser($user)->allows('receive', purchaseOrderPolicyTestPurchaseOrder($status)))->toBe($allowed);
})->with([
    'manage only' => [['commerce-managePurchaseOrders'], PurchaseOrderStatusType::ORDERED, false],
    'both, ordered' => [['commerce-managePurchaseOrders', 'commerce-receivePurchaseOrders'], PurchaseOrderStatusType::ORDERED, true],
    'both, partial' => [['commerce-managePurchaseOrders', 'commerce-receivePurchaseOrders'], PurchaseOrderStatusType::PARTIAL, true],
    'both, draft' => [['commerce-managePurchaseOrders', 'commerce-receivePurchaseOrders'], PurchaseOrderStatusType::DRAFT, false],
    'both, closed' => [['commerce-managePurchaseOrders', 'commerce-receivePurchaseOrders'], PurchaseOrderStatusType::CLOSED, false],
]);

test('purchase orders can never be duplicated or have drafts created', function() {
    $user = grantPurchaseOrderPolicyTestPermissions([]);
    $user->admin = true;
    $purchaseOrder = purchaseOrderPolicyTestPurchaseOrder(PurchaseOrderStatusType::DRAFT);

    expect($purchaseOrder->canDuplicate($user))->toBeFalse()
        ->and($purchaseOrder->canCreateDrafts($user))->toBeFalse();
});

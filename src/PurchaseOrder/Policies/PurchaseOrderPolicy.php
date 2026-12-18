<?php

declare(strict_types=1);

namespace CraftCms\Commerce\PurchaseOrder\Policies;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Policies\ElementPolicy;
use CraftCms\Cms\User\Contracts\CraftUser;
use CraftCms\Commerce\PurchaseOrder\Elements\PurchaseOrder;
use Override;

/**
 * Users with “Manage purchase orders” can view and edit purchase orders and delete drafts. Receiving stock
 * against an order also needs “Receive purchase orders”, so the people who place orders and the people who
 * check deliveries in can be kept apart.
 */
class PurchaseOrderPolicy extends ElementPolicy
{
    public function view(CraftUser $user, PurchaseOrder $purchaseOrder): bool
    {
        return $user->can('commerce-managePurchaseOrders');
    }

    public function save(CraftUser $user, PurchaseOrder $purchaseOrder): bool
    {
        return $user->can('commerce-managePurchaseOrders');
    }

    public function delete(CraftUser $user, PurchaseOrder $purchaseOrder): bool
    {
        return $purchaseOrder->isDraft() && $user->can('commerce-managePurchaseOrders');
    }

    public function receive(CraftUser $user, PurchaseOrder $purchaseOrder): bool
    {
        return $purchaseOrder->canBeReceived()
            && $user->can('commerce-managePurchaseOrders')
            && $user->can('commerce-receivePurchaseOrders');
    }

    public function duplicate(CraftUser $user, PurchaseOrder $purchaseOrder): bool
    {
        return false;
    }

    public function createDrafts(CraftUser $user, PurchaseOrder $purchaseOrder): bool
    {
        return false;
    }

    #[Override]
    protected function shouldCheckSiteAuthorization(ElementInterface $element): bool
    {
        return false;
    }
}

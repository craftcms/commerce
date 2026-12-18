<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Http\ViewModels;

use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Http\Requests\ElementIndexRequest;
use CraftCms\Cms\Http\ViewModels\ContentIndexViewModel;
use CraftCms\Cms\Support\Url;
use CraftCms\Commerce\PurchaseOrder\Elements\PurchaseOrder;
use Illuminate\Support\Facades\Gate;
use Override;

use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\t;

/**
 * The Inertia payload for the purchase orders index (`commerce::inventory/purchase-orders/Index`).
 */
class PurchaseOrderIndexViewModel extends ContentIndexViewModel
{
    public function __construct(ElementIndexRequest $request)
    {
        parent::__construct(PurchaseOrder::class, $request);
    }

    #[Override]
    public function indexUrl(): string
    {
        return Url::cpUrl('commerce/inventory/purchase-orders');
    }

    public function newPurchaseOrderUrl(): ?string
    {
        if (!Gate::allows('save', new PurchaseOrder())) {
            return null;
        }

        return Url::actionUrl('commerce/purchase-orders/create');
    }

    public function newPurchaseOrderLabel(): string
    {
        return t('New purchase order', category: 'commerce');
    }

    public function suppliersUrl(): ?string
    {
        if (!currentUserElement()?->can('commerce-managePurchaseOrders')) {
            return null;
        }

        return Url::cpUrl('commerce/inventory/purchase-orders/suppliers');
    }

    public function suppliersLabel(): string
    {
        return t('Suppliers', category: 'commerce');
    }

    /**
     * @return list<ActionItem|array<string, mixed>>
     */
    #[Override]
    public function crumbs(): array
    {
        return [
            new ActionItem()->label(t('Commerce', category: 'commerce'))->href(Url::cpUrl('commerce')),
            ...parent::crumbs(),
        ];
    }
}

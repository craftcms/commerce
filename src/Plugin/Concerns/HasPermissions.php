<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Plugin\Concerns;

use CraftCms\Cms\User\Data\Permission;
use CraftCms\Commerce\Product\Elements\Product;
use CraftCms\Commerce\Product\Policies\ProductPolicy;
use CraftCms\Commerce\Product\ProductType\ProductTypes;
use CraftCms\Commerce\Product\Variant\Elements\Variant;
use CraftCms\Commerce\Product\Variant\Policies\VariantPolicy;
use CraftCms\Commerce\PurchaseOrder\Elements\PurchaseOrder;
use CraftCms\Commerce\PurchaseOrder\Policies\PurchaseOrderPolicy;
use CraftCms\Commerce\Transfer\Elements\Transfer;
use CraftCms\Commerce\Transfer\Policies\TransferPolicy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Override;

use function CraftCms\Cms\t;

trait HasPermissions
{
    private function registerPolicies(): void
    {
        Gate::policy(Product::class, ProductPolicy::class);
        Gate::policy(Transfer::class, TransferPolicy::class);
        Gate::policy(PurchaseOrder::class, PurchaseOrderPolicy::class);
        Gate::policy(Variant::class, VariantPolicy::class);
    }

    #[Override]
    protected function getPermissions(): array
    {
        return [
            ...$this->productTypePermissions(),
            new Permission(
                key: 'commerce-manageOrders',
                label: t('Manage orders', category: 'commerce'),
                nested: new Collection([
                    new Permission(key: 'commerce-editOrders', label: t('Edit orders', category: 'commerce')),
                    new Permission(key: 'commerce-deleteOrders', label: t('Delete orders', category: 'commerce')),
                    new Permission(key: 'commerce-capturePayment', label: t('Capture payment', category: 'commerce')),
                    new Permission(key: 'commerce-refundPayment', label: t('Refund payment', category: 'commerce')),
                ]),
            ),
            new Permission(
                key: 'commerce-manageInventoryStockLevels',
                label: t('Manage inventory stock levels', category: 'commerce'),
            ),
            new Permission(
                key: 'commerce-manageInventoryLocations',
                label: t('Manage inventory locations', category: 'commerce'),
            ),
            new Permission(
                key: 'commerce-manageInventoryTransfers',
                label: t('Manage inventory transfers', category: 'commerce'),
            ),
            new Permission(
                key: 'commerce-managePurchaseOrders',
                label: t('Manage purchase orders', category: 'commerce'),
                info: t('Allows creating, editing, ordering and closing purchase orders, and managing suppliers.', category: 'commerce'),
                nested: new Collection([
                    new Permission(
                        key: 'commerce-receivePurchaseOrders',
                        label: t('Receive purchase orders', category: 'commerce'),
                        info: t('Allows accepting and rejecting delivered stock against a purchase order.', category: 'commerce'),
                    ),
                ]),
            ),
            new Permission(
                key: 'commerce-manageStoreSettings',
                label: t('Manage store settings', category: 'commerce'),
                nested: new Collection([
                    new Permission(key: 'commerce-manageGeneralStoreSettings', label: t('Manage general store settings', category: 'commerce')),
                    new Permission(key: 'commerce-managePaymentCurrencies', label: t('Manage payment currencies', category: 'commerce')),
                    new Permission(key: 'commerce-manageShipping', label: t('Manage shipping', category: 'commerce')),
                    new Permission(key: 'commerce-manageTaxes', label: t('Manage taxes', category: 'commerce')),
                    new Permission(
                        key: 'commerce-managePromotions',
                        label: t('Manage promotions', category: 'commerce'),
                        nested: new Collection([
                            new Permission(key: 'commerce-editSales', label: t('Edit sales', category: 'commerce')),
                            new Permission(key: 'commerce-createSales', label: t('Create sales', category: 'commerce')),
                            new Permission(key: 'commerce-deleteSales', label: t('Delete sales', category: 'commerce')),
                            new Permission(key: 'commerce-editCatalogPricingRules', label: t('Edit catalog pricing rules', category: 'commerce')),
                            new Permission(key: 'commerce-createCatalogPricingRules', label: t('Create catalog pricing rules', category: 'commerce')),
                            new Permission(key: 'commerce-deleteCatalogPricingRules', label: t('Delete catalog pricing rules', category: 'commerce')),
                            new Permission(key: 'commerce-editDiscounts', label: t('Edit discounts', category: 'commerce')),
                            new Permission(key: 'commerce-createDiscounts', label: t('Create discounts', category: 'commerce')),
                            new Permission(key: 'commerce-deleteDiscounts', label: t('Delete discounts', category: 'commerce')),
                        ]),
                    ),
                ]),
            ),
            new Permission(
                key: 'commerce-manageDonationSettings',
                label: t('Manage donation settings', category: 'commerce'),
            ),
        ];
    }

    /**
     * @return Permission[]
     */
    private function productTypePermissions(): array
    {
        $productTypes = app(ProductTypes::class)->getAllProductTypes();

        if (empty($productTypes)) {
            return [];
        }

        $pluralType = Product::pluralLowerDisplayName();

        return array_map(fn($productType) => new Permission(
            key: "commerce-viewProductType:$productType->uid",
            label: t('View {type}', ['type' => $pluralType], category: 'app'),
            info: t('Allows viewing existing {type} and creating drafts for them.', ['type' => $pluralType], category: 'app'),
            nested: new Collection([
                new Permission(
                    key: "commerce-createProductType:$productType->uid",
                    label: ucfirst(t('Create {type}', ['type' => $pluralType], category: 'app')),
                    info: t('Allows creating drafts of new {type}.', ['type' => $pluralType], category: 'app'),
                ),
                new Permission(
                    key: "commerce-saveProductType:$productType->uid",
                    label: ucfirst(t('Save {type}', ['type' => $pluralType], category: 'app')),
                    info: t('Allows fully saving canonical {type} (directly or by applying drafts).', ['type' => $pluralType], category: 'app'),
                ),
                new Permission(
                    key: "commerce-deleteProductType:$productType->uid",
                    label: ucfirst(t('Delete {type}', ['type' => $pluralType], category: 'app')),
                    info: t('Allows deleting {type} for all sites.', ['type' => $pluralType], category: 'app'),
                ),
            ]),
        ), $productTypes);
    }
}

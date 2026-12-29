<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Ui\Controls;

use CraftCms\Cms\Ui\ControlPayload;
use CraftCms\Cms\Ui\Controls\Control;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Commerce\Product\Variant\Elements\Variant;
use Override;

use function CraftCms\Cms\t;

/**
 * Edits a draft purchase order's items: one row per inventory item with the supplier's SKU, the quantity and the
 * unit cost, plus an “Add items” button that picks variants in the element selector modal.
 *
 * A line added in the editor posts the `variantId` picked for it, which the purchase order resolves to its
 * inventory item.
 *
 * The value is keyed by detail UID — `{uid: {id, uid, inventoryItemId, supplierSku, quantity, unitCost}}` — the
 * shape {@see \CraftCms\Commerce\PurchaseOrder\Elements\PurchaseOrder::setDetails()} takes.
 */
class PurchaseOrderDetails extends Control
{
    /** @var array<int|string, string> */
    private array $itemsHtml = [];

    /** @var array<int|string, string> */
    private array $itemLabels = [];

    /** @var list<int> */
    private array $listedVariantIds = [];

    /** @var array<int, array{supplierSku: ?string, unitCost: float}> */
    private array $lastOrderedTerms = [];

    private string $currency = 'USD';

    public static function renderHtml(ControlPayload $control, mixed $value, array $attributes, UiHtmlRenderer $renderer): string
    {
        return '';
    }

    public function component(): string
    {
        return 'commerce:purchase-order-details';
    }

    /**
     * @param array<int|string, string> $itemsHtml Each line's item chip HTML, keyed by line UID.
     */
    public function itemsHtml(array $itemsHtml): static
    {
        $this->itemsHtml = $itemsHtml;

        return $this;
    }

    /**
     * @param array<int|string, string> $itemLabels Each line's inventory item SKU, keyed by line UID, for the inputs' labels.
     */
    public function itemLabels(array $itemLabels): static
    {
        $this->itemLabels = $itemLabels;

        return $this;
    }

    /**
     * @param list<int> $listedVariantIds The variants already listed, which can't be picked again.
     */
    public function listedVariantIds(array $listedVariantIds): static
    {
        $this->listedVariantIds = $listedVariantIds;

        return $this;
    }

    /**
     * @param array<int, array{supplierSku: ?string, unitCost: float}> $lastOrderedTerms The supplier SKU and unit cost each
     *     variant was last ordered at from the purchase order's supplier, keyed by variant ID. Lines added for those
     *     variants start with them.
     */
    public function lastOrderedTerms(array $lastOrderedTerms): static
    {
        $this->lastOrderedTerms = $lastOrderedTerms;

        return $this;
    }

    public function currency(string $currency): static
    {
        $this->currency = $currency;

        return $this;
    }

    #[Override]
    public function emptyValue(): mixed
    {
        return [];
    }

    #[Override]
    public function props(mixed $value = null): array
    {
        return [
            'itemsHtml' => $this->itemsHtml,
            'itemLabels' => $this->itemLabels,
            'listedVariantIds' => $this->listedVariantIds,
            'lastOrderedTerms' => array_map(
                fn(int $variantId, array $terms) => ['variantId' => $variantId] + $terms,
                array_keys($this->lastOrderedTerms),
                $this->lastOrderedTerms,
            ),
            'variantType' => Variant::class,
            'currency' => $this->currency,
            'labels' => [
                'item' => t('Inventory Item', category: 'commerce'),
                'supplierSku' => t('Supplier SKU', category: 'commerce'),
                'quantity' => t('Quantity', category: 'commerce'),
                'unitCost' => t('Unit Cost', category: 'commerce'),
                'lineTotal' => t('Total', category: 'commerce'),
                'subtotal' => t('Subtotal', category: 'commerce'),
                'add' => t('Add items', category: 'commerce'),
                'remove' => t('Delete'),
            ],
        ];
    }
}

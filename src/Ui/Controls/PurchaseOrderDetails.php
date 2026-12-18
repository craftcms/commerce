<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Ui\Controls;

use CraftCms\Cms\Ui\ControlPayload;
use CraftCms\Cms\Ui\Controls\Control;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use Override;

use function CraftCms\Cms\t;

/**
 * Edits a draft purchase order's items: one row per inventory item with the supplier's SKU, the quantity and the
 * unit cost, plus an “Add an item” picker.
 *
 * The value is keyed by detail UID — `{uid: {id, uid, inventoryItemId, supplierSku, quantity, unitCost}}` — the
 * shape {@see \CraftCms\Commerce\PurchaseOrder\Elements\PurchaseOrder::setDetails()} takes.
 */
class PurchaseOrderDetails extends Control
{
    /** @var array<int|string, string> */
    private array $itemsHtml = [];

    /** @var list<array{label: string, value: string, disabled: bool}> */
    private array $options = [];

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
     * @param array<int|string, string> $itemsHtml Each inventory item's chip HTML, keyed by inventory item ID.
     */
    public function itemsHtml(array $itemsHtml): static
    {
        $this->itemsHtml = $itemsHtml;

        return $this;
    }

    /**
     * @param list<array{label: string, value: string, disabled: bool}> $options The items that can be added.
     */
    public function options(array $options): static
    {
        $this->options = $options;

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
            'options' => $this->options,
            'currency' => $this->currency,
            'labels' => [
                'item' => t('Inventory Item', category: 'commerce'),
                'supplierSku' => t('Supplier SKU', category: 'commerce'),
                'quantity' => t('Quantity', category: 'commerce'),
                'unitCost' => t('Unit Cost', category: 'commerce'),
                'lineTotal' => t('Total', category: 'commerce'),
                'subtotal' => t('Subtotal', category: 'commerce'),
                'add' => t('Add an item', category: 'commerce'),
                'select' => t('Select an item', category: 'commerce'),
                'remove' => t('Delete'),
            ],
        ];
    }
}

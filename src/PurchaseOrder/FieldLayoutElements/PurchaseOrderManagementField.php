<?php

declare(strict_types=1);

namespace CraftCms\Commerce\PurchaseOrder\FieldLayoutElements;

use CraftCms\Cms\Cp\Html\ElementHtml;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\FieldLayout\FieldLayoutElementContext;
use CraftCms\Cms\FieldLayout\LayoutElements\BaseNativeField;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\DateTime;
use CraftCms\Cms\Ui\Controls\Money;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Controls\Textarea;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Enums\FieldWidth;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Nodes\TemplateContent;
use CraftCms\Commerce\Helpers\Currency;
use CraftCms\Commerce\Inventory\Data\InventoryLocation;
use CraftCms\Commerce\Inventory\InventoryLocations;
use CraftCms\Commerce\Payment\Currencies;
use CraftCms\Commerce\PurchaseOrder\Data\Supplier;
use CraftCms\Commerce\PurchaseOrder\Elements\PurchaseOrder;
use CraftCms\Commerce\PurchaseOrder\PurchaseOrders;
use CraftCms\Commerce\PurchaseOrder\Suppliers;
use CraftCms\Commerce\Store\Stores;
use CraftCms\Commerce\Ui\Controls\PurchaseOrderDetails;
use DateTimeInterface;
use InvalidArgumentException;
use Override;

use function CraftCms\Cms\t;

/**
 * Manages a purchase order from its field layout: the supplier, destination, costs and items while it's a
 * draft, and its delivery details and receiving progress once it's been ordered.
 */
class PurchaseOrderManagementField extends BaseNativeField
{
    #[Override]
    public bool $mandatory = true;

    #[Override]
    public ?string $label = '__blank__';

    #[Override]
    public bool $required = true;

    #[Override]
    public string $attribute = 'purchase-order-management';

    #[Override]
    public function uiNode(FieldLayoutElementContext $context): ?Node
    {
        $purchaseOrder = $context->element;

        if (!$purchaseOrder instanceof PurchaseOrder) {
            throw new InvalidArgumentException('PurchaseOrderManagementField can only be used in purchase order field layouts.');
        }

        $uid = $this->uid ?? $this->attribute;
        $editable = $context->mode === ControlMode::Editable;

        if (!$editable) {
            return TemplateContent::make($uid, self::renderStaticFieldHtml($purchaseOrder, includeDelivery: true))->trusted();
        }

        $deliveryFields = self::deliveryFields($purchaseOrder, $purchaseOrder->isDraft() ? $purchaseOrder->getSupplier() : null);

        if (!$purchaseOrder->isDraft()) {
            // Once ordered, only the delivery details can change; the items and costs are what was agreed.
            return Group::make($uid, [
                ...$deliveryFields,
                // Generated here with every value escaped, so it can keep the item chips and table styles
                TemplateContent::make("$uid-summary", self::renderStaticFieldHtml($purchaseOrder))->trusted(),
            ]);
        }

        $suppliers = app(Suppliers::class)->getAllSuppliers();
        $locations = app(InventoryLocations::class)->getAllInventoryLocations();
        $supplier = $purchaseOrder->getSupplier();
        $currency = $purchaseOrder->currency
            ?? $supplier->currency
            ?? app(Stores::class)->getPrimaryStore()?->getCurrency()?->getCode()
            ?? 'USD';
        $destinationLocationId = $purchaseOrder->destinationLocationId ?? $locations->first()?->id;

        $supplierField = Field::make(
            t('Supplier', category: 'commerce'),
            Choice::make('supplierId')
                ->options($suppliers->map(fn(Supplier $s) => ['label' => $s->name, 'value' => (string)$s->id])->values()->all())
                ->placeholder(t('Select a supplier', category: 'commerce'))
                ->value($purchaseOrder->supplierId !== null ? (string)$purchaseOrder->supplierId : null)
                ->reactive(),
        )->width(FieldWidth::Half)->required();

        if ($suppliers->isEmpty()) {
            $supplierField->warning(
                t('There aren’t any suppliers yet.', category: 'commerce') . ' ' .
                Html::a(t('Add a supplier', category: 'commerce'), Url::cpUrl('commerce/inventory/purchase-orders/suppliers/new'), ['class' => 'go']),
            );
        }

        // The editor keeps the currency it shows when the supplier changes, so a mismatch is flagged instead
        $currencyField = Field::make(
            t('Currency', category: 'commerce'),
            Choice::make('currency')
                ->options(app(Currencies::class)->getAllCurrenciesList())
                ->value($currency)
                ->reactive(),
        )->width(FieldWidth::Quarter)->required();

        if ($supplier?->currency && $supplier->currency !== $purchaseOrder->currency) {
            $currencyField->warning(t('{supplier} bills in {currency}.', [
                'supplier' => $supplier->name,
                'currency' => $supplier->currency,
            ], category: 'commerce'));
        }

        return Group::make($uid, [
            $supplierField,
            Field::make(
                t('Destination', category: 'commerce'),
                Choice::make('destinationLocationId')
                    ->options($locations
                        ->map(fn(InventoryLocation $location) => ['label' => $location->getUiLabel(), 'value' => (string)$location->id])
                        ->values()
                        ->all())
                    ->value($destinationLocationId !== null ? (string)$destinationLocationId : null),
            )->width(FieldWidth::Half)->required(),
            $currencyField,
            Field::make(
                t('Reference', category: 'commerce'),
                Text::make('reference')->value($purchaseOrder->reference)
                    ->placeholder(t('Numbered when ordered', category: 'commerce')),
            )->width(FieldWidth::Quarter),
            Field::make(
                t('Payment Terms', category: 'commerce'),
                Text::make('paymentTerms')->value($purchaseOrder->paymentTerms)
                    ->placeholder($supplier?->paymentTerms ?: t('e.g. Net 30', category: 'commerce')),
            )->width(FieldWidth::Half),
            ...$deliveryFields,
            Field::make(
                t('Items', category: 'commerce'),
                PurchaseOrderDetails::make('details')
                    ->value(self::detailsValue($purchaseOrder))
                    ->itemsHtml(self::detailsItemsHtml($purchaseOrder))
                    ->itemLabels(self::detailsItemLabels($purchaseOrder))
                    ->listedVariantIds(self::listedVariantIds($purchaseOrder))
                    ->lastOrderedTerms($supplier ? app(PurchaseOrders::class)->getLastOrderedTermsBySupplierId($supplier->id) : [])
                    ->currency($currency)
                    ->reactive(),
            )->required(),
            Field::make(
                t('Shipping Cost', category: 'commerce'),
                Money::make('shippingCost')->currency($currency)->value($purchaseOrder->shippingCost),
            )->width(FieldWidth::Half),
            Field::make(
                t('Tax', category: 'commerce'),
                Money::make('taxTotal')->currency($currency)->value($purchaseOrder->taxTotal),
            )->width(FieldWidth::Half),
        ]);
    }

    protected function inputHtml(?ElementInterface $element = null, bool $static = false): ?string
    {
        if (!$element instanceof PurchaseOrder) {
            throw new InvalidArgumentException('PurchaseOrderManagementField can only be used in purchase order field layouts.');
        }

        return self::renderStaticFieldHtml($element, includeDelivery: true);
    }

    /**
     * Fields that stay editable after the order has been sent, since they describe the delivery.
     *
     * @return list<Node>
     */
    private static function deliveryFields(PurchaseOrder $purchaseOrder, ?Supplier $supplier): array
    {
        $expected = $purchaseOrder->expectedDeliveryDate;

        $expectedField = Field::make(
            t('Expected Delivery', category: 'commerce'),
            DateTime::make('expectedDeliveryDate')->value(self::dateValue($expected)),
        )->width(FieldWidth::Quarter);

        if ($supplier?->leadTimeDays !== null) {
            $expectedField->tip(t('Defaults to {num, plural, =1{1 day} other{# days}} after ordering.', ['num' => $supplier->leadTimeDays], category: 'commerce'));
        }

        return [
            $expectedField,
            Field::make(
                t('Shipping Carrier', category: 'commerce'),
                Text::make('shippingCarrier')->value($purchaseOrder->shippingCarrier)
                    ->placeholder($supplier?->shippingCarrier),
            )->width(FieldWidth::Quarter),
            Field::make(
                t('Tracking Number', category: 'commerce'),
                Text::make('trackingNumber')->value($purchaseOrder->trackingNumber),
            )->width(FieldWidth::Half),
            Field::make(
                t('Note to Supplier', category: 'commerce'),
                Textarea::make('supplierNote')->rows(2)->value($purchaseOrder->supplierNote),
            ),
        ];
    }

    /** @return array{date: string, time: string, timezone: string}|array{} */
    private static function dateValue(?DateTimeInterface $date): array
    {
        if ($date === null) {
            return [];
        }

        return [
            'date' => $date->format('Y-m-d'),
            'time' => '',
            'timezone' => $date->getTimezone()->getName(),
        ];
    }

    /**
     * @return array<string, array{id: ?int, uid: string, inventoryItemId: ?int, supplierSku: ?string, quantity: int, unitCost: float}>
     */
    private static function detailsValue(PurchaseOrder $purchaseOrder): array
    {
        $value = [];

        foreach ($purchaseOrder->getDetails() as $detail) {
            // The chips and labels are keyed by UID too, so they follow a line the editor added
            $uid = $detail->uid ??= (string)Str::uuid();
            $value[$uid] = [
                'id' => $detail->id,
                'uid' => $uid,
                'inventoryItemId' => $detail->inventoryItemId,
                'supplierSku' => $detail->supplierSku,
                'quantity' => $detail->quantity,
                'unitCost' => $detail->unitCost,
            ];
        }

        return $value;
    }

    /** @return array<string, string> Each line's item chip HTML, keyed by line UID */
    private static function detailsItemsHtml(PurchaseOrder $purchaseOrder): array
    {
        $html = [];

        foreach ($purchaseOrder->getDetails() as $detail) {
            $purchasable = $detail->getInventoryItem()?->getPurchasable();
            $html[(string)$detail->uid] = $purchasable
                ? app(ElementHtml::class)->elementChipHtml($purchasable)
                : e($detail->inventoryItemDescription);
        }

        return $html;
    }

    /** @return array<string, string> Each line's inventory item SKU, keyed by line UID */
    private static function detailsItemLabels(PurchaseOrder $purchaseOrder): array
    {
        $labels = [];

        foreach ($purchaseOrder->getDetails() as $detail) {
            $labels[(string)$detail->uid] = $detail->getInventoryItem()?->getSku() ?: $detail->inventoryItemDescription;
        }

        return $labels;
    }

    /** @return list<int> The variants already listed, which can't be added again */
    private static function listedVariantIds(PurchaseOrder $purchaseOrder): array
    {
        $ids = [];

        foreach ($purchaseOrder->getDetails() as $detail) {
            if ($inventoryItem = $detail->getInventoryItem()) {
                $ids[] = $inventoryItem->purchasableId;
            }
        }

        return $ids;
    }

    /**
     * @param bool $includeDelivery Whether to show the delivery details, for users who can't edit them, such as receivers.
     */
    public static function renderStaticFieldHtml(PurchaseOrder $purchaseOrder, bool $includeDelivery = false): string
    {
        $currency = $purchaseOrder->currency;
        $money = fn(float $amount) => $currency ? Currency::formatAsCurrency($amount, $currency) : (string)$amount;

        $supplier = $purchaseOrder->getSupplier();
        $destination = $purchaseOrder->getDestinationLocation();
        $summary = Html::tag('table',
            Html::tag('thead', Html::tag('tr',
                Html::tag('th', t('Supplier', category: 'commerce')) .
                Html::tag('th', t('Destination', category: 'commerce')) .
                Html::tag('th', t('Currency', category: 'commerce')) .
                Html::tag('th', t('Payment Terms', category: 'commerce'))
            )) .
            Html::tag('tbody', Html::tag('tr',
                Html::tag('td', Html::encode($supplier->name ?? '')) .
                Html::tag('td', Html::encode($destination?->getUiLabel() ?? '')) .
                Html::tag('td', Html::encode($currency ?? '')) .
                Html::tag('td', Html::encode($purchaseOrder->paymentTerms ?? ''))
            )),
            ['class' => 'data fullwidth'],
        );

        $rows = '';
        foreach ($purchaseOrder->getDetails() as $detail) {
            $purchasable = $detail->getInventoryItem()?->getPurchasable();
            $itemHtml = $purchasable
                ? app(ElementHtml::class)->elementChipHtml($purchasable)
                : Html::tag('span', Html::encode($detail->inventoryItemDescription));

            $rows .= Html::tag('tr',
                Html::tag('td', $itemHtml) .
                Html::tag('td', Html::encode($detail->supplierSku ?? '')) .
                Html::tag('td', $money($detail->unitCost), ['class' => 'rightalign']) .
                Html::tag('td', (string)$detail->quantityAccepted, ['class' => 'rightalign']) .
                Html::tag('td', (string)$detail->quantityRejected, ['class' => 'rightalign']) .
                Html::tag('td', $detail->getReceived() . '/' . $detail->quantity, ['class' => 'rightalign']) .
                Html::tag('td', $money($detail->getLineTotal()), ['class' => 'rightalign'])
            );
        }

        $totalRow = fn(string $label, string $value) => Html::tag('tr',
            Html::tag('td', '', ['colspan' => 5]) .
            Html::tag('th', $label, ['class' => 'rightalign']) .
            Html::tag('td', $value, ['class' => 'rightalign'])
        );

        $table = Html::tag('table',
            Html::tag('thead', Html::tag('tr',
                Html::tag('th', t('Inventory Item', category: 'commerce')) .
                Html::tag('th', t('Supplier SKU', category: 'commerce')) .
                Html::tag('th', t('Unit Cost', category: 'commerce'), ['class' => 'rightalign']) .
                Html::tag('th', t('Accepted', category: 'commerce'), ['class' => 'rightalign']) .
                Html::tag('th', t('Rejected', category: 'commerce'), ['class' => 'rightalign']) .
                Html::tag('th', t('Received', category: 'commerce'), ['class' => 'rightalign']) .
                Html::tag('th', t('Total', category: 'commerce'), ['class' => 'rightalign'])
            )) .
            Html::tag('tbody',
                $rows .
                $totalRow(t('Subtotal', category: 'commerce'), $money($purchaseOrder->getSubtotal())) .
                $totalRow(t('Shipping', category: 'commerce'), $money($purchaseOrder->shippingCost)) .
                $totalRow(t('Tax', category: 'commerce'), $money($purchaseOrder->taxTotal)) .
                $totalRow(t('Total', category: 'commerce'), Html::tag('strong', $money($purchaseOrder->getTotal())))
            ),
            ['class' => 'data fullwidth'],
        );

        $delivery = '';
        if ($includeDelivery) {
            $expected = $purchaseOrder->expectedDeliveryDate;
            $delivery = Html::tag('table',
                Html::tag('thead', Html::tag('tr',
                    Html::tag('th', t('Expected Delivery', category: 'commerce')) .
                    Html::tag('th', t('Shipping Carrier', category: 'commerce')) .
                    Html::tag('th', t('Tracking Number', category: 'commerce')) .
                    Html::tag('th', t('Note to Supplier', category: 'commerce'))
                )) .
                Html::tag('tbody', Html::tag('tr',
                    Html::tag('td', Html::encode($expected?->format('Y-m-d') ?? '')) .
                    Html::tag('td', Html::encode($purchaseOrder->shippingCarrier ?? '')) .
                    Html::tag('td', Html::encode($purchaseOrder->trackingNumber ?? '')) .
                    Html::tag('td', Html::encode($purchaseOrder->supplierNote ?? ''))
                )),
                ['class' => 'data fullwidth'],
            ) . Html::tag('hr');
        }

        // The CP's legacy table styles only apply on legacy screens, so the summary brings its own
        $styles = Html::tag('style', <<<CSS
            .commerce-po-summary table { width: 100%; border-collapse: collapse; }
            .commerce-po-summary th, .commerce-po-summary td { padding: var(--c-spacing-xs) var(--c-spacing-sm); text-align: start; vertical-align: middle; }
            .commerce-po-summary thead th { font-weight: 600; border-block-end: 1px solid var(--c-color-neutral-border-quiet); }
            .commerce-po-summary .rightalign { text-align: end; }
            .commerce-po-summary hr { margin-block: var(--c-spacing-md); border: 0; border-block-start: 1px solid var(--c-color-neutral-border-quiet); }
            CSS);

        return $styles . Html::tag('div', $summary . Html::tag('hr') . $delivery . $table, ['class' => 'commerce-po-summary']);
    }
}

<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Http\Controllers;

use CraftCms\Cms\Cp\Html\ContentHtml;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Translation\Formatter;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Controls\Textarea;
use CraftCms\Cms\Ui\Enums\FieldWidth;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\HiddenField;
use CraftCms\Cms\Ui\Nodes\Table;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use CraftCms\Commerce\Payment\Currencies;
use CraftCms\Commerce\PurchaseOrder\Data\Supplier;
use CraftCms\Commerce\PurchaseOrder\Suppliers;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

readonly class SuppliersController
{
    use RespondsWithFlash;

    public function __construct(
        private UiResolver $uiResolver,
    ) {
    }

    public function index(): CpScreenResponse
    {
        $suppliers = app(Suppliers::class);
        $withOpenOrders = array_flip($suppliers->getSupplierIdsWithOpenPurchaseOrders());

        $rows = $suppliers->getAllSuppliers()->map(fn(Supplier $supplier) => [
            'id' => $supplier->id,
            '_sort' => ['name' => $supplier->name],
            '_search' => implode(' ', array_filter([$supplier->name, $supplier->contactName, $supplier->email])),
            '_deletable' => !isset($withOpenOrders[$supplier->id]),
            'name' => ['html' => Html::a(Html::encode($supplier->name), $supplier->getCpEditUrl(), ['class' => 'cell-bold'])],
            'contactName' => $supplier->contactName ?? '',
            'email' => $supplier->email ?? '',
            'phone' => $supplier->phone ?? '',
            'currency' => $supplier->currency ?? '',
        ])->values()->all();

        $nodes = [
            Table::make('suppliers')
                ->columns([
                    ['key' => 'name', 'label' => t('Name', category: 'commerce'), 'sortable' => true],
                    ['key' => 'contactName', 'label' => t('Contact', category: 'commerce')],
                    ['key' => 'email', 'label' => t('Email', category: 'commerce')],
                    ['key' => 'phone', 'label' => t('Phone', category: 'commerce')],
                    ['key' => 'currency', 'label' => t('Currency', category: 'commerce')],
                ])
                ->rows($rows)
                ->emptyMessage(t('No suppliers exist yet.', category: 'commerce'))
                ->searchable()
                ->createAction(t('New supplier', category: 'commerce'), cp_url('commerce/inventory/purchase-orders/suppliers/new'))
                ->createActionInPageHeader()
                ->deletable(action([self::class, 'destroy'])),
        ];

        return new CpScreenResponse()
            ->title(t('Suppliers', category: 'commerce'))
            ->crumbs($this->crumbs())
            ->ui(Ui::make($nodes), props: [
                'contentMaxWidth' => false,
            ]);
    }

    public function create(): CpScreenResponse
    {
        return $this->editScreen(new Supplier());
    }

    public function edit(int $supplierId): CpScreenResponse
    {
        $supplier = app(Suppliers::class)->getSupplierById($supplierId);
        abort_if($supplier === null || $supplier->dateDeleted !== null, 404);

        return $this->editScreen($supplier);
    }

    private function editScreen(Supplier $supplier): CpScreenResponse
    {
        $title = $supplier->id ? $supplier->name : t('Create a new supplier', category: 'commerce');

        $formatter = app(Formatter::class);
        $metadataHtml = $supplier->id ? app(ContentHtml::class)->metadataHtml([
            t('Created at') => $formatter->asDateTime($supplier->dateCreated, 'short'),
            t('Updated at') => $formatter->asDateTime($supplier->dateUpdated, 'short'),
        ]) : null;

        $nodes = [
            ...($supplier->id ? [HiddenField::make('supplierId')] : []),
            Field::make(t('Name', category: 'commerce'), Text::make('name')->autofocus())->required(),
            Field::make(t('Contact Name', category: 'commerce'), Text::make('contactName'))->width(FieldWidth::Third),
            Field::make(t('Email', category: 'commerce'), Text::make('email')->inputType('email'))->width(FieldWidth::Third),
            Field::make(t('Phone', category: 'commerce'), Text::make('phone'))->width(FieldWidth::Third),
            Field::make(t('Currency', category: 'commerce'), Choice::make('currency')
                ->options(app(Currencies::class)->getAllCurrenciesList())
                ->placeholder(t('Store currency', category: 'commerce')))
                ->width(FieldWidth::Quarter)
                ->tip(t('The currency this supplier bills in.', category: 'commerce')),
            Field::make(t('Payment Terms', category: 'commerce'), Text::make('paymentTerms')->placeholder(t('e.g. Net 30', category: 'commerce')))
                ->width(FieldWidth::Quarter),
            Field::make(t('Shipping Carrier', category: 'commerce'), Text::make('shippingCarrier')->placeholder(t('e.g. DHL Express', category: 'commerce')))
                ->width(FieldWidth::Quarter)
                ->tip(t('Used when a purchase order doesn’t name one.', category: 'commerce')),
            Field::make(t('Lead Time', category: 'commerce'), Text::make('leadTimeDays')->inputType('number')->min(0)->max(365)->step(1)->suffix(t('days', category: 'commerce')))
                ->width(FieldWidth::Quarter)
                ->tip(t('Sets the expected delivery date when it’s left blank.', category: 'commerce')),
            Field::make(t('Address', category: 'commerce'), Textarea::make('address')->rows(3)),
            Field::make(t('Notes', category: 'commerce'), Textarea::make('notes')->rows(3)),
        ];

        $ui = $this->uiResolver->resolve(Ui::make($nodes), new UiContext(values: [
            'supplierId' => $supplier->id,
            'name' => $supplier->name,
            'contactName' => $supplier->contactName,
            'email' => $supplier->email,
            'phone' => $supplier->phone,
            'currency' => $supplier->currency,
            'paymentTerms' => $supplier->paymentTerms,
            'shippingCarrier' => $supplier->shippingCarrier,
            'leadTimeDays' => $supplier->leadTimeDays,
            'address' => $supplier->address,
            'notes' => $supplier->notes,
        ]));

        return new CpScreenResponse()
            ->title($title)
            ->crumbs($this->crumbs(...($supplier->id ? [['label' => $title]] : [])))
            ->action('commerce/suppliers/save')
            ->redirectUrl('commerce/inventory/purchase-orders/suppliers')
            ->ui($ui, props: [
                'submit' => [
                    'method' => 'post',
                    'url' => action([self::class, 'store']),
                ],
                'metadataHtml' => $metadataHtml,
            ]);
    }

    public function store(Request $request): Response
    {
        $supplierId = $request->integer('supplierId') ?: null;
        $supplier = $supplierId ? app(Suppliers::class)->getSupplierById($supplierId) : new Supplier();
        abort_if($supplier === null || $supplier->dateDeleted !== null, 404);

        foreach (['name', 'contactName', 'email', 'phone', 'currency', 'paymentTerms', 'shippingCarrier', 'address', 'notes'] as $attribute) {
            $value = $request->input($attribute);
            $value = is_string($value) ? trim($value) : null;
            $supplier->$attribute = $attribute === 'name' ? (string)$value : ($value ?: null);
        }

        $leadTimeDays = filter_var($request->input('leadTimeDays'), FILTER_VALIDATE_INT);
        $supplier->leadTimeDays = $leadTimeDays === false ? null : $leadTimeDays;

        if (!app(Suppliers::class)->saveSupplier($supplier)) {
            return $this->asModelFailure($supplier, t('Couldn’t save supplier.', category: 'commerce'), 'supplier');
        }

        return $this->asModelSuccess($supplier, t('Supplier saved.', category: 'commerce'), 'supplier');
    }

    public function destroy(Request $request): Response
    {
        abort_unless($request->expectsJson(), 400);

        $id = $request->integer('id');
        abort_if(!$id, 400, 'Missing id');

        if (!app(Suppliers::class)->deleteSupplierById($id)) {
            return $this->asFailure(t('Suppliers with open purchase orders can’t be deleted.', category: 'commerce'));
        }

        return $this->asSuccess(t('Supplier deleted.', category: 'commerce'));
    }

    /**
     * @param array{label: string, url?: ?string} ...$trail
     * @return list<array{label: string, href: ?string}>
     */
    private function crumbs(array ...$trail): array
    {
        $crumbs = [
            ['label' => t('Commerce', category: 'commerce'), 'href' => cp_url('commerce')],
            ['label' => t('Purchase Orders', category: 'commerce'), 'href' => cp_url('commerce/inventory/purchase-orders')],
            ['label' => t('Suppliers', category: 'commerce'), 'href' => cp_url('commerce/inventory/purchase-orders/suppliers')],
            ...array_map(fn(array $crumb) => ['label' => $crumb['label'], 'href' => $crumb['url'] ?? null], $trail),
        ];

        $crumbs[array_key_last($crumbs)]['href'] = null;

        return $crumbs;
    }
}

<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Http\Controllers\StoreManagement;

use CraftCms\Cms\Cp\FormFields;
use CraftCms\Cms\Cp\Html\ContentHtml;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Translation\Formatter;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\HiddenField;
use CraftCms\Cms\Ui\Nodes\Table;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Commerce\Database\Table as DbTable;
use CraftCms\Commerce\Order\Elements\Order;
use CraftCms\Commerce\Payment\Currencies;
use CraftCms\Commerce\Payment\Data\PaymentCurrency;
use CraftCms\Commerce\Payment\PaymentCurrencies;
use CraftCms\Commerce\Store\Data\Store;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use function CraftCms\Cms\t;

readonly class PaymentCurrenciesController extends BaseStoreManagementController
{
    protected function getSectionCrumb(Store $store): array
    {
        return ['label' => t('Payment Currencies', category: 'commerce'), 'href' => $store->getStoreSettingsUrl('payment-currencies')];
    }

    public function index(?string $storeHandle = null): CpScreenResponse
    {
        $store = $this->resolveStore($storeHandle);

        $rows = app(PaymentCurrencies::class)->getAllPaymentCurrencies($store->id)
            ->map(fn(PaymentCurrency $currency) => [
                'id' => $currency->id,
                '_sort' => ['name' => t($currency->getName(), category: 'site')],
                '_search' => implode(' ', [t($currency->getName(), category: 'site'), $currency->iso]),
                // getName() is just the ISO code today (there's no display-name lookup yet) —
                // matches the "Code" column below exactly, which is a pre-existing redundancy,
                // not something introduced here.
                'name' => $currency->getPrimary()
                    ? ['html' => Html::encode(t('{name} (Primary)', ['name' => t($currency->getName(), category: 'site')], category: 'commerce'))]
                    : ['html' => Html::a(Html::encode(t($currency->getName(), category: 'site')), $currency->getCpEditUrl(), ['class' => 'cell-bold'])],
                'handle' => ['html' => FormFields::copytextHtml(['value' => $currency->iso, 'monospace' => true])],
                'rate' => $currency->getPrimary()
                    ? ['html' => Html::tag('span', Html::encode(t('Base', category: 'commerce')), ['class' => 'token'])]
                    : (string) $currency->rate,
                '_deletable' => !$currency->getPrimary(),
            ])
            ->values()
            ->all();

        $nodes = [
            Table::make('payment-currencies')
                ->columns([
                    ['key' => 'name', 'label' => t('Currency', category: 'commerce'), 'sortable' => true],
                    ['key' => 'handle', 'label' => t('Code', category: 'commerce')],
                    ['key' => 'rate', 'label' => t('Conversion Rate', category: 'commerce')],
                ])
                ->rows($rows)
                ->emptyMessage(t('No additional payment currencies exist yet.', category: 'commerce'))
                ->searchable()
                ->toggleableColumns()
                ->createAction(t('New currency', category: 'commerce'), $store->getStoreSettingsUrl('payment-currencies/new'))
                ->createActionInPageHeader()
                ->deletable(
                    action([self::class, 'destroy']),
                    t('Warning, deleting this currency will stop all payments and refunds in this currency, are you sure you want to delete it?', category: 'commerce'),
                ),
        ];

        $title = t('Payment Currencies', category: 'commerce');

        return $this->cpScreenResponse($store)
            ->title($title)
            ->crumbs($this->crumbs($store))
            ->ui(Ui::make($nodes), props: [
                'contentMaxWidth' => false,
            ]);
    }

    public function create(?string $storeHandle = null): CpScreenResponse
    {
        return $this->editScreen($storeHandle);
    }

    public function edit(?string $storeHandle, int $id): CpScreenResponse
    {
        return $this->editScreen($storeHandle, $id);
    }

    private function editScreen(?string $storeHandle = null, ?int $id = null): CpScreenResponse
    {
        $store = $this->resolveStore($storeHandle);

        if ($id) {
            $currency = app(PaymentCurrencies::class)->getPaymentCurrencyById($id, $store->id);
            abort_if($currency === null || $currency->storeId !== $store->id, 404);
        } else {
            $currency = new PaymentCurrency(['storeId' => $store->id]);
        }

        // @TODO Use the full currency name instead of the ISO code for the page title
        $title = $currency->id ? $currency->iso : t('Create a new currency', category: 'commerce');

        $currencyOptions = app(Currencies::class)->getAllCurrenciesList();
        $hasCompletedOrders = Order::find()->isCompleted(true)->exists();
        $isoLocked = $currency->id && $currency->getPrimary() && $hasCompletedOrders;

        $formatter = app(Formatter::class);
        $metaSidebarHtml = $currency->id ? app(ContentHtml::class)->metadataHtml([
            t('Created at') => $formatter->asDateTime($currency->dateCreated, 'short'),
            t('Updated at') => $formatter->asDateTime($currency->dateUpdated, 'short'),
        ]) : '';

        $uiNodes = [
            HiddenField::make('storeId'),
        ];

        if ($currency->id) {
            $uiNodes[] = HiddenField::make('currencyId');
        }

        if ($isoLocked) {
            // A disabled/readonly Choice never gets a `name` attribute (see
            // UiHtmlRenderer::renderControl()), so it wouldn't submit at all — this
            // pairs a plain readonly display with a HiddenField carrying the real value
            // through, mirroring the old template's readonly-select-plus-hidden-input pair.
            $uiNodes[] = HiddenField::make('iso');
            $uiNodes[] = Field::make(t('Currency Code', category: 'commerce'), Text::make('isoDisplay')
                ->mode(ControlMode::ReadOnly)
                ->value($currency->iso))
                ->instructions(t('Choose the currency’s ISO code.', category: 'commerce'))
                ->warning(t('The primary currency cannot be changed after orders are placed.', category: 'commerce'));
        } else {
            $uiNodes[] = Field::make(t('Currency Code', category: 'commerce'), Choice::make('iso')->options($currencyOptions))
                ->instructions(t('Choose the currency’s ISO code.', category: 'commerce'))
                ->required();
        }

        $uiNodes[] = Field::make(t('Conversion Rate', category: 'commerce'), Number::make('rate')
            ->mode($currency->getPrimary() ? ControlMode::ReadOnly : ControlMode::Editable))
            ->instructions(t('The conversion rate that will be used when converting an amount to this currency. For example, if an item costs {amount1}, a conversion rate of {rate} would result in {amount2} in the alternate currency.', [
                'amount1' => 10,
                'rate' => 1.5,
                'amount2' => 15,
            ], category: 'commerce'));

        $values = [
            'storeId' => $store->id,
            'currencyId' => $currency->id,
            'iso' => $currency->iso,
            'rate' => $currency->rate ?: 1,
        ];

        $ui = $this->uiResolver->resolve(Ui::make($uiNodes), new UiContext(values: $values));

        return $this->cpScreenResponse($store, subnav: false)
            ->title($title)
            ->crumbs($this->crumbs($store, ...($currency->id ? [['label' => $title]] : [])))
            ->action('commerce/payment-currencies/save')
            ->redirectUrl($store->getStoreSettingsUrl('payment-currencies'))
            ->ui($ui, props: [
                'submit' => [
                    'method' => 'post',
                    'url' => action([self::class, 'store']),
                ],
                'metadataHtml' => $metaSidebarHtml ?: null,
            ]);
    }

    public function store(Request $request): Response
    {
        $currency = new PaymentCurrency();

        $currency->id = $request->input('currencyId') ? (int)$request->input('currencyId') : null;
        $currency->storeId = (int)$request->input('storeId');
        $this->requireStoreAccess($currency->storeId);
        $this->requireRecordInStore(DbTable::PAYMENTCURRENCIES, $currency->id, $currency->storeId);
        $currency->iso = $request->input('iso');
        $currency->rate = (float)$request->input('rate', 1);

        if (app(PaymentCurrencies::class)->savePaymentCurrency($currency)) {
            return $this->asModelSuccess($currency, t('Currency saved.', category: 'commerce'), 'currency');
        }

        return $this->asModelFailure($currency, t('Couldn’t save currency.', category: 'commerce'), 'currency');
    }

    public function destroy(Request $request): Response
    {
        abort_unless($request->expectsJson(), 400);

        $id = $request->input('id');
        abort_if(!$id, 400, 'Missing currency id');

        // Look it up in every store, not just the current one, so another store's currency can't skip the store check
        $this->requireStoreAccessForRecord(DbTable::PAYMENTCURRENCIES, (int)$id);

        if (!app(PaymentCurrencies::class)->deletePaymentCurrencyById((int)$id)) {
            return $this->asFailure();
        }

        return $this->asSuccess();
    }
}

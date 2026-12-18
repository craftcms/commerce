<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Http\Controllers\StoreManagement;

use CraftCms\Cms\Cp\Html\ContentHtml;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Translation\Formatter;
use CraftCms\Cms\Ui\Controls\ConditionBuilder;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\HiddenField;
use CraftCms\Cms\Ui\Nodes\Table;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Commerce\Address\Conditions\ZoneAddressCondition;
use CraftCms\Commerce\Database\Table as DbTable;
use CraftCms\Commerce\Formula\Formulas;
use CraftCms\Commerce\Store\Data\Store;
use CraftCms\Commerce\Tax\Data\TaxAddressZone;
use CraftCms\Commerce\Tax\TaxZones;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use function CraftCms\Cms\t;

readonly class TaxZonesController extends BaseStoreManagementController
{
    protected function getSectionCrumb(Store $store): array
    {
        return ['label' => t('Tax Zones', category: 'commerce'), 'href' => $store->getStoreSettingsUrl('taxzones')];
    }

    public function index(?string $storeHandle = null): CpScreenResponse
    {
        $store = $this->resolveStore($storeHandle);

        $rows = app(TaxZones::class)->getAllTaxZones($store->id)
            ->map(fn(TaxAddressZone $taxZone) => [
                'id' => $taxZone->id,
                '_sort' => ['name' => t($taxZone->name, category: 'site')],
                '_search' => implode(' ', [t($taxZone->name, category: 'site'), t($taxZone->description, category: 'site')]),
                'name' => ['html' => Html::a(Html::encode(t($taxZone->name, category: 'site')), $taxZone->getCpEditUrl(), ['class' => 'cell-bold'])],
                'description' => t($taxZone->description, category: 'site'),
                'default' => $taxZone->default ? ['icon' => 'check', 'label' => t('Yes')] : '',
            ])
            ->values()
            ->all();

        $nodes = [
            Table::make('tax-zones')
                ->columns([
                    ['key' => 'name', 'label' => t('Name'), 'sortable' => true],
                    ['key' => 'description', 'label' => t('Description', category: 'commerce')],
                    ['key' => 'default', 'label' => t('Default Zone', category: 'commerce')],
                ])
                ->rows($rows)
                ->emptyMessage(t('No tax zones exist yet.', category: 'commerce'))
                ->searchable()
                ->toggleableColumns()
                ->createAction(t('New tax zone', category: 'commerce'), $store->getStoreSettingsUrl('taxzones/new'))
                ->createActionInPageHeader()
                ->deletable(action([self::class, 'destroy'])),
        ];

        $title = t('Tax Zones', category: 'commerce');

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
            $taxZone = app(TaxZones::class)->getTaxZoneById($id, $store->id);
            abort_if($taxZone === null, 404);
        } else {
            $taxZone = new TaxAddressZone(['storeId' => $store->id]);
        }

        $title = $taxZone->id ? $taxZone->name : t('Create a tax zone', category: 'commerce');

        $defaultLabel = $store->getUseBillingAddressForTax()
            ? t('Default to this tax zone when no billing address is set', category: 'commerce')
            : t('Default to this tax zone when no shipping address is set', category: 'commerce');

        $formatter = app(Formatter::class);
        $metadataHtml = $taxZone->id ? app(ContentHtml::class)->metadataHtml([
            t('Created at') => $formatter->asDateTime($taxZone->dateCreated, 'short'),
            t('Updated at') => $formatter->asDateTime($taxZone->dateUpdated, 'short'),
        ]) : null;

        $uiNodes = [
            HiddenField::make('storeId'),
        ];

        if ($taxZone->id) {
            $uiNodes[] = HiddenField::make('taxZoneId');
        }

        $uiNodes[] = Field::make(t('Name', category: 'commerce'), Text::make('name')->autofocus())
            ->instructions(t('What this tax zone will be called in the control panel.', category: 'commerce'))
            ->required();
        $uiNodes[] = Field::make(t('Description', category: 'commerce'), Text::make('description'))
            ->instructions(t('Describe this tax zone.', category: 'commerce'));
        $uiNodes[] = Field::make($defaultLabel, Lightswitch::make('default'));
        // Zones aren't project-config-tracked (Zone::setCondition() hardcodes forProjectConfig
        // to false), so this deliberately doesn't call ->forProjectConfig() either.
        $uiNodes[] = Field::make(t('Address Condition', category: 'commerce'), ConditionBuilder::make('condition')
            ->conditionClass(ZoneAddressCondition::class)
            ->value($taxZone->getCondition()->getConfig()));

        $values = [
            'storeId' => $store->id,
            'taxZoneId' => $taxZone->id,
            'name' => $taxZone->name,
            'description' => $taxZone->description,
            'default' => $taxZone->default,
        ];

        $ui = $this->uiResolver->resolve(Ui::make($uiNodes), new UiContext(values: $values));

        return $this->cpScreenResponse($store, subnav: false)
            ->title($title)
            ->crumbs($this->crumbs($store, ...($taxZone->id ? [['label' => $title]] : [])))
            ->action('commerce/tax-zones/save')
            ->redirectUrl($store->getStoreSettingsUrl('taxzones'))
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
        $taxZone = new TaxAddressZone();

        $taxZone->id = $request->input('taxZoneId') ? (int)$request->input('taxZoneId') : null;
        $taxZone->storeId = $request->input('storeId') ? (int)$request->input('storeId') : null;
        $this->requireStoreAccess($taxZone->storeId);
        $this->requireRecordInStore(DbTable::TAXZONES, $taxZone->id, $taxZone->storeId);
        $taxZone->name = $request->input('name');
        $taxZone->description = $request->input('description');
        $taxZone->default = (bool)$request->input('default');
        $taxZone->setCondition($request->input('condition'));

        if ($taxZone->validate() && app(TaxZones::class)->saveTaxZone($taxZone)) {
            return $this->asModelSuccess(
                $taxZone,
                t('Tax zone saved.', category: 'commerce'),
                'taxZone',
                data: [
                    'id' => $taxZone->id,
                    'name' => $taxZone->name,
                ]
            );
        }

        return $this->asModelFailure(
            $taxZone,
            t('Couldn’t save tax zone.', category: 'commerce'),
            'taxZone'
        );
    }

    public function destroy(Request $request): Response
    {
        abort_unless($request->expectsJson(), 400);

        $id = $request->input('id');
        abort_if(!$id, 400, 'Missing tax zone id');

        // Look it up in every store, not just the current one, so another store's tax zone can't skip the store check
        $this->requireStoreAccessForRecord(DbTable::TAXZONES, (int)$id);

        app(TaxZones::class)->deleteTaxZoneById((int)$id);
        return $this->asSuccess();
    }

    public function testZip(Request $request): Response
    {
        abort_unless($request->expectsJson(), 400);

        $zipCodeFormula = (string)$request->input('zipCodeConditionFormula');
        $testZipCode = (string)$request->input('testZipCode');

        $params = ['zipCode' => $testZipCode];
        if (!app(Formulas::class)->evaluateCondition($zipCodeFormula, $params)) {
            return $this->asFailure('failed');
        }

        return $this->asSuccess();
    }
}

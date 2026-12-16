<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\controllers;

use Craft;
use craft\commerce\errors\StoreNotFoundException;
use craft\commerce\helpers\DebugPanel;
use craft\commerce\models\TaxAddressZone;
use craft\commerce\Plugin;
use craft\commerce\records\TaxZone as TaxZoneRecord;
use craft\helpers\Cp;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\web\View;
use Twig\Error\LoaderError;
use Twig\Error\SyntaxError;
use yii\base\Exception;
use yii\base\InvalidConfigException;
use yii\web\BadRequestHttpException;
use yii\web\HttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Class Tax Zone Controller
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 2.0
 */
class TaxZonesController extends BaseTaxSettingsController
{
    /**
     * @param string|null $storeHandle
     * @return Response
     * @throws StoreNotFoundException
     * @throws InvalidConfigException
     */
    public function actionIndex(?string $storeHandle = null): Response
    {
        if ($storeHandle === null || !$store = Plugin::getInstance()->getStores()->getStoreByHandle($storeHandle)) {
            $store = Plugin::getInstance()->getStores()->getPrimaryStore();
        }

        $taxZones = Plugin::getInstance()->getTaxZones()->getAllTaxZones($store->id);

        // Generate table data
        $tableData = [];
        foreach ($taxZones as $taxZone) {
            $label = Html::encode(Craft::t('site', $taxZone->name));
            $tableData[] = [
                'id' => $taxZone->id,
                'title' => Html::a($label, $taxZone->getCpEditUrl()),
                'url' => $taxZone->getCpEditUrl(),
                'description' => Html::encode(Craft::t('site', $taxZone->description)),
                'default' => $taxZone->default,
            ];
        }

        $this->getView()->registerTranslations('commerce', [
            'Name',
            'Description',
            'Default Zone',
        ]);

        $tableData = Json::encode($tableData);

        $js = <<<JS
var columns = [
    { name: 'title', title: Craft.t('commerce', 'Name') },
    { name: 'description', title: Craft.t('commerce', 'Description') },
    {
        name: 'default',
        title: Craft.t('commerce', 'Default Zone'),
        callback: function(value) {
            if (value) {
                return '<div data-icon="check"></div>';
            }
        }
    },
];

new Craft.VueAdminTable({
    columns: columns,
    container: '#tax-vue-admin-table',
    deleteAction: 'commerce/tax-zones/delete',
    tableData: {$tableData},
    });
JS;
        $this->getView()->registerJs($js, View::POS_END);

        return $this->asStoreManagementCpScreen($storeHandle)
            ->additionalButtonsHtml(Html::a(Craft::t('commerce', 'New tax zone'), $store->getStoreSettingsUrl('taxzones/new'), ['class' => 'btn submit add icon']))
            ->contentHtml(Html::tag(
            'div',
            '',
            ['id' => 'tax-vue-admin-table']
        ));
    }

    /**
     * @param int|null $id
     * @param TaxAddressZone|null $taxZone
     * @throws HttpException
     */
    public function actionEdit(?string $storeHandle = null, int $id = null, TaxAddressZone $taxZone = null): Response
    {
        if ($storeHandle === null || !$store = Plugin::getInstance()->getStores()->getStoreByHandle($storeHandle)) {
            $store = Plugin::getInstance()->getStores()->getPrimaryStore();
        }

        $storeHandle = $store->handle;

        if (!$taxZone) {
            if ($id) {
                $taxZone = Plugin::getInstance()->getTaxZones()->getTaxZoneById($id, $store->id);

                if (!$taxZone) {
                    throw new HttpException(404);
                }
            } else {
                $taxZone = Craft::createObject([
                    'class' => TaxAddressZone::class,
                    'storeId' => $store->id,
                ]);
            }
        }

        $title = $taxZone->id ? $taxZone->name : Craft::t('commerce', 'Create a tax zone');

        $condition = $taxZone->getCondition();
        $condition->mainTag = 'div';
        $condition->name = 'condition';
        $condition->id = 'condition';

        DebugPanel::prependOrAppendModelTab(model: $taxZone, prepend: true);

        $metaSidebar = '';
        if ($taxZone->id) {
            $metaSidebar = Cp::metadataHtml([
                Craft::t('app', 'Created at') => Craft::$app->getFormatter()->asDatetime($taxZone->dateCreated, 'short'),
                Craft::t('app', 'Updated at') => Craft::$app->getFormatter()->asDatetime($taxZone->dateUpdated, 'short'),
            ]);
        }

        return $this->asStoreManagementCpScreen($storeHandle, false)
            ->title($title)
            ->addCrumb(Craft::t('commerce', 'Tax Zones'), $store->getStoreSettingsUrl('taxzones'))
            ->selectedSubnavItem('store-management')
            ->action('commerce/tax-zones/save')
            ->redirectUrl($store->getStoreSettingsUrl('taxzones'))
            ->metaSidebarHtml($metaSidebar)
            ->contentTemplate('commerce/store-management/tax/taxzones/_edit', [
                'taxZone' => $taxZone,
                'store' => $store,
                'condition' => $condition,
            ]);
    }

    /**
     * @throws Exception
     * @throws BadRequestHttpException
     */
    public function actionSave(): ?Response
    {
        $this->requirePostRequest();

        $taxZone = new TaxAddressZone();

        $taxZone->id = $this->request->getBodyParam('taxZoneId');
        $taxZone->storeId = $this->request->getBodyParam('storeId');
        $this->requireStoreAccess($taxZone->storeId);

        // An existing tax zone has to belong to the posted store, so another store's tax zone can't be edited or moved
        if ($taxZone->id && !Plugin::getInstance()->getTaxZones()->getTaxZoneById((int)$taxZone->id, $taxZone->storeId)) {
            throw new NotFoundHttpException('Tax zone not found');
        }

        $taxZone->name = $this->request->getBodyParam('name');
        $taxZone->description = $this->request->getBodyParam('description');
        $taxZone->default = (bool)$this->request->getBodyParam('default');
        $taxZone->setCondition($this->request->getBodyParam('condition'));

        if ($taxZone->validate() && Plugin::getInstance()->getTaxZones()->saveTaxZone($taxZone)) {
            return $this->asModelSuccess(
                $taxZone,
                Craft::t('commerce', 'Tax zone saved.'),
                'taxZone',
                data: [
                    'id' => $taxZone->id,
                    'name' => $taxZone->name,
                ]
            );
        }

        return $this->asModelFailure(
            $taxZone,
            Craft::t('commerce', 'Couldn’t save tax zone.'),
            'taxZone'
        );
    }

    /**
     * @throws HttpException
     */
    public function actionDelete(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $id = $this->request->getRequiredBodyParam('id');

        // Look it up in every store, not just the current one, so another store's tax zone can't skip the store check
        $taxZone = TaxZoneRecord::findOne((int)$id);
        if ($taxZone) {
            $this->requireStoreAccess((int)$taxZone->storeId);
        }

        Plugin::getInstance()->getTaxZones()->deleteTaxZoneById($id);
        return $this->asSuccess();
    }

    /**
     * @throws BadRequestHttpException
     * @throws LoaderError
     * @throws SyntaxError
     * @since 2.2
     */
    public function actionTestZip(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $zipCodeFormula = (string)$this->request->getRequiredBodyParam('zipCodeConditionFormula');
        $testZipCode = (string)$this->request->getRequiredBodyParam('testZipCode');

        $params = ['zipCode' => $testZipCode];
        if (!Plugin::getInstance()->getFormulas()->evaluateCondition($zipCodeFormula, $params)) {
            return $this->asFailure('failed');
        }

        return $this->asSuccess();
    }
}

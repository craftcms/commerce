<?php

namespace craft\commerce\services;

use Craft;
use craft\commerce\db\Table;
use craft\commerce\elements\Transfer;
use craft\commerce\fieldlayoutelements\TransferManagementField;
use craft\commerce\models\TransferDetail;
use craft\db\Query;
use craft\events\ConfigEvent;
use craft\helpers\ArrayHelper;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use yii\base\Component;

/**
 * Transfers service
 *
 * @since 5.1.0
 */
class Transfers extends Component
{
    public const CONFIG_FIELDLAYOUT_KEY = 'commerce.transfers.fieldLayouts';

    /**
     * Handle field layout change
     *
     * @throws \Exception
     */
    public function handleChangedFieldLayout(ConfigEvent $event): void
    {
        $data = $event->newValue;

        ProjectConfigHelper::ensureAllFieldsProcessed();
        $fieldsService = Craft::$app->getFields();

        if (empty($data) || empty(reset($data))) {
            // Delete the field layout
            $fieldsService->deleteLayoutsByType(Transfer::class);
            return;
        }

        // Save the field layout
        $layout = FieldLayout::createFromConfig(reset($data));
        $layout->id = $fieldsService->getLayoutByType(Transfer::class)->id;
        $layout->type = Transfer::class;
        $layout->uid = key($data);
        $fieldsService->saveLayout($layout, false);
    }

    /**
     * Handle field layout being deleted
     */
    public function handleDeletedFieldLayout(): void
    {
        Craft::$app->getFields()->deleteLayoutsByType(Transfer::class);
    }

    /**
     * @return FieldLayout
     */
    public function getFieldLayout(): FieldLayout
    {
        $fieldLayout = Craft::$app->getFields()->getLayoutByType(Transfer::class);

        if (!$fieldLayout->isFieldIncluded('transfer-management')) {
            $layoutTabs = $fieldLayout->getTabs();
            $transfersTabName = Craft::t('commerce', 'Manage');
            if (ArrayHelper::contains($layoutTabs, 'name', $transfersTabName)) {
                $transfersTabName .= ' ' . StringHelper::randomString(10);
            }

            $contentTab = new FieldLayoutTab();
            $contentTab->setLayout($fieldLayout);
            $contentTab->name = $transfersTabName;
            $contentTab->setElements([
                ['type' => TransferManagementField::class],
            ]);

            $layoutTabs[] = $contentTab;
            $fieldLayout->setTabs($layoutTabs);
        }

        return $fieldLayout;
    }

    /**
     * @param int $transferId
     * @return array
     */
    public function getTransferDetailsByTransferId(int $transferId): array
    {
        $results = $this->_createTransferDetailsQuery()
            ->where(['transferId' => $transferId])
            ->all();

        $transferDetails = [];

        foreach ($results as $result) {
            $transferDetails[] = new TransferDetail($result);
        }

        return $transferDetails;
    }

    /**
     * Loads the details for the given transfers with one query.
     *
     * @param Transfer[] $transfers
     * @return Transfer[]
     * @since 5.8.0
     */
    public function eagerLoadDetailsForTransfers(array $transfers): array
    {
        $transferIds = array_filter(ArrayHelper::getColumn($transfers, 'id'));
        $details = [];
        if ($transferIds) {
            foreach ($this->_createTransferDetailsQuery()->where(['transferId' => $transferIds])->all() as $result) {
                $details[$result['transferId']][] = new TransferDetail($result);
            }
        }

        foreach ($transfers as $transfer) {
            $transfer->setDetails($details[$transfer->id] ?? []);
        }

        return $transfers;
    }

    /**
     * @return Query
     */
    private function _createTransferDetailsQuery(): Query
    {
        return (new Query())
            ->select([
                'id',
                'transferId',
                'inventoryItemId',
                'inventoryItemDescription',
                'quantity',
                'quantityAccepted',
                'quantityRejected',
                'uid',
            ])
            ->from([Table::TRANSFERDETAILS]);
    }
}

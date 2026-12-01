<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\controllers;

use Craft;
use craft\base\Element;
use craft\commerce\collections\InventoryMovementCollection;
use craft\commerce\collections\UpdateInventoryLevelCollection;
use craft\commerce\elements\Transfer;
use craft\commerce\enums\InventoryTransactionType;
use craft\commerce\enums\InventoryUpdateQuantityType;
use craft\commerce\enums\TransferStatusType;
use craft\commerce\fieldlayoutelements\TransferManagementField;
use craft\commerce\models\inventory\InventoryTransferMovement;
use craft\commerce\models\inventory\UpdateInventoryLevel;
use craft\commerce\models\TransferDetail;
use craft\commerce\Plugin;
use craft\helpers\Cp as CraftCp;
use craft\helpers\Html;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Class Transfers Controller
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.1.0
 */
class TransfersController extends BaseCpController
{
    /**
     * @return void
     * @throws \yii\base\InvalidConfigException
     * @throws \yii\web\ForbiddenHttpException
     */
    public function init(): void
    {
        parent::init();

        $this->requirePermission('commerce-manageInventoryTransfers');
    }

    /**
     * @return Response
     */
    public function actionCreate(): Response
    {
        $user = static::currentUser();
        $transfer = Craft::createObject(Transfer::class);

        if (!Craft::$app->getElements()->canSave($transfer, $user)) {
            throw new ForbiddenHttpException('User not authorized to save this transfer.');
        }

        $transfer->setScenario(Element::SCENARIO_ESSENTIALS);
        $success = Craft::$app->getDrafts()->saveElementAsDraft($transfer, Craft::$app->getUser()->getId(), null, null, false);

        if (!$success) {
            return $this->asModelFailure($transfer, Craft::t('app', 'Couldn’t create {type}.', [
                'type' => Transfer::lowerDisplayName(),
            ]), 'transfer');
        }

        $editUrl = $transfer->getCpEditUrl();

        $response = $this->asModelSuccess($transfer, Craft::t('app', '{type} created.', [
            'type' => Transfer::displayName(),
        ]), 'transfer', array_filter([
            'cpEditUrl' => $this->request->isCpRequest ? $editUrl : null,
        ]));

        if (!$this->request->getAcceptsJson()) {
            $response->redirect(UrlHelper::urlWithParams($editUrl, [
                'fresh' => 1,
            ]));
        }

        return $response;
    }

    /**
     * @return Response
     */
    public function actionIndex(): Response
    {
        return $this->renderTemplate('commerce/inventory/transfers/_index');
    }

    /**
     * @return Response
     * @throws \yii\base\InvalidConfigException
     * @throws BadRequestHttpException
     * @throws \yii\web\MethodNotAllowedHttpException
     * @throws NotFoundHttpException
     */
    public function actionMarkAsPending(): Response
    {
        $this->requirePostRequest();

        $transferId = $this->request->getRequiredBodyParam('transferId');

        if (!is_numeric($transferId)) {
            throw new BadRequestHttpException('Invalid transfer ID.');
        }

        /** @var Transfer|null $transfer */
        $transfer = Transfer::find()->id($transferId)->status(null)->one();

        if (!$transfer) {
            throw new NotFoundHttpException('Transfer not found');
        }

        $transfer->transferStatus = TransferStatusType::PENDING;

        if (!Craft::$app->getElements()->saveElement($transfer)) {
            return $this->asFailure(Craft::t('app', 'Couldn’t mark transfer as pending.'));
        }

        return $this->asSuccess(Craft::t('app', 'Transfer marked as pending.'));
    }

    /**
     * @return Response
     * @throws BadRequestHttpException
     * @throws NotFoundHttpException
     * @throws \yii\web\MethodNotAllowedHttpException
     */
    public function actionReceiveTransfer(): Response
    {
        $this->requirePostRequest();

        $details = $this->request->getBodyParam('details', []);
        $transferId = $this->request->getRequiredBodyParam('transferId');

        if (!is_numeric($transferId)) {
            throw new BadRequestHttpException('Invalid transfer ID.');
        }

        if (!is_array($details)) {
            throw new BadRequestHttpException('Invalid transfer details.');
        }

        // Receive one transfer at a time, so concurrent requests can't each receive the same remaining quantity
        $lockName = 'commerceTransferReceive:' . (int)$transferId;
        $mutex = Craft::$app->getMutex();

        if (!$mutex->acquire($lockName, 15)) {
            return $this->asFailure(Craft::t('commerce', 'Another request is already receiving this transfer.'));
        }

        try {
            return $this->_receiveTransfer($transferId, $details);
        } finally {
            $mutex->release($lockName);
        }
    }

    /**
     * Validates and receives the posted quantities. Must be called while holding the transfer's receive lock.
     *
     * @throws NotFoundHttpException
     */
    private function _receiveTransfer(int|string $transferId, array $details): Response
    {
        /** @var Transfer|null $transfer */
        $transfer = Transfer::find()->id($transferId)->one();

        if (!$transfer) {
            throw new NotFoundHttpException('Transfer not found');
        }

        if (!$transfer->isTransferPending() && !$transfer->isTransferPartial()) {
            return $this->asFailure(Craft::t('commerce', 'Only pending or partially received transfers can be received.'));
        }

        $inventoryMovementCollection = new InventoryMovementCollection();
        $inventoryUpdateCollection = new UpdateInventoryLevelCollection();

        $transferDetails = $transfer->getDetails();

        // Surplus goes straight to available stock, so accepting it needs the stock levels permission
        $canAcceptSurplus = static::currentUser()->can('commerce-manageInventoryStockLevels');

        // Validate every quantity before changing anything
        $quantities = [];
        foreach ($transferDetails as $detail) {
            $accept = $details[$detail->uid]['accept'] ?? null;
            $reject = $details[$detail->uid]['reject'] ?? null;
            $accept = $accept === null || $accept === '' ? 0 : filter_var($accept, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            $reject = $reject === null || $reject === '' ? 0 : filter_var($reject, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

            if ($accept === false || $reject === false) {
                return $this->asFailure(Craft::t('commerce', 'Received quantities must be whole numbers of zero or more.'));
            }

            $remaining = max(0, $detail->quantity - $detail->getReceived());

            if ($reject > $remaining) {
                return $this->asFailure(Craft::t('commerce', 'Rejected quantities can’t exceed the quantity remaining on the transfer.'));
            }

            if (!$canAcceptSurplus && $accept + $reject > $remaining) {
                return $this->asFailure(Craft::t('commerce', 'Accepting more than the quantity remaining on the transfer requires the “Manage inventory stock levels” permission.'));
            }

            // Accepted units up to what's left come out of incoming stock; any surplus beyond that was never incoming
            $fromIncoming = min($accept, $remaining - $reject);

            $quantities[$detail->uid] = [
                'accept' => $accept,
                'fromIncoming' => $fromIncoming,
                'surplus' => $accept - $fromIncoming,
                'reject' => $reject,
            ];
        }

        foreach ($transferDetails as $detail) {
            // Update the total accepted, including any surplus
            $detail->quantityAccepted += $quantities[$detail->uid]['accept'];

            if ($fromIncoming = $quantities[$detail->uid]['fromIncoming']) {
                $inventoryAcceptedMovement = new InventoryTransferMovement();
                $inventoryAcceptedMovement->quantity = $fromIncoming;
                $inventoryAcceptedMovement->transferId = $transfer->id;
                $inventoryAcceptedMovement->setInventoryItem($detail->getInventoryItem());
                $inventoryAcceptedMovement->toInventoryLocation = $transfer->getDestinationLocation();
                $inventoryAcceptedMovement->fromInventoryLocation = $transfer->getDestinationLocation(); // we are moving from incoming to available
                $inventoryAcceptedMovement->toInventoryTransactionType = InventoryTransactionType::AVAILABLE;
                $inventoryAcceptedMovement->fromInventoryTransactionType = InventoryTransactionType::INCOMING;

                $inventoryMovementCollection->push($inventoryAcceptedMovement);
            }

            if ($rejectedAmount = $quantities[$detail->uid]['reject']) {
                // Update the total rejected
                $detail->quantityRejected += $rejectedAmount;

                $inventoryRejectedMovement = new UpdateInventoryLevel();
                $inventoryRejectedMovement->quantity = $rejectedAmount * -1;
                $inventoryRejectedMovement->updateAction = InventoryUpdateQuantityType::ADJUST;
                $inventoryRejectedMovement->inventoryItemId = $detail->inventoryItemId;
                $inventoryRejectedMovement->transferId = $transfer->id;
                $inventoryRejectedMovement->setInventoryLocation($transfer->getDestinationLocation());
                $inventoryRejectedMovement->type = InventoryTransactionType::INCOMING->value;

                $inventoryUpdateCollection->push($inventoryRejectedMovement);
            }

            if ($surplus = $quantities[$detail->uid]['surplus']) {
                $inventorySurplusUpdate = new UpdateInventoryLevel();
                $inventorySurplusUpdate->quantity = $surplus;
                $inventorySurplusUpdate->updateAction = InventoryUpdateQuantityType::ADJUST;
                $inventorySurplusUpdate->inventoryItemId = $detail->inventoryItemId;
                $inventorySurplusUpdate->transferId = $transfer->id;
                $inventorySurplusUpdate->setInventoryLocation($transfer->getDestinationLocation());
                $inventorySurplusUpdate->type = InventoryTransactionType::AVAILABLE->value;

                $inventoryUpdateCollection->push($inventorySurplusUpdate);
            }
        }

        $transfer->setDetails($transferDetails);

        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            // Accepted movement
            if ($inventoryMovementCollection->count() && !Plugin::getInstance()->getInventory()->executeInventoryMovements($inventoryMovementCollection)) {
                throw new \RuntimeException('The received inventory movements are invalid.');
            }
            // Rejected and surplus updates
            Plugin::getInstance()->getInventory()->executeUpdateInventoryLevels($inventoryUpdateCollection);
            if (!Craft::$app->getElements()->saveElement($transfer, false)) {
                throw new \RuntimeException('The transfer could not be saved.');
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            Craft::error('Failed to save transfer details: ' . $e->getMessage(), __METHOD__);
            return $this->asFailure(Craft::t('commerce', 'Failed to receive transfer: {error}', ['error' => $e->getMessage()]));
        }

        return $this->asSuccess(Craft::t('commerce', 'Updated'));
    }

    /**
     * @return Response
     */
    public function actionReceiveTransferScreen(): Response
    {
        $transferId = $this->request->getRequiredParam('transferId');
        /** @var ?Transfer $transfer */
        $transfer = Transfer::find()->id($transferId)->one();

        if (!$transfer) {
            return $this->asCpScreen()
                ->contentHtml('Cant find transfer');
        }

        $html = Html::beginTag('div', [
            'hx' => [
                'action' => 'commerce/transfers/receive-transfer-modal-content',
            ],
        ]);

        $html .= Html::tag('h2', Craft::t('commerce', 'Receive Transfer'));

        $html .= Html::hiddenInput('transferId', $transferId);

        // Must match the check in _receiveTransfer()
        $canAcceptSurplus = static::currentUser()->can('commerce-manageInventoryStockLevels');

        $html .= Html::tag('p', $canAcceptSurplus
            ? Craft::t('commerce', 'If more arrived than was sent, you can accept more than the remaining quantity. The extra is added straight to the destination’s available stock.')
            : Craft::t('commerce', 'You can accept and reject up to the remaining quantity of each item. Accepting more than that requires the “Manage inventory stock levels” permission.'),
            ['class' => 'notice with-icon']
        );

        // @TODO Add shortcut links to accept-all and reject-all unreceived items in the receive-transfer modal
        // $html .= Html::a(Craft::t('commerce', 'Accept All Unreceived'), '#');
        // $html .= Html::a(Craft::t('commerce', 'Reject All Unreceived'), '#');

        $tableRows = '';
        foreach ($transfer->getDetails() as $detail) {
            $deleted = $detail->inventoryItemId == null;
            $key = $detail->uid;
            $purchasable = $detail->getInventoryItem()?->getPurchasable(CraftCp::requestedSite()->id);
            $label = $purchasable ? CraftCp::elementChipHtml($purchasable) : $detail->inventoryItemDescription;
            $remaining = max(0, $detail->quantity - $detail->getReceived());
            $tableRows .= Html::beginTag('tr');
            $tableRows .= Html::tag('td', $label);
            $tableRows .= Html::tag('td', (string)$remaining, ['class' => 'rightalign']);
            $tableRows .= Html::tag('td', (string)$detail->quantityAccepted, ['class' => 'rightalign']);
            $tableRows .= Html::tag('td',
                Html::input('number', 'details[' . $key . '][accept]', '', [
                    'class' => 'text fullwidth',
                    'min' => 0,
                    'max' => $canAcceptSurplus ? null : $remaining,
                    'disabled' => $deleted,
                    'placeholder' => $deleted ? Craft::t('app', '“{name}” deleted.', ['name' => $detail->inventoryItemDescription]) : '',
                ])
            );
            $tableRows .= Html::tag('td', (string)$detail->quantityRejected, ['class' => 'rightalign']);
            $tableRows .= Html::tag('td',
                Html::input('number', 'details[' . $key . '][reject]', '', [
                    'class' => 'text fullwidth',
                    'min' => 0,
                    'max' => $remaining,
                    'disabled' => $deleted,
                    'placeholder' => $deleted ? Craft::t('app', '“{name}” deleted.', ['name' => $detail->inventoryItemDescription]) : '',
                ])
            );
            $tableRows .= Html::endTag('tr');
        }

        $html .= Html::tag('table',
            Html::tag('thead',
                Html::tag('tr',
                    Html::tag('th', Craft::t('commerce', 'Item')) .
                    Html::tag('th', Craft::t('commerce', 'Remaining'), ['class' => 'rightalign']) .
                    Html::tag('th', Craft::t('commerce', 'Accepted'), ['class' => 'rightalign']) .
                    Html::tag('th', Craft::t('commerce', 'Accept')) .
                    Html::tag('th', Craft::t('commerce', 'Rejected'), ['class' => 'rightalign']) .
                    Html::tag('th', Craft::t('commerce', 'Reject'))
                )
            ) .
            $tableRows,
            ['class' => 'data fullwidth']);

        $html .= Html::endTag('div');

        return $this->asCpScreen()
            ->action('commerce/transfers/receive-transfer')
            ->submitButtonLabel(Craft::t('commerce', 'Receive'))
//            ->additionalButtonsHtml($acceptAllUnreceivedButton)
            ->contentHtml($html);
    }

    public function actionRenderManagement(): string
    {
        $transferId = $this->request->getRequiredParam('transferId');

        /** @var ?Transfer $transfer */
        $transfer = Transfer::find()->id($transferId)->drafts(null)->one();

        // We will only change the transfer if it is a draft.
        if ($transfer && $transfer->isTransferDraft()) {
            $allLocations = Plugin::getInstance()->getInventoryLocations()->getAllInventoryLocations();
            $defaultFirstLocationId = $allLocations->first()->id;
            $defaultSecondLocationId = $allLocations->skip(1)->first()->id;

            $originLocationId = (int)$this->request->getParam('originLocationId', $defaultFirstLocationId);
            $destinationLocationId = (int)$this->request->getParam('destinationLocationId', $defaultSecondLocationId);

            $transfer->originLocationId = $originLocationId;
            $transfer->destinationLocationId = $destinationLocationId;

            $details = $this->request->getParam('details', []);
            $transfer->setDetails($details);

            $details = $this->request->getParam('details', []);

            if ($this->request->getParam('removeInventoryItemUid')) {
                $details = array_filter($details, fn($detail) => $detail['uid'] !== $this->request->getParam('removeInventoryItemUid'));
            }
            $transfer->setDetails($details);

            $addItem = $this->request->getParam('addItem', false);
            $addInventoryItemId = $this->request->getParam('newInventoryItemId', null);
            if ($addItem && $addInventoryItemId) {
                $transfer->addDetail(new TransferDetail([
                    'uid' => StringHelper::UUID(),
                    'inventoryItemId' => $addInventoryItemId,
                    'quantity' => 1,
                ]));
            }
        }

        return TransferManagementField::renderFieldHtml($transfer);
    }
}

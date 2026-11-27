<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\controllers;

use Codeception\Test\Unit;
use Craft;
use craft\commerce\collections\UpdateInventoryLevelCollection;
use craft\commerce\controllers\TransfersController;
use craft\commerce\elements\Transfer;
use craft\commerce\elements\Variant;
use craft\commerce\enums\InventoryTransactionType;
use craft\commerce\enums\InventoryUpdateQuantityType;
use craft\commerce\enums\TransferStatusType;
use craft\commerce\models\inventory\UpdateInventoryLevel;
use craft\commerce\models\InventoryLocation;
use craft\commerce\models\TransferDetail;
use craft\commerce\Plugin;
use craft\web\Request;
use craftcommercetests\fixtures\ProductFixture;
use UnitTester;
use yii\base\InvalidRouteException;
use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;

/**
 * TransfersControllerTest
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.7.7
 */
class TransfersControllerTest extends Unit
{
    /**
     * @var UnitTester
     */
    protected UnitTester $tester;

    /**
     * @var TransfersController
     */
    protected TransfersController $controller;

    /**
     * @var Request
     */
    protected Request $request;

    /**
     * @return array
     */
    public function _fixtures(): array
    {
        return [
            'products' => [
                'class' => ProductFixture::class,
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    protected function _before(): void
    {
        parent::_before();

        Craft::$app->getUser()->setIdentity(
            Craft::$app->getUsers()->getUserById('1')
        );

        $this->controller = new TransfersController('transfers', Plugin::getInstance());
        $this->request = Craft::$app->getRequest();
        $this->request->enableCsrfValidation = false;
        $this->request->headers->set('Accept', 'application/json');
        $this->request->headers->set('X-Http-Method-Override', 'POST');
    }

    /**
     * @return void
     * @throws InvalidRouteException
     */
    public function testMarkAsPendingRejectsArrayTransferId(): void
    {
        $this->request->setBodyParams([
            'transferId' => ['id' => 1, 'where' => '1=1'],
        ]);

        $this->expectException(BadRequestHttpException::class);
        $this->controller->runAction('mark-as-pending');
    }

    /**
     * @return void
     * @throws InvalidRouteException
     */
    public function testMarkAsPendingThrowsNotFoundForUnknownTransfer(): void
    {
        $this->request->setBodyParams([
            'transferId' => 999999999,
        ]);

        $this->expectException(NotFoundHttpException::class);
        $this->controller->runAction('mark-as-pending');
    }

    public function testReceiveTransferRequiresPost(): void
    {
        [$transfer, $uid] = $this->_createPendingTransfer('receivePost', 5);
        $this->request->headers->remove('X-Http-Method-Override');
        $this->request->setQueryParams([
            'transferId' => $transfer->id,
            'details' => [$uid => ['accept' => 5]],
        ]);

        try {
            $this->controller->runAction('receive-transfer');
            self::fail('A GET request should not receive a transfer.');
        } catch (BadRequestHttpException) {
        }

        $this->_assertReceived($transfer, 0, 0, 5, 0);
    }

    public function testReceiveTransferRejectsQuantityAboveRemaining(): void
    {
        [$transfer, $uid] = $this->_createPendingTransfer('receiveExcess', 5);

        $response = $this->_receive($transfer, [$uid => ['accept' => 50]]);
        self::assertEquals(400, $response->statusCode);
        $this->_assertReceived($transfer, 0, 0, 5, 0);

        $response = $this->_receive($transfer, [$uid => ['accept' => 3, 'reject' => 3]]);
        self::assertEquals(400, $response->statusCode);
        $this->_assertReceived($transfer, 0, 0, 5, 0);
    }

    public function testReceiveTransferRejectsNegativeAndNonIntegerQuantities(): void
    {
        [$transfer, $uid] = $this->_createPendingTransfer('receiveNegative', 5);

        foreach ([['accept' => -5], ['reject' => -5], ['accept' => '1.5'], ['accept' => ['5']]] as $quantities) {
            $response = $this->_receive($transfer, [$uid => $quantities]);
            self::assertEquals(400, $response->statusCode);
        }

        $this->_assertReceived($transfer, 0, 0, 5, 0);
    }

    public function testReceiveTransferAllowsPartialThenRemainingQuantities(): void
    {
        [$transfer, $uid] = $this->_createPendingTransfer('receivePartial', 5);

        $response = $this->_receive($transfer, [$uid => ['accept' => 2, 'reject' => 1]]);
        self::assertEquals(200, $response->statusCode);
        $this->_assertReceived($transfer, 2, 1, 2, 2);

        // Only 2 remain, so 3 more is too many
        $response = $this->_receive($transfer, [$uid => ['accept' => 3]]);
        self::assertEquals(400, $response->statusCode);
        $this->_assertReceived($transfer, 2, 1, 2, 2);

        $response = $this->_receive($transfer, [$uid => ['accept' => 2]]);
        self::assertEquals(200, $response->statusCode);
        $this->_assertReceived($transfer, 4, 1, 0, 4);

        /** @var Transfer $transfer */
        $transfer = Transfer::find()->id($transfer->id)->status(null)->one();
        self::assertSame(TransferStatusType::RECEIVED, $transfer->getTransferStatus());

        // A received transfer can't be received again
        $response = $this->_receive($transfer, [$uid => ['accept' => 1]]);
        self::assertEquals(400, $response->statusCode);
        $this->_assertReceived($transfer, 4, 1, 0, 4);
    }

    /**
     * @return array{Transfer, string}
     */
    private function _createPendingTransfer(string $handle, int $quantity): array
    {
        $inventoryItemId = Variant::find()->sku('rad-hood')->one()->inventoryItemId;
        $origin = new InventoryLocation(['name' => $handle . 'From', 'handle' => $handle . 'From']);
        $destination = new InventoryLocation(['name' => $handle . 'To', 'handle' => $handle . 'To']);
        Plugin::getInstance()->getInventoryLocations()->saveInventoryLocation($origin);
        Plugin::getInstance()->getInventoryLocations()->saveInventoryLocation($destination);

        $update = new UpdateInventoryLevel();
        $update->type = InventoryTransactionType::AVAILABLE->value;
        $update->updateAction = InventoryUpdateQuantityType::SET;
        $update->inventoryItemId = $inventoryItemId;
        $update->inventoryLocationId = $origin->id;
        $update->quantity = $quantity;
        Plugin::getInstance()->getInventory()->executeUpdateInventoryLevels((new UpdateInventoryLevelCollection())->push($update));

        $transfer = new Transfer();
        $transfer->originLocationId = $origin->id;
        $transfer->destinationLocationId = $destination->id;
        $transfer->setDetails([new TransferDetail(['inventoryItemId' => $inventoryItemId, 'quantity' => $quantity])]);
        Craft::$app->getElements()->saveElement($transfer, false);

        $transfer->setTransferStatus(TransferStatusType::PENDING);
        Craft::$app->getElements()->saveElement($transfer, false);

        $uid = Plugin::getInstance()->getTransfers()->getTransferDetailsByTransferId($transfer->id)[0]->uid;

        return [$transfer, $uid];
    }

    private function _receive(Transfer $transfer, array $details): \yii\web\Response
    {
        $this->request->setBodyParams([
            'transferId' => $transfer->id,
            'details' => $details,
        ]);

        return $this->controller->runAction('receive-transfer');
    }

    private function _assertReceived(Transfer $transfer, int $accepted, int $rejected, int $incoming, int $available): void
    {
        $detail = Plugin::getInstance()->getTransfers()->getTransferDetailsByTransferId($transfer->id)[0];
        self::assertSame($accepted, $detail->quantityAccepted);
        self::assertSame($rejected, $detail->quantityRejected);

        $level = Plugin::getInstance()->getInventory()->getInventoryLevel($detail->inventoryItemId, $transfer->destinationLocationId);
        self::assertSame($incoming, $level->incomingTotal);
        self::assertSame($available, $level->availableTotal);
    }
}

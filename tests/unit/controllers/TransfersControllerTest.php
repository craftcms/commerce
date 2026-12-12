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
use craft\elements\User;
use craft\web\Request;
use craftcommercetests\fixtures\ProductFixture;
use UnitTester;
use yii\base\InvalidRouteException;
use yii\mutex\Mutex;
use yii\web\BadRequestHttpException;
use yii\web\MethodNotAllowedHttpException;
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
     * @var Mutex The app's mutex, restored after each test
     */
    private Mutex $_originalMutex;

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

        $this->_actAs(['accessPlugin-commerce', 'commerce-manageInventoryTransfers']);

        $this->controller = new TransfersController('transfers', Plugin::getInstance());
        $this->request = Craft::$app->getRequest();
        $this->request->enableCsrfValidation = false;
        $this->request->headers->set('Accept', 'application/json');
        $this->request->headers->set('X-Http-Method-Override', 'POST');
        $this->_originalMutex = Craft::$app->getMutex();
    }

    /**
     * @inheritDoc
     */
    protected function _after(): void
    {
        Craft::$app->set('mutex', $this->_originalMutex);
        parent::_after();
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
        } catch (MethodNotAllowedHttpException) {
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

    public function testReceiveTransferAcceptsSurplusWithStockLevelsPermission(): void
    {
        $this->_actAs(['accessPlugin-commerce', 'commerce-manageInventoryTransfers', 'commerce-manageInventoryStockLevels']);
        [$transfer, $hoodUid, $shirtUid] = $this->_createPendingTransfer('receiveSurplus', 5, ['rad-hood', 'hct-white']);

        // 2 more hoods arrived than were sent; they go straight to available, since only 5 were ever incoming
        $response = $this->_receive($transfer, [
            $hoodUid => ['accept' => 7],
            $shirtUid => ['accept' => 3],
        ]);
        self::assertEquals(200, $response->statusCode);
        $this->_assertReceived($transfer, 7, 0, 0, 7, $hoodUid);
        $this->_assertReceived($transfer, 3, 0, 2, 3, $shirtUid);

        // The hood surplus makes up the total, but 2 shirts are still outstanding
        /** @var Transfer $transfer */
        $transfer = Transfer::find()->id($transfer->id)->status(null)->one();
        self::assertSame(TransferStatusType::PARTIAL, $transfer->getTransferStatus());

        // Only units that were sent can be rejected
        $response = $this->_receive($transfer, [$shirtUid => ['reject' => 3]]);
        self::assertEquals(400, $response->statusCode);
        $this->_assertReceived($transfer, 3, 0, 2, 3, $shirtUid);

        // 1 of the 2 outstanding shirts is rejected, so only 1 accepted unit comes from incoming and the other 2 are surplus
        $response = $this->_receive($transfer, [$shirtUid => ['accept' => 3, 'reject' => 1]]);
        self::assertEquals(200, $response->statusCode);
        $this->_assertReceived($transfer, 6, 1, 0, 6, $shirtUid);

        /** @var Transfer $transfer */
        $transfer = Transfer::find()->id($transfer->id)->status(null)->one();
        self::assertSame(TransferStatusType::RECEIVED, $transfer->getTransferStatus());

        // The origin only ever gave up the 5 it sent of each item, so the surplus doesn't take it below zero
        foreach ([$hoodUid, $shirtUid] as $uid) {
            $detail = current(array_filter(Plugin::getInstance()->getTransfers()->getTransferDetailsByTransferId($transfer->id), fn($d) => $d->uid === $uid));
            $originLevel = Plugin::getInstance()->getInventory()->getInventoryLevel($detail->inventoryItemId, $transfer->originLocationId);
            self::assertSame(0, $originLevel->availableTotal);
            self::assertSame(0, $originLevel->onHandTotal);
        }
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

    public function testReceiveTransferRejectsInvalidTransferId(): void
    {
        $this->request->setBodyParams([
            'transferId' => ['id' => 1],
            'details' => [],
        ]);

        $this->expectException(BadRequestHttpException::class);
        $this->controller->runAction('receive-transfer');
    }

    public function testReceiveTransferRejectsNonArrayDetails(): void
    {
        [$transfer] = $this->_createPendingTransfer('receiveBadDetails', 5);
        $this->request->setBodyParams([
            'transferId' => $transfer->id,
            'details' => 'accept',
        ]);

        try {
            $this->controller->runAction('receive-transfer');
            self::fail('Non-array details should be refused.');
        } catch (BadRequestHttpException) {
        }

        $this->_assertReceived($transfer, 0, 0, 5, 0);
    }

    public function testReceiveTransferThrowsNotFoundForUnknownTransfer(): void
    {
        $this->request->setBodyParams([
            'transferId' => 999999999,
            'details' => [],
        ]);

        $this->expectException(NotFoundHttpException::class);
        $this->controller->runAction('receive-transfer');
    }

    public function testReceiveTransferRejectsDraftTransfer(): void
    {
        [$transfer, $uid] = $this->_createPendingTransfer('receiveDraft', 5, ['rad-hood'], false);

        $response = $this->_receive($transfer, [$uid => ['accept' => 5]]);
        self::assertEquals(400, $response->statusCode);
        $this->_assertReceived($transfer, 0, 0, 0, 0);
    }

    public function testReceiveTransferValidatesEveryItemBeforeChangingAny(): void
    {
        [$transfer, $hoodUid, $shirtUid] = $this->_createPendingTransfer('receiveMulti', 5, ['rad-hood', 'hct-white']);

        // The first item is valid, but the second is too many, so neither may change
        $response = $this->_receive($transfer, [
            $hoodUid => ['accept' => '5', 'reject' => ''],
            $shirtUid => ['accept' => '6', 'reject' => ''],
        ]);
        self::assertEquals(400, $response->statusCode);
        $this->_assertReceived($transfer, 0, 0, 5, 0, $hoodUid);
        $this->_assertReceived($transfer, 0, 0, 5, 0, $shirtUid);

        // Blank inputs, as the receive slideout submits them, count as zero
        $response = $this->_receive($transfer, [
            $hoodUid => ['accept' => '5', 'reject' => ''],
            $shirtUid => ['accept' => '', 'reject' => ''],
        ]);
        self::assertEquals(200, $response->statusCode);
        $this->_assertReceived($transfer, 5, 0, 0, 5, $hoodUid);
        $this->_assertReceived($transfer, 0, 0, 5, 0, $shirtUid);

        /** @var Transfer $transfer */
        $transfer = Transfer::find()->id($transfer->id)->status(null)->one();
        self::assertSame(TransferStatusType::PARTIAL, $transfer->getTransferStatus());
    }

    public function testReceiveTransferFailsWhileAnotherReceiptHoldsTheLock(): void
    {
        [$transfer, $uid] = $this->_createPendingTransfer('receiveLocked', 5);
        Craft::$app->set('mutex', new class() extends Mutex {
            protected function acquireLock($name, $timeout = 0): bool
            {
                return false;
            }

            protected function releaseLock($name): bool
            {
                return true;
            }
        });

        $response = $this->_receive($transfer, [$uid => ['accept' => 5]]);
        self::assertEquals(400, $response->statusCode);
        $this->_assertReceived($transfer, 0, 0, 5, 0);
    }

    public function testReceiveTransferReleasesTheLockAfterEachRequest(): void
    {
        [$transfer, $uid] = $this->_createPendingTransfer('receiveRelease', 5);
        // Refuses a lock that's still held, like the database mutex does for another request
        Craft::$app->set('mutex', new class() extends Mutex {
            private array $_held = [];

            protected function acquireLock($name, $timeout = 0): bool
            {
                if (isset($this->_held[$name])) {
                    return false;
                }
                $this->_held[$name] = true;
                return true;
            }

            protected function releaseLock($name): bool
            {
                unset($this->_held[$name]);
                return true;
            }
        });

        // A refused request must release the lock too, or the transfer could never be received again
        $response = $this->_receive($transfer, [$uid => ['accept' => 6]]);
        self::assertEquals(400, $response->statusCode);

        $response = $this->_receive($transfer, [$uid => ['accept' => 2]]);
        self::assertEquals(200, $response->statusCode);

        $response = $this->_receive($transfer, [$uid => ['accept' => 3]]);
        self::assertEquals(200, $response->statusCode);
        $this->_assertReceived($transfer, 5, 0, 0, 5);
    }

    /**
     * Creates a transfer with one detail of `$quantity` per SKU, and returns it followed by the detail UIDs in SKU order.
     *
     * @param string[] $skus
     * @return array{0: Transfer, 1: string}
     */
    private function _createPendingTransfer(string $handle, int $quantity, array $skus = ['rad-hood'], bool $markAsPending = true): array
    {
        $origin = new InventoryLocation(['name' => $handle . 'From', 'handle' => $handle . 'From']);
        $destination = new InventoryLocation(['name' => $handle . 'To', 'handle' => $handle . 'To']);
        Plugin::getInstance()->getInventoryLocations()->saveInventoryLocation($origin);
        Plugin::getInstance()->getInventoryLocations()->saveInventoryLocation($destination);

        $inventoryItemIds = [];
        $details = [];
        $updates = new UpdateInventoryLevelCollection();
        foreach ($skus as $sku) {
            $inventoryItemId = Variant::find()->sku($sku)->one()->inventoryItemId;
            $inventoryItemIds[] = $inventoryItemId;
            $details[] = new TransferDetail(['inventoryItemId' => $inventoryItemId, 'quantity' => $quantity]);

            $update = new UpdateInventoryLevel();
            $update->type = InventoryTransactionType::AVAILABLE->value;
            $update->updateAction = InventoryUpdateQuantityType::SET;
            $update->inventoryItemId = $inventoryItemId;
            $update->inventoryLocationId = $origin->id;
            $update->quantity = $quantity;
            $updates->push($update);
        }
        Plugin::getInstance()->getInventory()->executeUpdateInventoryLevels($updates);

        $transfer = new Transfer();
        $transfer->originLocationId = $origin->id;
        $transfer->destinationLocationId = $destination->id;
        $transfer->setDetails($details);
        Craft::$app->getElements()->saveElement($transfer, false);

        if ($markAsPending) {
            $transfer->setTransferStatus(TransferStatusType::PENDING);
            Craft::$app->getElements()->saveElement($transfer, false);
        }

        $uids = [];
        foreach (Plugin::getInstance()->getTransfers()->getTransferDetailsByTransferId($transfer->id) as $detail) {
            $uids[$detail->inventoryItemId] = $detail->uid;
        }

        return [$transfer, ...array_map(fn(int $id) => $uids[$id], $inventoryItemIds)];
    }

    /**
     * Signs in as a non-admin user who has only the given permissions.
     *
     * @param string[] $permissions
     */
    private function _actAs(array $permissions): void
    {
        $user = new class() extends User {
            public array $permissions = [];

            public function can(string $permission): bool
            {
                return in_array(strtolower($permission), $this->permissions, true);
            }
        };
        $user->id = 1;
        $user->permissions = array_map('strtolower', $permissions);

        Craft::$app->getUser()->setIdentity($user);
    }

    private function _receive(Transfer $transfer, array $details): \yii\web\Response
    {
        $this->request->setBodyParams([
            'transferId' => $transfer->id,
            'details' => $details,
        ]);
        // Every request in a test shares the app's response, so clear the status code a previous failure set
        Craft::$app->getResponse()->setStatusCode(200);

        return $this->controller->runAction('receive-transfer');
    }

    private function _assertReceived(Transfer $transfer, int $accepted, int $rejected, int $incoming, int $available, ?string $uid = null): void
    {
        $details = Plugin::getInstance()->getTransfers()->getTransferDetailsByTransferId($transfer->id);
        $detail = $uid === null ? $details[0] : current(array_filter($details, fn($d) => $d->uid === $uid));
        self::assertSame($accepted, $detail->quantityAccepted);
        self::assertSame($rejected, $detail->quantityRejected);

        // A location that has never had this item has no level yet, which means zero
        $level = Plugin::getInstance()->getInventory()->getInventoryLevel($detail->inventoryItemId, $transfer->destinationLocationId);
        self::assertSame($incoming, $level?->incomingTotal ?? 0);
        self::assertSame($available, $level?->availableTotal ?? 0);
    }
}

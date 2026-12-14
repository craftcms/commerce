<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\elements\transfer;

use Codeception\Test\Unit;
use Craft;
use craft\commerce\elements\Transfer;
use craft\commerce\elements\Variant;
use craft\commerce\models\TransferDetail;
use craft\elements\User;
use craftcommercetests\fixtures\CustomerFixture;
use craftcommercetests\fixtures\ProductFixture;
use UnitTester;
use yii\behaviors\TimestampBehavior;

/**
 * TransferTest
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.7.8
 */
class TransferTest extends Unit
{
    /**
     * @var UnitTester
     */
    protected $tester;

    public function _fixtures(): array
    {
        return [
            'customer' => [
                'class' => CustomerFixture::class,
            ],
            'products' => [
                'class' => ProductFixture::class,
            ],
        ];
    }

    public function testManageInventoryTransfersPermission(): void
    {
        /** @var User $user */
        $user = $this->tester->grabFixture('customer')->getElement('customer2');
        $transfer = new Transfer();

        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, []);
        $user = Craft::$app->getUsers()->getUserById($user->id);
        self::assertFalse($transfer->canView($user));
        self::assertFalse($transfer->canSave($user));
        self::assertFalse($transfer->canDelete($user));

        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, ['commerce-manageInventoryTransfers']);
        $user = Craft::$app->getUsers()->getUserById($user->id);
        self::assertTrue($transfer->canView($user));
        self::assertTrue($transfer->canSave($user));
        self::assertTrue($transfer->canDelete($user));
    }

    public function testSetDetailsIgnoresBehaviorsAndEventHandlers(): void
    {
        $inventoryItemId = Variant::find()->sku('rad-hood')->one()->inventoryItemId;
        $handlerCalled = false;
        $transfer = new Transfer();
        $transfer->setDetails([
            [
                'uid' => 'detail-1',
                'inventoryItemId' => $inventoryItemId,
                'quantity' => 3,
                'on init' => function() use (&$handlerCalled) {
                    $handlerCalled = true;
                },
                'as demo' => ['class' => TimestampBehavior::class],
            ],
            [
                'uid' => 'detail-2',
                'quantity' => 1,
            ],
        ]);

        self::assertFalse($handlerCalled);

        $details = $transfer->getDetails();
        self::assertCount(1, $details);

        $detail = reset($details);
        self::assertInstanceOf(TransferDetail::class, $detail);
        self::assertNull($detail->getBehavior('demo'));
        self::assertSame('detail-1', $detail->uid);
        self::assertSame($inventoryItemId, $detail->inventoryItemId);
        self::assertSame(3, $detail->quantity);
    }
}

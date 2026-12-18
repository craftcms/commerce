<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\services;

use Craft;
use craft\commerce\base\InventoryMovementInterface;
use craft\commerce\base\Purchasable;
use craft\commerce\collections\InventoryMovementCollection;
use craft\commerce\collections\UpdateInventoryLevelCollection;
use craft\commerce\db\Table;
use craft\commerce\elements\Order;
use craft\commerce\enums\InventoryTransactionType;
use craft\commerce\enums\InventoryUpdateQuantityType;
use craft\commerce\enums\LineItemType;
use craft\commerce\enums\OrderNoticeType;
use craft\commerce\events\InventoryMovementEvent;
use craft\commerce\events\UpdateInventoryLevelEvent;
use craft\commerce\models\inventory\InventoryCommittedMovement;
use craft\commerce\models\inventory\InventoryManualMovement;
use craft\commerce\models\inventory\UpdateInventoryLevel;
use craft\commerce\models\inventory\UpdateInventoryLevelInTransfer;
use craft\commerce\models\InventoryFulfillmentLevel;
use craft\commerce\models\InventoryItem;
use craft\commerce\models\InventoryLevel;
use craft\commerce\models\InventoryLocation;
use craft\commerce\models\InventoryTransaction;
use craft\commerce\models\OrderNotice;
use craft\commerce\Plugin;
use craft\commerce\records\InventoryItem as InventoryItemRecord;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\Db;
use Illuminate\Support\Collection;
use yii\base\Component;
use yii\base\InvalidConfigException;
use yii\db\Exception;
use yii\db\Expression;

/**
 * Inventory service.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.0.0
 */
class Inventory extends Component
{
    /**
     * @event UpdateInventoryLevelEvent The event that is triggered after an inventory level update is executed.
     *
     * ```php
     * use craft\commerce\events\UpdateInventoryLevelEvent;
     * use craft\commerce\services\Inventory;
     * use craft\commerce\models\inventory\UpdateInventoryLevel;
     * use yii\base\Event;
     *
     * Event::on(
     *     Inventory::class,
     *     Inventory::EVENT_AFTER_EXECUTE_UPDATE_INVENTORY_LEVEL,
     *     function(UpdateInventoryLevelEvent $event) {
     *         // @var UpdateInventoryLevel $updateInventoryLevel
     *         $updateInventoryLevel = $event->updateInventoryLevel;
     *     }
     * );
     * ```
     */
    public const EVENT_AFTER_EXECUTE_UPDATE_INVENTORY_LEVEL = 'afterExecuteUpdateInventoryLevel';

    /**
     * @event InventoryMovementEvent The event that is triggered after an inventory movement is executed.
     *
     * ```php
     * use craft\commerce\events\InventoryMovementEvent;
     * use craft\commerce\services\Inventory;
     * use craft\commerce\base\InventoryMovementInterface;
     * use yii\base\Event;
     *
     * Event::on(
     *     Inventory::class,
     *     Inventory::EVENT_AFTER_EXECUTE_INVENTORY_MOVEMENT,
     *     function(InventoryMovementEvent $event) {
     *         // @var InventoryMovementInterface $inventoryMovement
     *         $inventoryMovement = $event->inventoryMovement;
     *     }
     * );
     * ```
     */
    public const EVENT_AFTER_EXECUTE_INVENTORY_MOVEMENT = 'afterExecuteInventoryMovement';

    /**
     * @param Purchasable $purchasable
     * @return Collection<InventoryLevel>
     */
    public function getInventoryLevelsForPurchasable(Purchasable $purchasable): Collection
    {
        $inventoryLevels = collect();

        if (!$purchasable->id) {
            return $inventoryLevels; // empty collection
        }

        // Self-heal a missing inventory item id so callers get accurate levels
        // even when the purchasable was loaded before its row was created.
        if (!$purchasable->inventoryItemId && $purchasable::hasInventory()) {
            $this->getInventoryItemByPurchasable($purchasable);
        }

        if (!$purchasable->inventoryItemId) {
            return $inventoryLevels; // empty collection
        }

        $storeId = $purchasable->getStore()->id;
        $storeInventoryLocations = Plugin::getInstance()->getInventoryLocations()->getInventoryLocations($storeId);

        foreach ($storeInventoryLocations as $inventoryLocation) {
            $inventoryLevel = $this->getInventoryLevel($purchasable->inventoryItemId, $inventoryLocation->id);

            if (!$inventoryLevel) {
                continue;
            }
            $inventoryLevels->push($inventoryLevel);
        }

        return $inventoryLevels;
    }

    /**
     * @param Purchasable $purchasable
     * @return InventoryItem
     */
    public function getInventoryItemByPurchasable(Purchasable $purchasable): InventoryItem
    {
        // Self-heal: if the purchasable has somehow ended up without an associated
        // inventory item (e.g. due to a draft-apply or duplicate path that didn't
        // create one), find or create one before returning.
        if (!$purchasable->inventoryItemId && $purchasable->id) {
            $record = $this->ensureInventoryItemRecord($purchasable);
            if ($record) {
                $purchasable->inventoryItemId = $record->id;
            }
        }

        return $this->getInventoryItemById($purchasable->inventoryItemId);
    }

    /**
     * Finds or creates the inventory item record for the given purchasable, always
     * keyed by its canonical id so drafts and revisions resolve to the same row as
     * their canonical. Returns null if the purchasable type does not track inventory
     * or there is no canonical id yet.
     *
     * @param Purchasable $purchasable
     * @return InventoryItemRecord|null
     * @since 5.6.4
     */
    public function ensureInventoryItemRecord(Purchasable $purchasable): ?InventoryItemRecord
    {
        if (!$purchasable::hasInventory()) {
            return null;
        }

        $canonicalId = $purchasable->getCanonicalId();
        if (!$canonicalId) {
            return null;
        }

        /** @var InventoryItemRecord|null $record */
        $record = InventoryItemRecord::find()
            ->where(['purchasableId' => $canonicalId])
            ->one();

        if (!$record) {
            $record = new InventoryItemRecord();
            $record->purchasableId = $canonicalId;
            $record->countryCodeOfOrigin = '';
            $record->administrativeAreaCodeOfOrigin = '';
            $record->harmonizedSystemCode = '';
            $record->save();
        }

        return $record;
    }

    /**
     * @param int $id
     * @return InventoryItem
     */
    public function getInventoryItemById(int $id): InventoryItem
    {
        $inventoryItem = $this->getInventoryItemQuery()
            ->where(['id' => $id])
            ->one();

        return $this->_populateInventoryItem($inventoryItem);
    }

    /**
     * @param array<int> $ids
     * @return Collection<InventoryItem>
     */
    public function getInventoryItemsByIds(array $ids): Collection
    {
        $inventoryItemsResults = $this->getInventoryItemQuery()
            ->where(['id' => $ids])
            ->all();

        $inventoryItems = collect();
        foreach ($inventoryItemsResults as $inventoryItem) {
            $inventoryItems->push($this->_populateInventoryItem($inventoryItem));
        }

        return $inventoryItems;
    }

    /**
     * Returns an inventory level model which is the sum of all inventory movements types for an item in a location.
     *
     * @param InventoryItem|int $inventoryItem
     * @param InventoryLocation|int $inventoryLocation
     * @param bool $withTrashed
     * @return ?InventoryLevel
     */
    public function getInventoryLevel(InventoryItem|int $inventoryItem, InventoryLocation|int $inventoryLocation, bool $withTrashed = false): ?InventoryLevel
    {
        $inventoryItemId = $inventoryItem instanceof InventoryItem ? $inventoryItem->id : $inventoryItem;
        $inventoryLocationId = $inventoryLocation instanceof InventoryLocation ? $inventoryLocation->id : $inventoryLocation;

        $result = $this->getInventoryLevelQuery(withTrashed: $withTrashed, inventoryLocationId: $inventoryLocationId)
            ->andWhere([
                'inventoryLocationId' => $inventoryLocationId,
                'inventoryItemId' => $inventoryItemId,
            ])->one();

        if (!$result) {
            return null;
        }

        return $this->_populateInventoryLevel($result);
    }

    /**
     * @param InventoryItem $inventoryItem
     * @param bool $validate
     * @return bool
     * @throws InvalidConfigException
     */
    public function saveInventoryItem(InventoryItem $inventoryItem, bool $validate = true): bool
    {
        /** @var ?InventoryItemRecord $inventoryItemRecord */
        $inventoryItemRecord = InventoryItemRecord::find()
            ->where(['id' => $inventoryItem->id])
            ->one();

        if ($inventoryItemRecord === null) {
            throw new InvalidConfigException('No inventory item exists with the ID “' . $inventoryItem->id . '”');
        }

        $inventoryItemRecord->purchasableId = $inventoryItem->purchasableId;
        $inventoryItemRecord->countryCodeOfOrigin = $inventoryItem->countryCodeOfOrigin;
        $inventoryItemRecord->administrativeAreaCodeOfOrigin = $inventoryItem->administrativeAreaCodeOfOrigin;
        $inventoryItemRecord->harmonizedSystemCode = $inventoryItem->harmonizedSystemCode;

        return $inventoryItemRecord->save();
    }

    /**
     * @param array $data
     * @return InventoryItem
     */
    private function _populateInventoryItem(array $data): InventoryItem
    {
        return new InventoryItem($data);
    }

    /**
     * @param array $data
     * @return InventoryTransaction
     */
    private function _populateInventoryTransaction(array $data): InventoryTransaction
    {
        return new InventoryTransaction($data);
    }

    /**
     * @param array $data
     * @return InventoryLevel
     */
    private function _populateInventoryLevel(array $data): InventoryLevel
    {
        unset($data['purchasableId']);
        return new InventoryLevel($data);
    }

    /**
     * @param array $data
     * @return InventoryFulfillmentLevel
     */
    private function _populateInventoryFulfillmentLevel(array $data): InventoryFulfillmentLevel
    {
        return new InventoryFulfillmentLevel($data);
    }

    /**
     * Returns a query for fulfillment levels: the committed and fulfilled stock of each order line item, per inventory
     * item and inventory location.
     *
     * @return Query
     */
    private function _createInventoryFulfillmentLevelQuery(): Query
    {
        return (new Query())
            ->select([
                '[[it.lineItemId]]',
                '[[li.orderId]]',
                '[[it.inventoryItemId]]',
                '[[it.inventoryLocationId]]',

                'SUM(CASE WHEN (([[it.type]] = :committedType AND [[it.quantity]] > 0) OR ([[it.type]] = :fulfilledType AND [[it.quantity]] < 0)) THEN [[it.quantity]] ELSE 0 END) AS committedQuantity',

                'SUM(CASE WHEN [[it.type]] = :committedType THEN [[it.quantity]] ELSE 0 END) AS outstandingCommittedQuantity',
                'SUM(CASE WHEN [[it.type]] = :fulfilledType THEN [[it.quantity]] ELSE 0 END) AS fulfilledQuantity',
            ])
            ->from(['it' => Table::INVENTORYTRANSACTIONS])
            ->innerJoin(['li' => Table::LINEITEMS], '[[li.id]] = [[it.lineItemId]]')
            ->where(['[[it.type]]' => [InventoryTransactionType::COMMITTED->value, InventoryTransactionType::FULFILLED->value]])
            ->groupBy([
                '[[it.lineItemId]]',
                '[[li.orderId]]',
                '[[it.inventoryItemId]]',
                '[[it.inventoryLocationId]]',
            ])
            ->params([
                ':committedType' => InventoryTransactionType::COMMITTED->value,
                ':fulfilledType' => InventoryTransactionType::FULFILLED->value,
            ]);
    }

    /**
     * @param InventoryLocation $inventoryLocation
     * @param bool $withTrashed
     * @return Collection
     * @throws InvalidConfigException
     */
    public function getInventoryLocationLevels(InventoryLocation $inventoryLocation, bool $withTrashed = false): Collection
    {
        $levels = $this->getInventoryLevelQuery(withTrashed: $withTrashed, inventoryLocationId: $inventoryLocation->id)
            ->andWhere(['inventoryLocationId' => $inventoryLocation->id])
            ->andWhere(['not', ['elements.id' => null]])
            ->collect();

        $inventoryItems = Plugin::getInstance()->getInventory()->getInventoryItemsByIds($levels->pluck('inventoryItemId')->unique()->toArray());
        return $levels->map(function($level) use ($inventoryItems) {
            $inventoryLevel = $this->_populateInventoryLevel($level);
            if ($item = $inventoryItems->firstWhere('id', $level['inventoryItemId'])) {
                $inventoryLevel->setInventoryItem($item);
            }
            return $inventoryLevel;
        });
    }

    /**
     * Returns the totals for inventory items grouped by location and purchasable/inventoryItem.
     *
     * @param int|null $limit
     * @param int|null $offset
     * @param bool $withTrashed
     * @return Query
     */
    public function getInventoryLevelQuery(?int $limit = null, ?int $offset = null, bool $withTrashed = false, ?int $inventoryLocationId = null): Query
    {
        $inventoryTotals = (new Query())
            ->select([
                'inventoryLocationId' => '[[il.id]]',
                'inventoryItemId' => '[[ii.id]]',
                'type' => '[[it.type]]',
                'quantity' => (new Expression('COALESCE(SUM([[it.quantity]]), 0)')),
            ])
            ->from(['il' => Table::INVENTORYLOCATIONS]) // we want a record for every location and...
            ->join('CROSS JOIN', ['ii' => Table::INVENTORYITEMS]) // ...every inventory item
            ->leftJoin(['it' => Table::INVENTORYTRANSACTIONS], "[[il.id]] = [[it.inventoryLocationId]] AND [[ii.id]] = [[it.inventoryItemId]]")
            ->groupBy(['[[il.id]]', '[[ii.id]]', '[[it.type]]']);

        // Scoping the location in the subquery prevents the CROSS JOIN from expanding
        // to all locations × all items before the outer WHERE can filter it down.
        if ($inventoryLocationId !== null) {
            $inventoryTotals->andWhere(['il.id' => $inventoryLocationId]);
        }

        $query = (new Query())
            ->select([
                '[[ii.id]] as inventoryItemId',
                '[[ii.purchasableId]] as purchasableId',
                '[[it.inventoryLocationId]] as inventoryLocationId',
                'SUM(CASE WHEN [[it.type]] = \'available\' THEN [[it.quantity]] ELSE 0 END) as availableTotal',
                'SUM(CASE WHEN [[it.type]] = \'committed\' THEN [[it.quantity]] ELSE 0 END) as committedTotal',
                'SUM(CASE WHEN [[it.type]] = \'reserved\' THEN [[it.quantity]] ELSE 0 END) as reservedTotal',
                'SUM(CASE WHEN [[it.type]] = \'damaged\' THEN [[it.quantity]] ELSE 0 END) as damagedTotal',
                'SUM(CASE WHEN [[it.type]] = \'safety\' THEN [[it.quantity]] ELSE 0 END) as safetyTotal',
                'SUM(CASE WHEN [[it.type]] = \'qualityControl\' THEN [[it.quantity]] ELSE 0 END) as qualityControlTotal',
                'SUM(CASE WHEN [[it.type]] = \'incoming\' THEN [[it.quantity]] ELSE 0 END) as incomingTotal',
                'SUM(CASE WHEN [[it.type]] IN (\'qualityControl\',\'safety\',\'damaged\',\'reserved\') THEN [[it.quantity]] ELSE 0 END) as unavailableTotal',
                'SUM(CASE WHEN [[it.type]] IN (\'qualityControl\',\'safety\',\'damaged\',\'reserved\', \'available\', \'committed\') THEN [[it.quantity]] ELSE 0 END) as onHandTotal',
            ])
            ->from(['ii' => Table::INVENTORYITEMS])
            ->leftJoin(['it' => $inventoryTotals], '[[it.inventoryItemId]] = [[ii.id]]')
            ->groupBy(["[[ii.id]]", "[[ii.purchasableId]]", "[[it.inventoryLocationId]]"])
            ->limit($limit)
            ->offset($offset);

        $query->leftJoin(
            ['elements' => CraftTable::ELEMENTS],
            '[[ii.purchasableId]] = [[elements.id]] AND [[elements.draftId]] IS NULL AND [[elements.revisionId]] IS NULL'
        );

        if (!$withTrashed) {
            $query->andWhere(['elements.dateDeleted' => null]);
        }

        return $query;
    }

    /**
     * @return Query
     */
    public function getInventoryItemQuery(): Query
    {
        return (new Query())
            ->select([
                'id',
                'purchasableId',
                'countryCodeOfOrigin',
                'administrativeAreaCodeOfOrigin',
                'harmonizedSystemCode',
            ])
            ->from(Table::INVENTORYITEMS);
    }

    /**
     * @param UpdateInventoryLevelCollection $updateInventoryLevels
     * @return bool
     * @throws Exception
     */
    public function executeUpdateInventoryLevels(UpdateInventoryLevelCollection $updateInventoryLevels): bool
    {
        if ($updateInventoryLevels->count() < 1) {
            return true;
        }

        $lockKeys = $updateInventoryLevels
            ->map(fn(UpdateInventoryLevel $level) => $this->_ledgerLockKey($level->inventoryLocationId, $level->inventoryItemId))
            ->all();

        $this->_withLedgerLocks($lockKeys, true, function() use ($updateInventoryLevels): void {
            $transaction = Craft::$app->getDb()->beginTransaction();

            try {
                foreach ($updateInventoryLevels as $updateInventoryLevel) {
                    if ($updateInventoryLevel->updateAction === InventoryUpdateQuantityType::SET) {
                        $this->_setInventoryLevel($updateInventoryLevel);
                    } else {
                        $this->_adjustInventoryLevel($updateInventoryLevel);
                    }
                }

                $transaction->commit();
            } catch (\Exception $e) {
                $transaction->rollBack();
                throw $e;
            }
        });

        // @TODO Consider pushing updateStoreStockCache() into a queued job so inventory updates don't block on cache regeneration
        // Update all purchasables stock
        foreach ($updateInventoryLevels->getPurchasables() as $purchasable) {
            Plugin::getInstance()->getPurchasables()->updateStoreStockCache($purchasable, true);
        }

        // Trigger event for each successful update
        foreach ($updateInventoryLevels as $updateInventoryLevel) {
            if ($this->hasEventHandlers(self::EVENT_AFTER_EXECUTE_UPDATE_INVENTORY_LEVEL)) {
                $this->trigger(self::EVENT_AFTER_EXECUTE_UPDATE_INVENTORY_LEVEL, new UpdateInventoryLevelEvent([
                    'updateInventoryLevel' => $updateInventoryLevel,
                ]));
            }
        }

        return true;
    }

    /**
     * Returns the mutex key that serializes ledger writes for an inventory item at a location.
     */
    private function _ledgerLockKey(?int $inventoryLocationId, ?int $inventoryItemId): string
    {
        return "commerce:inventory-ledger:$inventoryLocationId:$inventoryItemId";
    }

    /**
     * Runs a ledger write while holding the given item/location locks.
     *
     * Locks are acquired in a consistent order. When the write runs inside an outer DB transaction, Craft’s mutex
     * keeps them until that transaction completes, so other requests never read a balance that isn’t committed yet.
     *
     * When `$requireLocks` is false, a lock that can’t be acquired is logged and the write runs without it, as
     * ledger writes did before they were locked. Order completion uses this so a busy lock can’t interrupt checkout
     * after the order has already been saved as complete.
     *
     * @param string[] $keys
     * @throws Exception if `$requireLocks` is true and a lock can’t be acquired
     */
    private function _withLedgerLocks(array $keys, bool $requireLocks, callable $write): mixed
    {
        $mutex = Craft::$app->getMutex();
        $keys = array_values(array_unique($keys));
        sort($keys, SORT_STRING);
        $acquired = [];

        try {
            foreach ($keys as $key) {
                if (!$mutex->acquire($key, 5)) {
                    if ($requireLocks) {
                        throw new Exception("Unable to acquire the inventory lock “{$key}”.");
                    }

                    Craft::warning("Unable to acquire the inventory lock “{$key}”. Writing inventory movements without the remaining locks.", __METHOD__);
                    break;
                }

                $acquired[] = $key;
            }

            return $write();
        } finally {
            foreach (array_reverse($acquired) as $key) {
                $mutex->release($key);
            }
        }
    }

    /**
     * @param int $inventoryItemId
     * @param int $quantity
     * @param array $updateInventoryLevelAttributes
     * @return void
     * @throws Exception
     * @throws InvalidConfigException
     * @since 5.3.0
     */
    public function updateInventoryLevel(int $inventoryItemId, int $quantity, array $updateInventoryLevelAttributes = [])
    {
        $updateInventoryLevelAttributes += [
            'quantity' => $quantity,
            'updateAction' => InventoryUpdateQuantityType::SET,
            'inventoryLocationId' => Plugin::getInstance()->getInventoryLocations()->getAllInventoryLocations()->first()->id,
            'type' => InventoryTransactionType::AVAILABLE->value,
        ];

        $updateInventoryLevel = new UpdateInventoryLevel($updateInventoryLevelAttributes);
        $updateInventoryLevel->inventoryItemId = $inventoryItemId;

        $updateInventoryLevels = UpdateInventoryLevelCollection::make();
        $updateInventoryLevels->push($updateInventoryLevel);

        Plugin::getInstance()->getInventory()->executeUpdateInventoryLevels($updateInventoryLevels);
    }

    /**
     * @param Purchasable $purchasable
     * @param int $quantity
     * @param array $updateInventoryLevelAttributes
     * @return void
     * @throws Exception
     * @throws InvalidConfigException
     * @throws \craft\errors\DeprecationException
     * @since 5.3.0
     */
    public function updatePurchasableInventoryLevel(Purchasable $purchasable, int $quantity, array $updateInventoryLevelAttributes = [])
    {
        $inventoryLocation = $purchasable->getStore()->getInventoryLocations()->first();

        if (!$inventoryLocation) {
            // If no inventory location exists, we can't update inventory
            // @TODO Change this method's return type and either return false or throw a typed exception when no inventory location is available, so callers can react instead of silently succeeding
            return;
        }

        $updateInventoryLevelAttributes += [
            'quantity' => $quantity,
            'updateAction' => InventoryUpdateQuantityType::SET,
            'inventoryItemId' => $purchasable->inventoryItemId,
            'inventoryLocationId' => $inventoryLocation->id,
            'type' => InventoryTransactionType::AVAILABLE->value,
        ];

        $this->updateInventoryLevel($purchasable->inventoryItemId, $quantity, $updateInventoryLevelAttributes);

        // Clear the stock cache for the class instance
        unset($purchasable->stock); // set _stock to null
    }

    /**
     * @param UpdateInventoryLevel|UpdateInventoryLevelInTransfer $updateInventoryLevel
     * @return bool
     */
    private function _setInventoryLevel(UpdateInventoryLevel|UpdateInventoryLevelInTransfer $updateInventoryLevel): bool
    {
        $tableName = Table::INVENTORYTRANSACTIONS;

        if ($updateInventoryLevel->type === 'onHand') {
            $types = collect(InventoryTransactionType::onHand())->pluck('value');
        } else {
            $types = [$updateInventoryLevel->type];
        }
        $quantityQuery = (new Query())
            ->select([':quantity - COALESCE(SUM(quantity), 0)'])
            ->from($tableName)
            ->where([
                'type' => $types,
                'inventoryItemId' => $updateInventoryLevel->inventoryItemId,
                'inventoryLocationId' => $updateInventoryLevel->inventoryLocationId,
            ])
            ->params([':quantity' => $updateInventoryLevel->quantity])
            ->scalar();

        $type = $updateInventoryLevel->type;
        if ($updateInventoryLevel->type === 'onHand') {
            $type = InventoryTransactionType::AVAILABLE->value;
        }

        $data = [
            'quantity' => $quantityQuery,
            'type' => $type,
            'inventoryItemId' => $updateInventoryLevel->inventoryItemId,
            'inventoryLocationId' => $updateInventoryLevel->inventoryLocationId,
            'note' => $updateInventoryLevel->note,
            'movementHash' => $this->getMovementHash(),
            'dateCreated' => Db::prepareDateForDb(new \DateTime()),
            'userId' => Craft::$app->getUser()->getIdentity()?->id,
        ];

        if ($updateInventoryLevel instanceof UpdateInventoryLevelInTransfer) {
            $data['transfer'] = $updateInventoryLevel->transferId;
        }

        Craft::$app->db->createCommand()
            ->insert($tableName, $data)->execute();

        return true;
    }

    /**
     * @param UpdateInventoryLevel|UpdateInventoryLevelInTransfer $updateInventoryLevel
     * @return bool
     */
    private function _adjustInventoryLevel(UpdateInventoryLevel|UpdateInventoryLevelInTransfer $updateInventoryLevel): bool
    {
        $tableName = Table::INVENTORYTRANSACTIONS;

        $type = $updateInventoryLevel->type;
        if ($updateInventoryLevel->type === 'onHand') {
            $type = 'available';
        }

        Craft::$app->db->createCommand()
            ->insert($tableName, [
                'quantity' => $updateInventoryLevel->quantity,
                'type' => $type,
                'inventoryItemId' => $updateInventoryLevel->inventoryItemId,
                'inventoryLocationId' => $updateInventoryLevel->inventoryLocationId,
                'movementHash' => $this->getMovementHash(),
                'dateCreated' => Db::prepareDateForDb(new \DateTime()),
                'note' => $updateInventoryLevel->note,
                'transferId' => $updateInventoryLevel->transferId,
                'lineItemId' => $updateInventoryLevel->lineItemId,
            ])
            ->execute();

        return true;
    }

    /**
     *
     * @param InventoryMovementCollection $inventoryMovements
     * @return bool
     * @throws \yii\db\Exception
     */
    public function executeInventoryMovements(InventoryMovementCollection $inventoryMovements): bool
    {
        return $this->_executeInventoryMovements($inventoryMovements, true);
    }

    /**
     * @param InventoryMovementCollection $inventoryMovements
     * @param bool $requireLocks Whether to fail if an item/location lock can’t be acquired. See [[_withLedgerLocks()]].
     * @return bool
     * @throws \yii\db\Exception
     */
    private function _executeInventoryMovements(InventoryMovementCollection $inventoryMovements, bool $requireLocks): bool
    {
        $lockKeys = $inventoryMovements
            ->flatMap(fn(InventoryMovementInterface $movement) => [
                $this->_ledgerLockKey($movement->getFromInventoryLocation()->id, $movement->getInventoryItem()?->id),
                $this->_ledgerLockKey($movement->getToInventoryLocation()->id, $movement->getInventoryItem()?->id),
            ])
            ->all();

        $saved = $this->_withLedgerLocks($lockKeys, $requireLocks, function() use ($inventoryMovements): bool {
            $tableName = Table::INVENTORYTRANSACTIONS;

            $db = Craft::$app->getDb();
            $transaction = $db->beginTransaction();

            try {
                /** @var InventoryMovementInterface $inventoryMovement */
                foreach ($inventoryMovements as $inventoryMovement) {
                    if (!$inventoryMovement->isValid()) {
                        $transaction->rollBack();
                        return false;
                    }

                    $movementDate = Db::prepareDateForDb(new \DateTime());

                    // First insert operation
                    $fromInsertResult = $db->createCommand()
                        ->insert($tableName, [
                            'quantity' => -$inventoryMovement->getQuantity(),
                            'type' => $inventoryMovement->getFromInventoryTransactionType()->value,
                            'inventoryItemId' => $inventoryMovement->getInventoryItem()->id,
                            'inventoryLocationId' => $inventoryMovement->getFromInventoryLocation()->id,
                            'movementHash' => $inventoryMovement->getInventoryMovementHash(),
                            'dateCreated' => $movementDate,
                            'transferId' => $inventoryMovement->getTransferId(),
                            'lineItemId' => $inventoryMovement->getLineItemId(),
                            'userId' => $inventoryMovement->getUserId(),
                            'note' => $inventoryMovement->getNote(),
                        ])
                        ->execute();

                    if (!$fromInsertResult) {
                        $transaction->rollBack();
                        return false;
                    }

                    // Second insert operation
                    $toInsertResult = $db->createCommand()
                        ->insert($tableName, [
                            'quantity' => $inventoryMovement->getQuantity(),
                            'type' => $inventoryMovement->getToInventoryTransactionType()->value,
                            'inventoryItemId' => $inventoryMovement->getInventoryItem()->id,
                            'inventoryLocationId' => $inventoryMovement->getToInventoryLocation()->id,
                            'movementHash' => $inventoryMovement->getInventoryMovementHash(),
                            'dateCreated' => $movementDate,
                            'transferId' => $inventoryMovement->getTransferId(),
                            'lineItemId' => $inventoryMovement->getLineItemId(),
                            'userId' => $inventoryMovement->getUserId(),
                            'note' => $inventoryMovement->getNote(),
                        ])
                        ->execute();

                    if (!$toInsertResult) {
                        $transaction->rollBack();
                        return false;
                    }
                }

                $transaction->commit();
                return true;
            } catch (\Exception $e) {
                $transaction->rollBack();
                throw $e;
            }
        });

        if (!$saved) {
            return false;
        }

        // @TODO Consider pushing the per-movement updateStoreStockCache() calls into a queued job so large batch movements don't block on cache regeneration
        foreach ($inventoryMovements as $inventoryMovement) {
            // Update all purchasables stock
            $purchasable = $inventoryMovement->getInventoryItem()->getPurchasable();
            if ($purchasable) {
                Plugin::getInstance()->getPurchasables()->updateStoreStockCache($purchasable, true);
            }
        }

        // Trigger event for each successful movement
        foreach ($inventoryMovements as $inventoryMovement) {
            if ($this->hasEventHandlers(self::EVENT_AFTER_EXECUTE_INVENTORY_MOVEMENT)) {
                $this->trigger(self::EVENT_AFTER_EXECUTE_INVENTORY_MOVEMENT, new InventoryMovementEvent([
                    'inventoryMovement' => $inventoryMovement,
                ]));
            }
        }

        return true;
    }


    /**
     * @return string
     */
    public function getMovementHash(): string
    {
        return md5(uniqid((string)mt_rand(), true));
    }

    /**
     * @param InventoryItem|int $inventoryItem
     * @param InventoryLocation|int $inventoryLocation
     * @return array
     */
    public function getUnfulfilledOrders(InventoryItem|int $inventoryItem, InventoryLocation|int $inventoryLocation): array
    {
        $inventoryItemId = $inventoryItem instanceof InventoryItem ? $inventoryItem->id : $inventoryItem;
        $inventoryLocationId = $inventoryLocation instanceof InventoryLocation ? $inventoryLocation->id : $inventoryLocation;

        $inventoryLevel = $this->getInventoryLevel($inventoryItemId, $inventoryLocationId);

        if ($inventoryLevel->committedTotal <= 0) {
            return [];
        }

        // Get orders that have line items for this inventory level item
        $orderIds = (new Query())
            ->select(['lineItems.orderId'])
            ->from(['lineItems' => Table::LINEITEMS])
            ->leftJoin(['orders' => Table::ORDERS], '[[lineItems.orderId]] = [[orders.id]]')
            ->leftJoin(['it' => Table::INVENTORYTRANSACTIONS], '[[it.lineItemId]] = [[lineItems.id]]')
            ->where(['orders.isCompleted' => true])
            ->andWhere(['it.inventoryItemId' => $inventoryItemId])
            ->andWhere(['it.inventoryLocationId' => $inventoryLocationId])
            ->andWhere(['it.type' => InventoryTransactionType::COMMITTED->value])
            ->groupBy(['lineItems.orderId', 'lineItems.id'])
            ->having(new Expression('SUM([[it.quantity]]) > 0'))
            ->column();

        return Order::find()
            ->id($orderIds)
            ->all();
    }

    /**
     * @return Query
     */
    public function getTransactionQuery(): Query
    {
        return (new Query())
            ->select([
                'inventoryLocationId',
                'inventoryItemId',
                'movementHash',
                'quantity',
                'type',
                'note',
                'transferId',
                'lineItemId',
                'userId',
                'dateCreated',
            ])
            ->orderBy(['dateCreated' => SORT_DESC])
            ->from(Table::INVENTORYTRANSACTIONS);
    }

    /**
     * @param InventoryItem $inventoryItem
     * @param InventoryLocation $inventoryLocation
     * @return Collection
     */
    public function getInventoryTransactions(InventoryItem $inventoryItem, InventoryLocation $inventoryLocation): Collection
    {
        $transactions = $this->getTransactionQuery()
            ->where(['inventoryItemId' => $inventoryItem->id, 'inventoryLocationId' => $inventoryLocation->id])
            ->all();

        foreach ($transactions as $key => $transaction) {
            $transactions[$key] = $this->_populateInventoryTransaction($transaction);
        }

        return collect($transactions);
    }

    /**
     * @param Order $order
     * @return Collection<InventoryFulfillmentLevel>
     * @throws InvalidConfigException
     * @throws \craft\errors\DeprecationException
     */
    public function getInventoryFulfillmentLevels(Order $order): Collection
    {
        // We don’t limit this to the orders store locations since we want to show all locations that have historical inventory for the order.
        $locations = Plugin::getInstance()->getInventoryLocations()->getAllInventoryLocations();

        $inventoryFulfillmentLevels = [];
        foreach ($locations as $location) {
            $data = $this->_createInventoryFulfillmentLevelQuery()
                ->andWhere([
                    '[[li.orderId]]' => $order->id,
                    '[[it.inventoryLocationId]]' => $location->id,
                ])
                ->all();

            foreach ($data as $row) {
                $inventoryFulfillmentLevels[] = $this->_populateInventoryFulfillmentLevel($row);
            }
        }

        return collect($inventoryFulfillmentLevels);
    }

    /**
     * Returns the fulfillment levels of an inventory item that still have stock to fulfill (outstanding committed
     * stock) on completed orders that haven't been deleted, oldest order first.
     *
     * @param int $inventoryItemId
     * @param int|null $inventoryLocationId Only return levels at this inventory location
     * @param int[]|null $lineItemIds Only return levels for these line items
     * @return Collection<InventoryFulfillmentLevel>
     * @since 5.7.7
     */
    public function getOutstandingInventoryFulfillmentLevels(int $inventoryItemId, ?int $inventoryLocationId = null, ?array $lineItemIds = null): Collection
    {
        $query = $this->_createInventoryFulfillmentLevelQuery()
            ->innerJoin(['orders' => Table::ORDERS], '[[orders.id]] = [[li.orderId]]')
            ->innerJoin(['elements' => CraftTable::ELEMENTS], '[[elements.id]] = [[orders.id]]')
            ->andWhere([
                '[[it.inventoryItemId]]' => $inventoryItemId,
                '[[orders.isCompleted]]' => true,
                '[[elements.dateDeleted]]' => null,
            ])
            ->andFilterWhere([
                '[[it.inventoryLocationId]]' => $inventoryLocationId,
                '[[it.lineItemId]]' => $lineItemIds,
            ])
            ->having(new Expression('SUM(CASE WHEN [[it.type]] = :committedType THEN [[it.quantity]] ELSE 0 END) > 0'))
            ->orderBy(new Expression('MIN([[orders.dateOrdered]]) ASC'));

        return collect($query->all())->map(fn(array $row) => $this->_populateInventoryFulfillmentLevel($row));
    }

    /**
     * Returns the net RESERVED quantity at an inventory location for an inventory item, broken down by the
     * order line item each reservation is tied to. Only rows with a `lineItemId` are included — ad-hoc manual
     * reservations (created outside order completion, with no `lineItemId`) aren't linked to any order and are
     * excluded. Rows are ordered oldest-first (FIFO) so callers can consume reservations in a deterministic order.
     *
     * When `$committedLocationId` is passed, only reservations for line items that still have outstanding
     * COMMITTED stock at that location are returned, i.e. reservations backing that location's shortfall.
     *
     * @param int $inventoryItemId
     * @param int $inventoryLocationId
     * @param int|null $committedLocationId
     * @return Collection<array{lineItemId: int, orderId: int, reservedQty: int}>
     * @since 5.7.7
     */
    public function getReservedQuantitiesByLineItem(int $inventoryItemId, int $inventoryLocationId, ?int $committedLocationId = null): Collection
    {
        $query = (new Query())
            ->select([
                'lineItemId' => '[[it.lineItemId]]',
                'orderId' => '[[li.orderId]]',
                'reservedQty' => new Expression('SUM([[it.quantity]])'),
                'firstReservedDate' => new Expression('MIN([[it.dateCreated]])'),
            ])
            ->from(['it' => Table::INVENTORYTRANSACTIONS])
            ->innerJoin(['li' => Table::LINEITEMS], '[[li.id]] = [[it.lineItemId]]')
            ->where([
                '[[it.type]]' => InventoryTransactionType::RESERVED->value,
                '[[it.inventoryItemId]]' => $inventoryItemId,
                '[[it.inventoryLocationId]]' => $inventoryLocationId,
            ])
            ->groupBy(['[[it.lineItemId]]', '[[li.orderId]]'])
            ->having(new Expression('SUM([[it.quantity]]) > 0'))
            ->orderBy(['firstReservedDate' => SORT_ASC]);

        if ($committedLocationId !== null) {
            $query->andWhere(['[[it.lineItemId]]' => (new Query())
                ->select(['lineItemId'])
                ->from(Table::INVENTORYTRANSACTIONS)
                ->where([
                    'type' => InventoryTransactionType::COMMITTED->value,
                    'inventoryItemId' => $inventoryItemId,
                    'inventoryLocationId' => $committedLocationId,
                ])
                ->andWhere(['not', ['lineItemId' => null]])
                ->groupBy(['lineItemId'])
                ->having(new Expression('SUM([[quantity]]) > 0')),
            ]);
        }

        return collect($query->all())->map(fn(array $row) => [
            'lineItemId' => (int)$row['lineItemId'],
            'orderId' => (int)$row['orderId'],
            'reservedQty' => (int)$row['reservedQty'],
        ]);
    }

    /**
     * Returns the quantity of an inventory item that can be fulfilled from an inventory location: its committed
     * plus available stock. Unavailable stock (reserved for other orders, damaged, safety, quality control) and
     * incoming stock can't be fulfilled.
     *
     * @param int $inventoryItemId
     * @param int $inventoryLocationId
     * @return int
     * @since 5.7.7
     */
    public function getFulfillableQuantity(int $inventoryItemId, int $inventoryLocationId): int
    {
        return (int)(new Query())
            ->from(Table::INVENTORYTRANSACTIONS)
            ->where([
                'type' => [InventoryTransactionType::COMMITTED->value, InventoryTransactionType::AVAILABLE->value],
                'inventoryItemId' => $inventoryItemId,
                'inventoryLocationId' => $inventoryLocationId,
            ])
            ->sum('[[quantity]]');
    }

    /**
     * @param Order $order
     * @return void
     * @throws InvalidConfigException
     * @throws \yii\db\Exception
     */
    public function orderCompleteHandler(Order $order)
    {
        /** @var Collection<InventoryLevel>[] $allInventoryLevels */
        $allInventoryLevels = [];
        $qtyLineItem = [];
        foreach ($order->getLineItems() as $lineItem) {
            if ($lineItem->type === LineItemType::Custom) {
                // Skip custom line items
                continue;
            }

            $purchasable = $lineItem->getPurchasable();
            // Don't reduce stock of unlimited items.

            if (!$purchasable::hasInventory()) {
                continue;
            }

            if ($purchasable->inventoryTracked) {
                if (!isset($qtyLineItem[$purchasable->id])) {
                    $qtyLineItem[$purchasable->id] = 0;
                }
                $qtyLineItem[$purchasable->id] += $lineItem->qty;
                $allInventoryLevels[$purchasable->id] = $purchasable->getInventoryLevels();
            }
        }

        $selectedInventoryLevelForItem = [];
        /**
         * @var  int $purchasableId
         * @var  Collection<InventoryLevel> $inventoryLevels
         */
        foreach ($allInventoryLevels as $purchasableId => $inventoryLevels) {
            foreach ($inventoryLevels as $level) {
                if (!isset($selectedInventoryLevelForItem[$purchasableId])) {
                    $selectedInventoryLevelForItem[$purchasableId] = $level;

                    if ($level->availableTotal >= $qtyLineItem[$purchasableId]) {
                        break;
                    }
                    continue;
                }

                if ($level->availableTotal >= $qtyLineItem[$purchasableId]) {
                    $selectedInventoryLevelForItem[$purchasableId] = $level;
                    break;
                }
            }
        }

        $movements = InventoryMovementCollection::make();

        $reserveAmountByPurchasableId = [];
        $availableTotalByPurchasableIdAndLocationId = [];

        // Loop through line items and create committed movements for the selected inventory location
        foreach ($order->getLineItems() as $lineItem) {
            if (isset($selectedInventoryLevelForItem[$lineItem->purchasableId])) {
                $level = $selectedInventoryLevelForItem[$lineItem->purchasableId];

                if (!isset($reserveAmountByPurchasableId[$lineItem->purchasableId])) {
                    $availableTotalByPurchasableIdAndLocationId[$lineItem->purchasableId . '-' . $level->inventoryLocationId] = $level->availableTotal;
                    $reserveAmountByPurchasableId[$lineItem->purchasableId] = [];
                }

                if ($lineItem->qty > $availableTotalByPurchasableIdAndLocationId[$lineItem->purchasableId . '-' . $level->inventoryLocationId]) {
                    $totalToReserveForLineItem = $lineItem->qty - $availableTotalByPurchasableIdAndLocationId[$lineItem->purchasableId . '-' . $level->inventoryLocationId];
                    $reserveAmountByPurchasableId[$lineItem->purchasableId][$lineItem->id] = $totalToReserveForLineItem;
                    $availableTotalByPurchasableIdAndLocationId[$lineItem->purchasableId . '-' . $level->inventoryLocationId] = 0;
                } else {
                    $availableTotalByPurchasableIdAndLocationId[$lineItem->purchasableId . '-' . $level->inventoryLocationId] -= $lineItem->qty;
                }

                $inventoryCommittedMovement = new InventoryCommittedMovement();
                $inventoryCommittedMovement->inventoryItemId = $level->inventoryItemId;
                $inventoryCommittedMovement->fromInventoryLocation = $level->getInventoryLocation();
                $inventoryCommittedMovement->toInventoryLocation = $level->getInventoryLocation();
                $inventoryCommittedMovement->fromInventoryTransactionType = InventoryTransactionType::AVAILABLE;
                $inventoryCommittedMovement->toInventoryTransactionType = InventoryTransactionType::COMMITTED;
                $inventoryCommittedMovement->quantity = $lineItem->qty;
                $inventoryCommittedMovement->lineItemId = $lineItem->id;

                $movements->push($inventoryCommittedMovement);
            }
        }

        // Loop through reserve amounts to reserve the remaining stock in the other inventory locations
        foreach ($reserveAmountByPurchasableId as $purchasableId => $r) {
            foreach ($r as $lineItemId => $qty) {
                foreach ($allInventoryLevels[$purchasableId] as $level) {
                    if ($level === $selectedInventoryLevelForItem[$purchasableId]) {
                        continue;
                    }

                    if (!isset($availableTotalByPurchasableIdAndLocationId[$purchasableId . '-' . $level->inventoryLocationId])) {
                        $availableTotalByPurchasableIdAndLocationId[$purchasableId . '-' . $level->inventoryLocationId] = $level->availableTotal;
                    }

                    $canReserveFullQty = $qty <= $availableTotalByPurchasableIdAndLocationId[$purchasableId . '-' . $level->inventoryLocationId];
                    $qtyToReserve = $canReserveFullQty ? $qty : $availableTotalByPurchasableIdAndLocationId[$purchasableId . '-' . $level->inventoryLocationId];

                    if ($qtyToReserve < 1) {
                        break;
                    }

                    $availableTotalByPurchasableIdAndLocationId[$purchasableId . '-' . $level->inventoryLocationId] -= $qtyToReserve;

                    $inventoryManualMovement = new InventoryManualMovement();
                    $inventoryManualMovement->inventoryItemId = $level->inventoryItemId;
                    $inventoryManualMovement->fromInventoryLocation = $level->getInventoryLocation();
                    $inventoryManualMovement->toInventoryLocation = $level->getInventoryLocation();
                    $inventoryManualMovement->fromInventoryTransactionType = InventoryTransactionType::AVAILABLE;
                    $inventoryManualMovement->toInventoryTransactionType = InventoryTransactionType::RESERVED;
                    $inventoryManualMovement->quantity = $qtyToReserve;
                    $inventoryManualMovement->lineItemId = $lineItemId;

                    $movements->push($inventoryManualMovement);

                    $qty -= $qtyToReserve;
                    if ($qty <= 0) {
                        break;
                    }
                }
            }
        }

        // The order is already saved as complete, so a busy lock must not stop its stock being committed
        $this->_executeInventoryMovements($movements, false);

        foreach ($selectedInventoryLevelForItem as $key => $inventoryLevel) {
            if ($purchasable = Craft::$app->getElements()->getElementById($key)) {
                if ($purchasable instanceof Purchasable) {
                    Plugin::getInstance()->getPurchasables()->updateStoreStockCache($purchasable, true);

                    // If the purchasable doesn't allow out of stock purchases, check whether the movement
                    // pushed available stock below zero (e.g. due to concurrent orders).
                    if (!$purchasable->allowOutOfStockPurchases) {
                        $freshLevel = $this->getInventoryLevel($inventoryLevel->inventoryItemId, $inventoryLevel->inventoryLocationId);
                        if ($freshLevel && $freshLevel->availableTotal < 0) {
                            $notice = Craft::createObject([
                                'class' => OrderNotice::class,
                                'attributes' => [
                                    'type' => 'inventoryBelowZero',
                                    'attribute' => 'lineItems',
                                    'message' => Craft::t('commerce', 'Available inventory for “{description}” has gone below zero.', [
                                        'description' => $purchasable->getDescription(),
                                    ]),
                                    'noticeType' => OrderNoticeType::Admin,
                                ],
                            ]);
                            $order->addNotice($notice);
                        }
                    }
                }
            }
        }
    }
}

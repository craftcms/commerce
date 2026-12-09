<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace unit\services;

use Codeception\Test\Unit;
use Craft;
use craft\commerce\db\Table;
use craft\commerce\Plugin;
use craft\commerce\queue\jobs\CatalogPricing as CatalogPricingJob;
use craft\commerce\records\CatalogPricingQueue as CatalogPricingQueueRecord;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\queue\Queue;
use craftcommercetests\fixtures\StoreFixture;
use UnitTester;
use yii\queue\ExecEvent;

/**
 * CatalogPricingQueueTest
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.7.0
 */
class CatalogPricingQueueTest extends Unit
{
    /**
     * @var UnitTester
     */
    protected UnitTester $tester;

    private int $_storeId;

    /**
     * @return array
     */
    public function _fixtures(): array
    {
        return [
            'stores' => [
                'class' => StoreFixture::class,
            ],
        ];
    }

    protected function _before(): void
    {
        parent::_before();
        // Clear the catalog pricing queue table before each test
        CatalogPricingQueueRecord::deleteAll();
        $this->_storeId = Plugin::getInstance()->getStores()->getPrimaryStore()->id;
    }

    protected function _after(): void
    {
        parent::_after();
        // Clean up the queue table after each test
        CatalogPricingQueueRecord::deleteAll();
    }

    /**
     * Test that a single purchasable ID creates a new queue row.
     *
     * @see https://github.com/craftcms/commerce/issues/4277
     */
    public function testCreateQueueRowForSinglePurchasableId(): void
    {
        Plugin::getInstance()->getCatalogPricing()->createCatalogPricingJob([
            'purchasableIds' => [1],
            'storeId' => $this->_storeId,
        ]);

        $rows = CatalogPricingQueueRecord::find()->all();
        self::assertCount(1, $rows);

        /** @var CatalogPricingQueueRecord $row */
        $row = $rows[0];
        self::assertEquals(CatalogPricingQueueRecord::TYPE_PURCHASABLE, $row->type);
        self::assertEquals($this->_storeId, $row->storeId);
        self::assertEquals([1], $row->getIds());
        self::assertFalse((bool)$row->reserved);
    }

    /**
     * Test that a single rule ID creates a new queue row.
     */
    public function testCreateQueueRowForSingleRuleId(): void
    {
        Plugin::getInstance()->getCatalogPricing()->createCatalogPricingJob([
            'catalogPricingRuleIds' => [5],
            'storeId' => $this->_storeId,
        ]);

        $rows = CatalogPricingQueueRecord::find()->all();
        self::assertCount(1, $rows);

        /** @var CatalogPricingQueueRecord $row */
        $row = $rows[0];
        self::assertEquals(CatalogPricingQueueRecord::TYPE_RULE, $row->type);
        self::assertEquals($this->_storeId, $row->storeId);
        self::assertEquals([5], $row->getIds());
        self::assertFalse((bool)$row->reserved);
    }

    /**
     * Test that purchasable and rule IDs create separate queue rows.
     */
    public function testPurchasableAndRuleTypesAreSeparated(): void
    {
        Plugin::getInstance()->getCatalogPricing()->createCatalogPricingJob([
            'purchasableIds' => [1, 2],
            'catalogPricingRuleIds' => [5, 6],
            'storeId' => $this->_storeId,
        ]);

        /** @var CatalogPricingQueueRecord[] $rows */
        $rows = CatalogPricingQueueRecord::find()->orderBy(['type' => SORT_ASC])->all();
        self::assertCount(2, $rows);

        // First row should be purchasable type
        $purchasableRow = $rows[0];
        self::assertEquals(CatalogPricingQueueRecord::TYPE_PURCHASABLE, $purchasableRow->type);
        self::assertEquals([1, 2], $purchasableRow->getIds());

        // Second row should be rule type
        $ruleRow = $rows[1];
        self::assertEquals(CatalogPricingQueueRecord::TYPE_RULE, $ruleRow->type);
        self::assertEquals([5, 6], $ruleRow->getIds());
    }

    /**
     * Test that different stores create separate queue rows for the same type.
     */
    public function testDifferentStoresCreateSeparateRows(): void
    {
        $primaryStore = Plugin::getInstance()->getStores()->getPrimaryStore();
        $ukStore = Plugin::getInstance()->getStores()->getStoreByHandle('ukStore');

        Plugin::getInstance()->getCatalogPricing()->createCatalogPricingJob([
            'purchasableIds' => [1],
            'storeId' => $primaryStore->id,
        ]);

        Plugin::getInstance()->getCatalogPricing()->createCatalogPricingJob([
            'purchasableIds' => [1],
            'storeId' => $ukStore->id,
        ]);

        /** @var CatalogPricingQueueRecord[] $rows */
        $rows = CatalogPricingQueueRecord::find()->orderBy(['storeId' => SORT_ASC])->all();
        self::assertCount(2, $rows);

        self::assertEquals($primaryStore->id, $rows[0]->storeId);
        self::assertEquals($ukStore->id, $rows[1]->storeId);
    }

    /**
     * Test that multiple calls to queue IDs for the same store/type merge into one row.
     */
    public function testMultipleQueuesForSameStoreAndTypeMerge(): void
    {
        Plugin::getInstance()->getCatalogPricing()->createCatalogPricingJob([
            'purchasableIds' => [1, 2],
            'storeId' => $this->_storeId,
        ]);

        Plugin::getInstance()->getCatalogPricing()->createCatalogPricingJob([
            'purchasableIds' => [3, 4],
            'storeId' => $this->_storeId,
        ]);

        $rows = CatalogPricingQueueRecord::find()->all();
        self::assertCount(1, $rows, 'Multiple queue calls should merge into a single row');

        $row = $rows[0];
        self::assertEquals([1, 2, 3, 4], $row->getIds(), 'IDs should be merged and sorted');
    }

    /**
     * Test that duplicate IDs in merged rows are deduplicated.
     */
    public function testDuplicateIdsAreDeduplicated(): void
    {
        Plugin::getInstance()->getCatalogPricing()->createCatalogPricingJob([
            'purchasableIds' => [1, 2, 3],
            'storeId' => $this->_storeId,
        ]);

        Plugin::getInstance()->getCatalogPricing()->createCatalogPricingJob([
            'purchasableIds' => [2, 3, 4],
            'storeId' => $this->_storeId,
        ]);

        $row = CatalogPricingQueueRecord::findOne(['storeId' => $this->_storeId, 'type' => CatalogPricingQueueRecord::TYPE_PURCHASABLE]);
        self::assertEquals([1, 2, 3, 4], $row->getIds(), 'Duplicate IDs should be removed and sorted');
    }

    /**
     * Test that null storeId (meaning all stores) is properly handled.
     */
    public function testNullStoreIdRepresentsAllStores(): void
    {
        Plugin::getInstance()->getCatalogPricing()->createCatalogPricingJob([
            'purchasableIds' => [1],
            'storeId' => null,
        ]);

        $row = CatalogPricingQueueRecord::findOne(['type' => CatalogPricingQueueRecord::TYPE_PURCHASABLE]);
        self::assertNull($row->storeId, 'storeId should be null to represent all stores');
        self::assertEquals([1], $row->getIds());
    }

    /**
     * Test that merging IDs where one side is null expands scope to null (all stores/ids).
     */
    public function testMergingWithNullIdsExpandsScope(): void
    {
        // First queue specific IDs
        Plugin::getInstance()->getCatalogPricing()->createCatalogPricingJob([
            'purchasableIds' => [1, 2],
            'storeId' => $this->_storeId,
        ]);

        // Then queue with null (meaning all), should merge and expand scope
        Plugin::getInstance()->getCatalogPricing()->createCatalogPricingJob([
            'purchasableIds' => null,
            'storeId' => $this->_storeId,
        ]);

        $row = CatalogPricingQueueRecord::findOne(['storeId' => $this->_storeId, 'type' => CatalogPricingQueueRecord::TYPE_PURCHASABLE]);
        self::assertNull($row->getIds(), 'IDs should be null (broader scope) when merging specific IDs with null');
    }

    /**
     * Test that reserved rows are not merged into.
     */
    public function testReservedRowsAreNotMergedInto(): void
    {
        // Create and reserve a row
        $record = new CatalogPricingQueueRecord();
        $record->storeId = $this->_storeId;
        $record->type = CatalogPricingQueueRecord::TYPE_PURCHASABLE;
        $record->setIds([1]);
        $record->reserved = true;
        $record->save(false);

        // Try to queue more IDs for the same store/type
        Plugin::getInstance()->getCatalogPricing()->createCatalogPricingJob([
            'purchasableIds' => [2],
            'storeId' => $this->_storeId,
        ]);

        /** @var CatalogPricingQueueRecord[] $rows */
        $rows = CatalogPricingQueueRecord::find()
            ->where(['storeId' => $this->_storeId, 'type' => CatalogPricingQueueRecord::TYPE_PURCHASABLE])
            ->orderBy(['reserved' => SORT_DESC])
            ->all();

        self::assertCount(2, $rows, 'A new row should be created instead of merging into the reserved row');

        // One should be reserved with ID 1
        $reservedRow = $rows[0];
        self::assertNotNull($reservedRow);
        self::assertEquals([1], $reservedRow->getIds());

        // One should be unreserved with ID 2
        $unreservedRow = $rows[1];
        self::assertNotNull($unreservedRow);
        self::assertEquals([2], $unreservedRow->getIds());
    }

    /**
     * Test that IDs are sorted numerically in the queue row.
     */
    public function testIdsAreSortedNumerically(): void
    {
        Plugin::getInstance()->getCatalogPricing()->createCatalogPricingJob([
            'purchasableIds' => [100, 5, 50, 1],
            'storeId' => $this->_storeId,
        ]);

        $row = CatalogPricingQueueRecord::findOne(['storeId' => $this->_storeId]);
        self::assertEquals([1, 5, 50, 100], $row->getIds(), 'IDs should be sorted numerically');
    }

    /**
     * Test that zero and negative IDs are filtered out.
     */
    public function testZeroAndNegativeIdsAreFiltered(): void
    {
        Plugin::getInstance()->getCatalogPricing()->createCatalogPricingJob([
            'purchasableIds' => [1, 0, -5, 2],
            'storeId' => $this->_storeId,
        ]);

        $row = CatalogPricingQueueRecord::findOne(['storeId' => $this->_storeId]);
        self::assertEquals([1, 2], $row->getIds(), 'Zero and negative IDs should be filtered out');
    }

    /**
     * Test that `areCatalogPricingJobsRunning()` returns true when queue has pending rows.
     */
    public function testAreCatalogPricingJobsRunningReturnsTrueWhenPending(): void
    {
        self::assertFalse(Plugin::getInstance()->getCatalogPricing()->areCatalogPricingJobsRunning(), 'Should be false when queue is empty');

        Plugin::getInstance()->getCatalogPricing()->createCatalogPricingJob([
            'purchasableIds' => [1],
            'storeId' => $this->_storeId,
        ]);

        self::assertTrue(Plugin::getInstance()->getCatalogPricing()->areCatalogPricingJobsRunning(), 'Should be true when queue has pending rows');
    }

    /**
     * Test that `reserveCatalogPricingQueueRow()` marks a row as reserved.
     */
    public function testReserveCatalogPricingQueueRowMarksAsReserved(): void
    {
        Plugin::getInstance()->getCatalogPricing()->createCatalogPricingJob([
            'purchasableIds' => [1],
            'storeId' => $this->_storeId,
        ]);

        // All rows should be unreserved initially
        self::assertCount(0, CatalogPricingQueueRecord::find()->where(['reserved' => true])->all());

        $reserved = Plugin::getInstance()->getCatalogPricing()->reserveCatalogPricingQueueRow();

        self::assertNotNull($reserved, 'Should return a reserved row');
        self::assertTrue((bool)$reserved->reserved);
        self::assertEquals([1], $reserved->getIds());

        // Verify in database
        $dbRow = CatalogPricingQueueRecord::findOne($reserved->id);
        self::assertTrue((bool)$dbRow->reserved);
    }

    /**
     * Test that multiple pending rows can be reserved one at a time.
     */
    public function testMultiplePendingRowsCanBeReservedInOrder(): void
    {
        Plugin::getInstance()->getCatalogPricing()->createCatalogPricingJob([
            'purchasableIds' => [1],
            'storeId' => $this->_storeId,
        ]);

        Plugin::getInstance()->getCatalogPricing()->createCatalogPricingJob([
            'purchasableIds' => [2],
            'storeId' => Plugin::getInstance()->getStores()->getStoreByHandle('ukStore')->id,
        ]);

        $first = Plugin::getInstance()->getCatalogPricing()->reserveCatalogPricingQueueRow();
        self::assertNotNull($first);
        self::assertEquals([1], $first->getIds());

        $second = Plugin::getInstance()->getCatalogPricing()->reserveCatalogPricingQueueRow();
        self::assertNotNull($second);
        self::assertEquals([2], $second->getIds());

        $third = Plugin::getInstance()->getCatalogPricing()->reserveCatalogPricingQueueRow();
        self::assertNull($third, 'Should return null when no pending rows remain');
    }

    /**
     * Test that `releaseCatalogPricingQueueRowById()` marks a reserved row as unreserved.
     */
    public function testReleaseCatalogPricingQueueByIdMarksAsUnreserved(): void
    {
        Plugin::getInstance()->getCatalogPricing()->createCatalogPricingJob([
            'purchasableIds' => [1],
            'storeId' => $this->_storeId,
        ]);

        $reserved = Plugin::getInstance()->getCatalogPricing()->reserveCatalogPricingQueueRow();
        self::assertTrue((bool)$reserved->reserved);

        Plugin::getInstance()->getCatalogPricing()->releaseCatalogPricingQueueRowById($reserved->id);

        $released = CatalogPricingQueueRecord::findOne($reserved->id);
        self::assertFalse((bool)$released->reserved);
    }

    /**
     * Test that rows whose reservation expired are reserved again, one job at a time.
     *
     * @see https://github.com/craftcms/commerce/issues/4505
     */
    public function testReserveReclaimsStaleReservedRows(): void
    {
        $catalogPricing = Plugin::getInstance()->getCatalogPricing();
        $rows = [];
        foreach ([1, 2, 3, 4] as $purchasableId) {
            // Each row is reserved before the next is created, so they don't merge
            $catalogPricing->createCatalogPricingJob(['purchasableIds' => [$purchasableId], 'storeId' => $this->_storeId]);
            $rows[] = $catalogPricing->reserveCatalogPricingQueueRow();
        }

        $legacyCutoff = Craft::$app->getQueue()->ttr * 2;
        // Reserved before `reservedUntil` existed, longer ago than twice the queue’s TTR
        $this->_setReservation($rows[0]->id, null, $legacyCutoff + 60);
        // Reservation expired
        $this->_setReservation($rows[1]->id, -60, $legacyCutoff + 60);
        // Reserved by a job with a longer TTR than the queue’s, still running
        $this->_setReservation($rows[2]->id, 60, $legacyCutoff + 60);
        // Reserved before `reservedUntil` existed, recently
        $this->_setReservation($rows[3]->id, null, $legacyCutoff - 60);

        // A newly queued row comes with its own job, which must not be spent on a stale row
        $catalogPricing->createCatalogPricingJob(['purchasableIds' => [5], 'storeId' => $this->_storeId]);
        $newRowId = (int)CatalogPricingQueueRecord::find()->select(['id'])->where(['reserved' => false])->scalar();
        $jobCount = (int)(new Query())->from(CraftTable::QUEUE)->count();

        $first = $catalogPricing->reserveCatalogPricingQueueRow();
        self::assertSame($newRowId, $first?->id, 'Unreserved rows should be reserved before stale rows');
        self::assertSame($jobCount + 1, (int)(new Query())->from(CraftTable::QUEUE)->count(), 'A job should be queued for the stale rows');

        $second = $catalogPricing->reserveCatalogPricingQueueRow();
        self::assertSame($rows[0]->id, $second?->id);
        self::assertSame($jobCount + 2, (int)(new Query())->from(CraftTable::QUEUE)->count(), 'A job should be queued for the other stale row');

        $third = $catalogPricing->reserveCatalogPricingQueueRow();
        self::assertSame($rows[1]->id, $third?->id, 'A reclaimed row should not be stale anymore');
        self::assertSame($jobCount + 2, (int)(new Query())->from(CraftTable::QUEUE)->count(), 'No stale rows are left to queue a job for');

        self::assertNull($catalogPricing->reserveCatalogPricingQueueRow(), 'Rows with live reservations should stay reserved');
    }

    /**
     * Test that a catalog pricing job reserves its row for the TTR the queue runs it with.
     *
     * @see https://github.com/craftcms/commerce/issues/4505
     */
    public function testJobReservesRowForItsTtr(): void
    {
        Plugin::getInstance()->getCatalogPricing()->createCatalogPricingJob(['purchasableIds' => [1], 'storeId' => $this->_storeId]);
        $rowId = (int)CatalogPricingQueueRecord::find()->select(['id'])->scalar();

        // Read the reservation while the job runs, since the job deletes its row when it finishes
        $queue = new class() extends Queue {
            public ?string $reservedUntil = null;
            public int $rowId = 0;

            public function setProgress(int $progress, ?string $label = null): void
            {
                $this->reservedUntil ??= (new Query())
                    ->select(['reservedUntil'])
                    ->from(Table::CATALOG_PRICING_QUEUE)
                    ->where(['id' => $this->rowId])
                    ->scalar();
            }
        };
        $queue->rowId = $rowId;

        $ttr = Craft::$app->getQueue()->ttr + 3600;
        $event = new ExecEvent(['id' => '1', 'job' => new CatalogPricingJob(), 'ttr' => $ttr, 'attempt' => 1]);
        $queue->trigger(Queue::EVENT_BEFORE_EXEC, $event);
        $event->job->execute($queue);

        self::assertNotNull($queue->reservedUntil);
        $expected = DateTimeHelper::currentUTCDateTime()->modify("+$ttr seconds")->getTimestamp();
        $actual = DateTimeHelper::toDateTime($queue->reservedUntil)->getTimestamp();
        self::assertEqualsWithDelta($expected, $actual, 60);
    }

    /**
     * Test that each progress update keeps the job’s row reserved for another TTR, as Craft’s queue does for the job.
     *
     * @see https://github.com/craftcms/commerce/issues/4505
     */
    public function testProgressRenewsReservation(): void
    {
        $catalogPricing = Plugin::getInstance()->getCatalogPricing();
        $catalogPricing->createCatalogPricingJob(['purchasableIds' => [1], 'storeId' => $this->_storeId]);
        $ttr = Craft::$app->getQueue()->ttr + 3600;
        $row = $catalogPricing->reserveCatalogPricingQueueRow($ttr);

        // Act as if the reservation is about to expire
        Db::update(Table::CATALOG_PRICING_QUEUE, [
            'reservedUntil' => Db::prepareDateForDb(DateTimeHelper::currentUTCDateTime()->modify('+5 seconds')),
        ], ['id' => $row->id], updateTimestamp: false);

        // Reports progress before it finds there are no purchasables to price
        $queue = new class() extends Queue {
            public function setProgress(int $progress, ?string $label = null): void
            {
            }
        };
        $catalogPricing->generateCatalogPrices([999999], queue: $queue);

        $reservedUntil = (new Query())->select(['reservedUntil'])->from(Table::CATALOG_PRICING_QUEUE)->where(['id' => $row->id])->scalar();
        $expected = DateTimeHelper::currentUTCDateTime()->modify("+$ttr seconds")->getTimestamp();
        self::assertEqualsWithDelta($expected, DateTimeHelper::toDateTime($reservedUntil)->getTimestamp(), 60);

        $catalogPricing->releaseCatalogPricingQueueRowById($row->id);
    }

    private function _setReservation(int $id, ?int $expiresInSeconds, int $reservedSecondsAgo): void
    {
        $now = DateTimeHelper::currentUTCDateTime();
        Db::update(Table::CATALOG_PRICING_QUEUE, [
            'reservedUntil' => $expiresInSeconds === null ? null : Db::prepareDateForDb((clone $now)->modify(sprintf('%+d seconds', $expiresInSeconds))),
            'dateUpdated' => Db::prepareDateForDb((clone $now)->modify("-$reservedSecondsAgo seconds")),
        ], ['id' => $id], updateTimestamp: false);
    }

    /**
     * Test that `deleteCatalogPricingQueueRowById()` removes a row from the queue.
     */
    public function testDeleteCatalogPricingQueueByIdRemovesRow(): void
    {
        Plugin::getInstance()->getCatalogPricing()->createCatalogPricingJob([
            'purchasableIds' => [1],
            'storeId' => $this->_storeId,
        ]);

        $row = CatalogPricingQueueRecord::findOne(['storeId' => $this->_storeId]);
        self::assertNotNull($row);

        Plugin::getInstance()->getCatalogPricing()->deleteCatalogPricingQueueRowById($row->id);

        $deleted = CatalogPricingQueueRecord::findOne($row->id);
        self::assertNull($deleted);
    }

    /**
     * Test complex scenario: multiple stores and types with merging and reservation.
     *
     * @dataProvider complexQueueScenarioDataProvider
     */
    public function testComplexQueueScenario(array $queueCalls, array $expectedRows): void
    {
        $stores = Plugin::getInstance()->getStores()->getAllStores();
        // Execute all queue calls
        foreach ($queueCalls as $call) {
            $call['storeId'] = $stores->firstWhere('handle', $call['storeId'])?->id ?? null;
            Plugin::getInstance()->getCatalogPricing()->createCatalogPricingJob($call);
        }

        // Verify the state of all rows
        /** @var CatalogPricingQueueRecord[] $allRows */
        // Order by ID (insertion order) so rows compare by position; PostgreSQL does not guarantee heap order.
        $allRows = CatalogPricingQueueRecord::find()->orderBy(['id' => SORT_ASC])->all();
        self::assertCount(count($expectedRows), $allRows, 'Should have expected number of rows');

        foreach ($expectedRows as $index => $expected) {
            $expected['storeId'] = $stores->firstWhere('handle', $expected['storeId'])?->id ?? null;
            $row = $allRows[$index] ?? null;
            self::assertNotNull($row, "Row at index $index should exist");
            self::assertEquals($expected['storeId'] ?? null, $row->storeId, "Row $index storeId mismatch");
            self::assertEquals($expected['type'], $row->type, "Row $index type mismatch");
            self::assertEquals($expected['ids'], $row->getIds(), "Row $index IDs mismatch");
        }
    }

    public function complexQueueScenarioDataProvider(): array
    {
        $primaryStoreHandle = 'primary';
        $ukStoreHandle = 'ukStore';

        return [
            'single-store-multiple-types' => [
                [
                    ['purchasableIds' => [1, 2], 'storeId' => $primaryStoreHandle],
                    ['catalogPricingRuleIds' => [10, 11], 'storeId' => $primaryStoreHandle],
                ],
                [
                    ['storeId' => $primaryStoreHandle, 'type' => CatalogPricingQueueRecord::TYPE_PURCHASABLE, 'ids' => [1, 2]],
                    ['storeId' => $primaryStoreHandle, 'type' => CatalogPricingQueueRecord::TYPE_RULE, 'ids' => [10, 11]],
                ],
            ],
            'multi-store-same-type-merging' => [
                [
                    ['purchasableIds' => [1], 'storeId' => $primaryStoreHandle],
                    ['purchasableIds' => [2], 'storeId' => $primaryStoreHandle],
                    ['purchasableIds' => [1], 'storeId' => $ukStoreHandle],
                ],
                [
                    ['storeId' => $primaryStoreHandle, 'type' => CatalogPricingQueueRecord::TYPE_PURCHASABLE, 'ids' => [1, 2]],
                    ['storeId' => $ukStoreHandle, 'type' => CatalogPricingQueueRecord::TYPE_PURCHASABLE, 'ids' => [1]],
                ],
            ],
            'null-store-with-specific-stores' => [
                [
                    ['purchasableIds' => [1, 2], 'storeId' => $primaryStoreHandle],
                    ['purchasableIds' => [3], 'storeId' => null],
                ],
                [
                    ['storeId' => $primaryStoreHandle, 'type' => CatalogPricingQueueRecord::TYPE_PURCHASABLE, 'ids' => [1, 2]],
                    ['storeId' => null, 'type' => CatalogPricingQueueRecord::TYPE_PURCHASABLE, 'ids' => [3]],
                ],
            ],
        ];
    }
}

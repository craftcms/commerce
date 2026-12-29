<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Query;
use CraftCms\Commerce\CatalogPricing\CatalogPricing;
use CraftCms\Commerce\CatalogPricing\CatalogPricingRules;
use CraftCms\Commerce\CatalogPricing\Jobs\CatalogPricingJob;
use CraftCms\Commerce\CatalogPricing\Models\CatalogPricingQueue as CatalogPricingQueueRecord;
use CraftCms\Commerce\Database\Table;
use CraftCms\Commerce\Tests\Support\StoresFixture;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

/**
 * `createCatalogPricingJob()` dispatches a `CatalogPricingJob` alongside writing the queue row, and
 * the default `sync` queue connection would run it immediately, processing (and deleting) the row
 * before these tests get a chance to inspect it. Faking the queue lets these tests observe the
 * queue table in isolation from job execution, which is covered separately.
 */
beforeEach(function() {
    Queue::fake();
    $this->fixture = StoresFixture::seed();
});

test('createCatalogPricingJob creates a new queue row for a single purchasable ID', function() {
    app(CatalogPricing::class)->createCatalogPricingJob([
        'purchasableIds' => [1],
        'storeId' => $this->fixture->primaryStore->id,
    ]);

    $rows = CatalogPricingQueueRecord::all();
    expect($rows)->toHaveCount(1);

    $row = $rows[0];
    expect($row->type)->toBe(CatalogPricingQueueRecord::TYPE_PURCHASABLE);
    expect($row->storeId)->toBe($this->fixture->primaryStore->id);
    expect($row->ids)->toBe([1]);
    expect($row->reserved)->toBeFalse();

    Queue::assertPushed(CatalogPricingJob::class);
});

test('createCatalogPricingJob creates a new queue row for a single rule ID', function() {
    app(CatalogPricing::class)->createCatalogPricingJob([
        'catalogPricingRuleIds' => [5],
        'storeId' => $this->fixture->primaryStore->id,
    ]);

    $rows = CatalogPricingQueueRecord::all();
    expect($rows)->toHaveCount(1);

    $row = $rows[0];
    expect($row->type)->toBe(CatalogPricingQueueRecord::TYPE_RULE);
    expect($row->storeId)->toBe($this->fixture->primaryStore->id);
    expect($row->ids)->toBe([5]);
    expect($row->reserved)->toBeFalse();
});

test('purchasable and rule types are queued as separate rows', function() {
    app(CatalogPricing::class)->createCatalogPricingJob([
        'purchasableIds' => [1, 2],
        'catalogPricingRuleIds' => [5, 6],
        'storeId' => $this->fixture->primaryStore->id,
    ]);

    $rows = CatalogPricingQueueRecord::orderBy('type')->get();
    expect($rows)->toHaveCount(2);

    expect($rows[0]->type)->toBe(CatalogPricingQueueRecord::TYPE_PURCHASABLE);
    expect($rows[0]->ids)->toBe([1, 2]);

    expect($rows[1]->type)->toBe(CatalogPricingQueueRecord::TYPE_RULE);
    expect($rows[1]->ids)->toBe([5, 6]);
});

test('different stores create separate queue rows for the same type', function() {
    app(CatalogPricing::class)->createCatalogPricingJob([
        'purchasableIds' => [1],
        'storeId' => $this->fixture->primaryStore->id,
    ]);

    app(CatalogPricing::class)->createCatalogPricingJob([
        'purchasableIds' => [1],
        'storeId' => $this->fixture->ukStore->id,
    ]);

    $rows = CatalogPricingQueueRecord::orderBy('storeId')->get();
    expect($rows)->toHaveCount(2);
    expect($rows[0]->storeId)->toBe($this->fixture->primaryStore->id);
    expect($rows[1]->storeId)->toBe($this->fixture->ukStore->id);
});

test('multiple queue calls for the same store and type merge into one row', function() {
    app(CatalogPricing::class)->createCatalogPricingJob([
        'purchasableIds' => [1, 2],
        'storeId' => $this->fixture->primaryStore->id,
    ]);

    app(CatalogPricing::class)->createCatalogPricingJob([
        'purchasableIds' => [3, 4],
        'storeId' => $this->fixture->primaryStore->id,
    ]);

    $rows = CatalogPricingQueueRecord::all();
    expect($rows)->toHaveCount(1);
    expect($rows[0]->ids)->toBe([1, 2, 3, 4]);
});

test('duplicate IDs across merged rows are deduplicated', function() {
    app(CatalogPricing::class)->createCatalogPricingJob([
        'purchasableIds' => [1, 2, 3],
        'storeId' => $this->fixture->primaryStore->id,
    ]);

    app(CatalogPricing::class)->createCatalogPricingJob([
        'purchasableIds' => [2, 3, 4],
        'storeId' => $this->fixture->primaryStore->id,
    ]);

    $row = CatalogPricingQueueRecord::where('storeId', $this->fixture->primaryStore->id)
        ->where('type', CatalogPricingQueueRecord::TYPE_PURCHASABLE)
        ->first();

    expect($row->ids)->toBe([1, 2, 3, 4]);
});

test('a null storeId represents all stores', function() {
    app(CatalogPricing::class)->createCatalogPricingJob([
        'purchasableIds' => [1],
        'storeId' => null,
    ]);

    $row = CatalogPricingQueueRecord::where('type', CatalogPricingQueueRecord::TYPE_PURCHASABLE)->first();
    expect($row->storeId)->toBeNull();
    expect($row->ids)->toBe([1]);
});

test('merging specific IDs with null IDs expands the scope to null', function() {
    app(CatalogPricing::class)->createCatalogPricingJob([
        'purchasableIds' => [1, 2],
        'storeId' => $this->fixture->primaryStore->id,
    ]);

    app(CatalogPricing::class)->createCatalogPricingJob([
        'purchasableIds' => null,
        'storeId' => $this->fixture->primaryStore->id,
    ]);

    $row = CatalogPricingQueueRecord::where('storeId', $this->fixture->primaryStore->id)
        ->where('type', CatalogPricingQueueRecord::TYPE_PURCHASABLE)
        ->first();

    expect($row->ids)->toBeNull();
});

test('a reserved row is not merged into, and a new row is created instead', function() {
    $record = new CatalogPricingQueueRecord();
    $record->storeId = $this->fixture->primaryStore->id;
    $record->type = CatalogPricingQueueRecord::TYPE_PURCHASABLE;
    $record->ids = [1];
    $record->reserved = true;
    $record->save();

    app(CatalogPricing::class)->createCatalogPricingJob([
        'purchasableIds' => [2],
        'storeId' => $this->fixture->primaryStore->id,
    ]);

    $rows = CatalogPricingQueueRecord::where('storeId', $this->fixture->primaryStore->id)
        ->where('type', CatalogPricingQueueRecord::TYPE_PURCHASABLE)
        ->orderBy('reserved', 'desc')
        ->get();

    expect($rows)->toHaveCount(2);
    expect($rows[0]->ids)->toBe([1]);
    expect($rows[1]->ids)->toBe([2]);
});

test('IDs are sorted numerically', function() {
    app(CatalogPricing::class)->createCatalogPricingJob([
        'purchasableIds' => [100, 5, 50, 1],
        'storeId' => $this->fixture->primaryStore->id,
    ]);

    $row = CatalogPricingQueueRecord::where('storeId', $this->fixture->primaryStore->id)->first();
    expect($row->ids)->toBe([1, 5, 50, 100]);
});

test('zero and negative IDs are filtered out', function() {
    app(CatalogPricing::class)->createCatalogPricingJob([
        'purchasableIds' => [1, 0, -5, 2],
        'storeId' => $this->fixture->primaryStore->id,
    ]);

    $row = CatalogPricingQueueRecord::where('storeId', $this->fixture->primaryStore->id)->first();
    expect($row->ids)->toBe([1, 2]);
});

test('areCatalogPricingJobsRunning reflects whether the queue has pending rows', function() {
    expect(app(CatalogPricing::class)->areCatalogPricingJobsRunning())->toBeFalse();

    app(CatalogPricing::class)->createCatalogPricingJob([
        'purchasableIds' => [1],
        'storeId' => $this->fixture->primaryStore->id,
    ]);

    expect(app(CatalogPricing::class)->areCatalogPricingJobsRunning())->toBeTrue();
});

test('reserveCatalogPricingQueueRow marks a pending row as reserved', function() {
    app(CatalogPricing::class)->createCatalogPricingJob([
        'purchasableIds' => [1],
        'storeId' => $this->fixture->primaryStore->id,
    ]);

    expect(CatalogPricingQueueRecord::where('reserved', true)->count())->toBe(0);

    $reserved = app(CatalogPricing::class)->reserveCatalogPricingQueueRow();

    expect($reserved)->not->toBeNull();
    expect($reserved->reserved)->toBeTrue();
    expect($reserved->ids)->toBe([1]);
    expect(CatalogPricingQueueRecord::find($reserved->id)->reserved)->toBeTrue();
});

test('pending rows are reserved one at a time, in order, until none remain', function() {
    app(CatalogPricing::class)->createCatalogPricingJob([
        'purchasableIds' => [1],
        'storeId' => $this->fixture->primaryStore->id,
    ]);

    app(CatalogPricing::class)->createCatalogPricingJob([
        'purchasableIds' => [2],
        'storeId' => $this->fixture->ukStore->id,
    ]);

    $first = app(CatalogPricing::class)->reserveCatalogPricingQueueRow();
    expect($first->ids)->toBe([1]);

    $second = app(CatalogPricing::class)->reserveCatalogPricingQueueRow();
    expect($second->ids)->toBe([2]);

    expect(app(CatalogPricing::class)->reserveCatalogPricingQueueRow())->toBeNull();
});

test('releaseCatalogPricingQueueRowById marks a reserved row as unreserved', function() {
    app(CatalogPricing::class)->createCatalogPricingJob([
        'purchasableIds' => [1],
        'storeId' => $this->fixture->primaryStore->id,
    ]);

    $reserved = app(CatalogPricing::class)->reserveCatalogPricingQueueRow();
    expect($reserved->reserved)->toBeTrue();

    app(CatalogPricing::class)->releaseCatalogPricingQueueRowById($reserved->id);

    expect(CatalogPricingQueueRecord::find($reserved->id)->reserved)->toBeFalse();
});

test('deleteCatalogPricingQueueRowById removes a row from the queue', function() {
    app(CatalogPricing::class)->createCatalogPricingJob([
        'purchasableIds' => [1],
        'storeId' => $this->fixture->primaryStore->id,
    ]);

    $row = CatalogPricingQueueRecord::where('storeId', $this->fixture->primaryStore->id)->first();
    expect($row)->not->toBeNull();

    app(CatalogPricing::class)->deleteCatalogPricingQueueRowById($row->id);

    expect(CatalogPricingQueueRecord::find($row->id))->toBeNull();
});

test('a complex sequence of queue calls across stores and types produces the expected rows', function(array $queueCalls, array $expectedRows) {
    $storeIdByHandle = fn(?string $handle) => match ($handle) {
        'primary' => $this->fixture->primaryStore->id,
        'ukStore' => $this->fixture->ukStore->id,
        null => null,
    };

    foreach ($queueCalls as $call) {
        $call['storeId'] = $storeIdByHandle($call['storeId']);
        app(CatalogPricing::class)->createCatalogPricingJob($call);
    }

    $rows = CatalogPricingQueueRecord::all();
    expect($rows)->toHaveCount(count($expectedRows));

    foreach ($expectedRows as $index => $expected) {
        $row = $rows[$index];
        expect($row->storeId)->toBe($storeIdByHandle($expected['storeId']));
        expect($row->type)->toBe($expected['type']);
        expect($row->ids)->toBe($expected['ids']);
    }
})->with([
    'a single store queues purchasable and rule work as separate rows' => [
        [
            ['purchasableIds' => [1, 2], 'storeId' => 'primary'],
            ['catalogPricingRuleIds' => [10, 11], 'storeId' => 'primary'],
        ],
        [
            ['storeId' => 'primary', 'type' => CatalogPricingQueueRecord::TYPE_PURCHASABLE, 'ids' => [1, 2]],
            ['storeId' => 'primary', 'type' => CatalogPricingQueueRecord::TYPE_RULE, 'ids' => [10, 11]],
        ],
    ],
    'the same type merges within a store but stays separate across stores' => [
        [
            ['purchasableIds' => [1], 'storeId' => 'primary'],
            ['purchasableIds' => [2], 'storeId' => 'primary'],
            ['purchasableIds' => [1], 'storeId' => 'ukStore'],
        ],
        [
            ['storeId' => 'primary', 'type' => CatalogPricingQueueRecord::TYPE_PURCHASABLE, 'ids' => [1, 2]],
            ['storeId' => 'ukStore', 'type' => CatalogPricingQueueRecord::TYPE_PURCHASABLE, 'ids' => [1]],
        ],
    ],
    'a null storeId (all stores) stays separate from a specific store' => [
        [
            ['purchasableIds' => [1, 2], 'storeId' => 'primary'],
            ['purchasableIds' => [3], 'storeId' => null],
        ],
        [
            ['storeId' => 'primary', 'type' => CatalogPricingQueueRecord::TYPE_PURCHASABLE, 'ids' => [1, 2]],
            ['storeId' => null, 'type' => CatalogPricingQueueRecord::TYPE_PURCHASABLE, 'ids' => [3]],
        ],
    ],
]);

test('queue calls inside a transaction are written once it commits, with one job', function() {
    DB::transaction(function() {
        app(CatalogPricing::class)->createCatalogPricingJob(['purchasableIds' => [1], 'storeId' => $this->fixture->primaryStore->id]);
        app(CatalogPricing::class)->createCatalogPricingJob(['purchasableIds' => [2], 'storeId' => $this->fixture->primaryStore->id]);
        app(CatalogPricing::class)->createCatalogPricingJob(['catalogPricingRuleIds' => [5], 'storeId' => $this->fixture->primaryStore->id]);

        expect(CatalogPricingQueueRecord::count())->toBe(0);
        Queue::assertNotPushed(CatalogPricingJob::class);
    });

    expect(CatalogPricingQueueRecord::orderBy('type')->pluck('ids')->all())->toBe([[1, 2], [5]]);
    Queue::assertPushedTimes(CatalogPricingJob::class, 1);
});

test('queue calls inside a transaction that rolls back are discarded', function() {
    try {
        DB::transaction(function() {
            app(CatalogPricing::class)->createCatalogPricingJob(['purchasableIds' => [1], 'storeId' => $this->fixture->primaryStore->id]);

            throw new RuntimeException('Save failed');
        });
    } catch (RuntimeException) {
    }

    app(CatalogPricing::class)->createCatalogPricingJob(['purchasableIds' => [2], 'storeId' => $this->fixture->primaryStore->id]);

    expect(CatalogPricingQueueRecord::pluck('ids')->all())->toBe([[2]]);
    Queue::assertPushedTimes(CatalogPricingJob::class, 1);
});

test('queue calls inside a savepoint that rolls back are discarded, and the rest are kept', function() {
    $storeId = $this->fixture->primaryStore->id;

    DB::transaction(function() use ($storeId) {
        app(CatalogPricing::class)->createCatalogPricingJob(['purchasableIds' => [1], 'storeId' => $storeId]);

        try {
            DB::transaction(function() use ($storeId) {
                // Null would expand the queued row to every purchasable
                app(CatalogPricing::class)->createCatalogPricingJob(['purchasableIds' => null, 'storeId' => $storeId]);

                throw new RuntimeException('Save failed');
            });
        } catch (RuntimeException) {
        }

        app(CatalogPricing::class)->createCatalogPricingJob(['purchasableIds' => [3], 'storeId' => $storeId]);
    });

    expect(CatalogPricingQueueRecord::pluck('ids')->all())->toBe([[1, 3]]);
    Queue::assertPushedTimes(CatalogPricingJob::class, 1);
});

test('queue calls after a savepoint that queued first and rolled back are still written', function() {
    $storeId = $this->fixture->primaryStore->id;

    DB::transaction(function() use ($storeId) {
        try {
            DB::transaction(function() use ($storeId) {
                app(CatalogPricing::class)->createCatalogPricingJob(['purchasableIds' => [1], 'storeId' => $storeId]);

                throw new RuntimeException('Save failed');
            });
        } catch (RuntimeException) {
        }

        app(CatalogPricing::class)->createCatalogPricingJob(['purchasableIds' => [2], 'storeId' => $storeId]);
    });

    expect(CatalogPricingQueueRecord::pluck('ids')->all())->toBe([[2]]);
    Queue::assertPushedTimes(CatalogPricingJob::class, 1);
});

test('queue calls from a committed savepoint are discarded when the outer transaction rolls back', function() {
    $storeId = $this->fixture->primaryStore->id;

    try {
        DB::transaction(function() use ($storeId) {
            DB::transaction(fn() => app(CatalogPricing::class)->createCatalogPricingJob(['purchasableIds' => [1], 'storeId' => $storeId]));
            app(CatalogPricing::class)->createCatalogPricingJob(['purchasableIds' => [2], 'storeId' => $storeId]);

            throw new RuntimeException('Save failed');
        });
    } catch (RuntimeException) {
    }

    // A later call must still schedule its own flush
    app(CatalogPricing::class)->createCatalogPricingJob(['purchasableIds' => [3], 'storeId' => $storeId]);

    expect(CatalogPricingQueueRecord::pluck('ids')->all())->toBe([[3]]);
    Queue::assertPushedTimes(CatalogPricingJob::class, 1);
});

test('the job processes one row and re-queues itself while unreserved rows remain', function() {
    app(CatalogPricing::class)->createCatalogPricingJob(['purchasableIds' => [999998], 'storeId' => $this->fixture->primaryStore->id]);
    app(CatalogPricing::class)->createCatalogPricingJob(['purchasableIds' => [999999], 'storeId' => $this->fixture->ukStore->id]);
    Queue::fake();

    (new CatalogPricingJob())->handle();

    expect(CatalogPricingQueueRecord::pluck('ids')->all())->toBe([[999999]]);
    Queue::assertPushedTimes(CatalogPricingJob::class, 1);

    Queue::fake();
    (new CatalogPricingJob())->handle();

    expect(CatalogPricingQueueRecord::count())->toBe(0);
    Queue::assertNothingPushed();
});

/**
 * Queues and reserves a row for each purchasable ID. Each row is reserved before the next is queued, so they don't merge.
 *
 * @return CatalogPricingQueueRecord[]
 */
function reserveCatalogPricingQueueRows(int $storeId, array $purchasableIds): array
{
    return array_map(function(int $purchasableId) use ($storeId) {
        app(CatalogPricing::class)->createCatalogPricingJob(['purchasableIds' => [$purchasableId], 'storeId' => $storeId]);

        return app(CatalogPricing::class)->reserveCatalogPricingQueueRow();
    }, $purchasableIds);
}

function setCatalogPricingQueueReservation(int $id, ?int $expiresInSeconds, int $reservedSecondsAgo): void
{
    $now = now('UTC');
    DB::table(Table::CATALOG_PRICING_QUEUE)->where('id', $id)->update([
        'reservedUntil' => $expiresInSeconds === null ? null : Query::prepareDateForDb($now->copy()->addSeconds($expiresInSeconds)),
        'dateUpdated' => Query::prepareDateForDb($now->copy()->subSeconds($reservedSecondsAgo)),
    ]);
}

/**
 * @see https://github.com/craftcms/commerce/issues/4505
 */
test('rows whose reservation expired are reserved again', function() {
    $catalogPricing = app(CatalogPricing::class);
    $rows = reserveCatalogPricingQueueRows($this->fixture->primaryStore->id, [1, 2, 3, 4]);
    $legacyCutoff = (new CatalogPricingJob())->timeout * 2;

    // Reserved before `reservedUntil` existed, longer ago than twice the job's timeout
    setCatalogPricingQueueReservation($rows[0]->id, null, $legacyCutoff + 60);
    // Reservation expired
    setCatalogPricingQueueReservation($rows[1]->id, -60, $legacyCutoff + 60);
    // Reserved by a job with a longer timeout, still running
    setCatalogPricingQueueReservation($rows[2]->id, 60, $legacyCutoff + 60);
    // Reserved before `reservedUntil` existed, recently
    setCatalogPricingQueueReservation($rows[3]->id, null, $legacyCutoff - 60);
    Queue::fake();

    expect($catalogPricing->hasPendingCatalogPricingQueueRows())->toBeTrue()
        ->and($catalogPricing->reserveCatalogPricingQueueRow()?->id)->toBe($rows[0]->id)
        ->and($catalogPricing->reserveCatalogPricingQueueRow()?->id)->toBe($rows[1]->id, 'A reclaimed row should not count as abandoned')
        ->and($catalogPricing->hasPendingCatalogPricingQueueRows())->toBeFalse('Rows with live reservations should not count as pending')
        ->and($catalogPricing->reserveCatalogPricingQueueRow())->toBeNull('Rows with live reservations should stay reserved');

    Queue::assertNothingPushed();
});

test('unreserved rows are reserved before rows whose job died', function() {
    $catalogPricing = app(CatalogPricing::class);
    [$abandonedRow] = reserveCatalogPricingQueueRows($this->fixture->primaryStore->id, [1]);
    setCatalogPricingQueueReservation($abandonedRow->id, -60, 60);

    $catalogPricing->createCatalogPricingJob(['purchasableIds' => [2], 'storeId' => $this->fixture->primaryStore->id]);
    $newRowId = CatalogPricingQueueRecord::where('reserved', false)->value('id');

    expect($catalogPricing->reserveCatalogPricingQueueRow()?->id)->toBe($newRowId)
        ->and($catalogPricing->reserveCatalogPricingQueueRow()?->id)->toBe($abandonedRow->id);
});

test('the job reserves its row until its own timeout', function() {
    app(CatalogPricing::class)->createCatalogPricingJob(['purchasableIds' => [999999], 'storeId' => $this->fixture->primaryStore->id]);

    // Read the reservation while the job runs, since the job deletes its row when it finishes
    $job = new class() extends CatalogPricingJob {
        public ?string $reservedUntil = null;

        public function setProgress(int $progress, ?string $label = null): void
        {
            $this->reservedUntil ??= DB::table(Table::CATALOG_PRICING_QUEUE)->where('reserved', true)->value('reservedUntil');
        }
    };
    $job->timeout = 4000;
    $job->handle();

    expect($job->reservedUntil)->not->toBeNull()
        ->and(strtotime($job->reservedUntil . ' UTC'))->toEqualWithDelta(time() + 4000, 60);
});

/**
 * @see https://github.com/craftcms/commerce/issues/4505
 */
test('a row that keeps failing doesn’t queue jobs, and the job continues through rows whose job died once a row succeeds', function() {
    $rows = reserveCatalogPricingQueueRows($this->fixture->primaryStore->id, [999998, 999999]);
    foreach ($rows as $row) {
        setCatalogPricingQueueReservation($row->id, -60, 60);
    }

    // Fails as soon as it starts generating prices
    $failingJob = new class() extends CatalogPricingJob {
        public function setProgress(int $progress, ?string $label = null): void
        {
            throw new RuntimeException('Generation failed.');
        }
    };

    for ($i = 0; $i < $failingJob->tries; $i++) {
        Queue::fake();
        expect(fn() => $failingJob->handle())->toThrow(RuntimeException::class, 'Generation failed.')
            ->and(CatalogPricingQueueRecord::find($rows[0]->id)->reserved)->toBeFalse('The failed row should be released');
        Queue::assertNothingPushed();
    }

    Queue::fake();
    (new CatalogPricingJob())->handle();

    expect(CatalogPricingQueueRecord::find($rows[0]->id))->toBeNull();
    Queue::assertPushedTimes(CatalogPricingJob::class, 1);
});

/**
 * @see https://github.com/craftcms/commerce/issues/4505
 */
test('a job that fails to load its rules releases its queue row', function() {
    app(CatalogPricing::class)->createCatalogPricingJob(['catalogPricingRuleIds' => [5], 'storeId' => $this->fixture->primaryStore->id]);

    $rules = Mockery::mock(CatalogPricingRules::class);
    $rules->shouldReceive('clearCaches');
    $rules->shouldReceive('getAllCatalogPricingRules')->andThrow(new RuntimeException('Rules unavailable.'));
    app()->instance(CatalogPricingRules::class, $rules);

    expect(fn() => (new CatalogPricingJob())->handle())->toThrow(RuntimeException::class, 'Rules unavailable.')
        ->and(CatalogPricingQueueRecord::count())->toBe(1)
        ->and(CatalogPricingQueueRecord::where('reserved', true)->count())->toBe(0);
});

test('a row claimed by another worker after it was read isn’t claimed again', function() {
    app(CatalogPricing::class)->createCatalogPricingJob(['purchasableIds' => [1], 'storeId' => $this->fixture->primaryStore->id]);

    // Another worker claims the row as soon as this one reads it
    $otherWorkerClaimed = false;
    CatalogPricingQueueRecord::retrieved(function(CatalogPricingQueueRecord $record) use (&$otherWorkerClaimed) {
        $otherWorkerClaimed = $otherWorkerClaimed || DB::table(Table::CATALOG_PRICING_QUEUE)
            ->where('id', $record->id)
            ->where('reserved', false)
            ->update(['reserved' => true, 'reservedUntil' => Query::prepareDateForDb(now('UTC')->addDay())]) > 0;
    });

    try {
        $reserved = app(CatalogPricing::class)->reserveCatalogPricingQueueRow();
    } finally {
        CatalogPricingQueueRecord::flushEventListeners();
    }

    expect($reserved !== null && $otherWorkerClaimed)->toBeFalse('Both workers claimed the row');
});

test('the reservedUntil migration can run again', function() {
    Schema::table(Table::CATALOG_PRICING_QUEUE, fn(Blueprint $table) => $table->dropColumn('reservedUntil'));
    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_12_08_000000_add_reserved_until_to_catalog_pricing_queue.php';

    $migration->up();
    $migration->up();

    expect(Schema::hasColumn(Table::CATALOG_PRICING_QUEUE, 'reservedUntil'))->toBeTrue();
});

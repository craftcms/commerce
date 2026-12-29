<?php

declare(strict_types=1);

namespace CraftCms\Commerce\CatalogPricing;

use CraftCms\Cms\Database\Expressions\Cast;
use CraftCms\Cms\Support\Facades\Conditions;
use CraftCms\Cms\Support\Query;
use CraftCms\Commerce\CatalogPricing\Conditions\CatalogPricingCondition;
use CraftCms\Commerce\CatalogPricing\Conditions\CatalogPricingCustomerConditionRule;
use CraftCms\Commerce\CatalogPricing\Data\CatalogPricing as CatalogPricingModel;
use CraftCms\Commerce\CatalogPricing\Data\CatalogPricingRule as CatalogPricingRuleData;
use CraftCms\Commerce\CatalogPricing\Jobs\CatalogPricingJob;
use CraftCms\Commerce\CatalogPricing\Models\CatalogPricingQueue as CatalogPricingQueueRecord;
use CraftCms\Commerce\Customer\Customers;
use CraftCms\Commerce\Database\Table;
use CraftCms\Commerce\Store\Stores;
use CraftCms\Commerce\Support\Expressions\Uuid;
use DateTime;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\OutputInterface;
use Tpetry\QueryExpressions\Function\Aggregate\Min;
use Tpetry\QueryExpressions\Function\Time\Now;
use Tpetry\QueryExpressions\Language\Alias;
use Tpetry\QueryExpressions\Language\CaseGroup;
use Tpetry\QueryExpressions\Language\CaseRule;
use Tpetry\QueryExpressions\Operator\Comparison\Equal;
use Tpetry\QueryExpressions\Operator\Comparison\NotIsNull;
use Tpetry\QueryExpressions\Value\Value;
use WeakMap;

#[Scoped]
class CatalogPricing
{
    private ?array $allCatalogPrices = null;

    /**
     * IDs waiting for the surrounding database transaction to commit, keyed by store and type.
     *
     * @var array<string, array{storeId: int|null, type: string, ids: int[]|null}>
     */
    private array $bufferedQueueIds = [];

    private bool $flushScheduled = false;

    /**
     * Transactions and savepoints that already restore the buffer if they roll back.
     *
     * @var WeakMap<DatabaseTransactionRecord, true>
     */
    private WeakMap $transactionsWithRollbackSnapshot;

    public function generateCatalogPrices(?array $purchasableIds = null, ?array $catalogPricingRules = null, ?OutputInterface $output = null, mixed $queue = null): void
    {
        if ($catalogPricingRules === []) {
            return;
        }

        $chunkSize = 1000;
        $this->setQueueProgress($queue, 10, 'Retrieving purchasables');

        $isAllPurchasables = $purchasableIds === null;

        if ($isAllPurchasables) {
            $purchasableIds = DB::table(Table::PURCHASABLES . ' as purchasables')
                ->join(\CraftCms\Cms\Database\Table::ELEMENTS . ' as e', 'e.id', '=', 'purchasables.id')
                ->whereNull('e.revisionId')
                ->whereNull('e.draftId')
                ->pluck('purchasables.id')
                ->all();
        } else {
            $allowedPurchasableIds = [];
            foreach (array_chunk($purchasableIds, 2000) as $chunk) {
                $allowed = DB::table(Table::PURCHASABLES . ' as purchasables')
                    ->join(\CraftCms\Cms\Database\Table::ELEMENTS . ' as e', 'e.id', '=', 'purchasables.id')
                    ->whereNull('e.revisionId')
                    ->whereNull('e.draftId')
                    ->whereIn('purchasables.id', $chunk)
                    ->pluck('purchasables.id')
                    ->all();
                $allowedPurchasableIds = array_merge($allowedPurchasableIds, $allowed);
            }
            $purchasableIds = $allowedPurchasableIds;
        }

        if (empty($purchasableIds)) {
            return;
        }

        $cprStartTime = microtime(true);
        $output?->write(PHP_EOL . 'Generating price data from catalog pricing rules... ');

        $this->setQueueProgress($queue, 20, 'Generating catalog pricing data');
        $catalogPricing = [];

        foreach (app(Stores::class)->getAllStores() as $store) {
            $priceByPurchasableId = DB::table(Table::PURCHASABLES_STORES)
                ->select(['purchasableId', 'basePrice', 'basePromotionalPrice'])
                ->where('storeId', $store->id)
                ->get()
                ->keyBy('purchasableId')
                ->all();

            // Include rules that haven't started yet, as their prices only apply between the rule's dates
            $runCatalogPricingRules = $catalogPricingRules ?? app(CatalogPricingRules::class)->getAllEnabledCatalogPricingRules($store->id)
                ->filter(fn(CatalogPricingRuleData $rule) => $rule->dateTo === null || $rule->dateTo->getTimestamp() >= time())
                ->all();

            foreach ($runCatalogPricingRules as $catalogPricingRule) {
                if ($catalogPricingRule->storeId !== $store->id || !$catalogPricingRule->enabled) {
                    continue;
                }

                if ($catalogPricingRule->getPurchasableIds() === null) {
                    $applyPurchasableIds = $purchasableIds;
                } else {
                    $applyPurchasableIds = $isAllPurchasables
                        ? $catalogPricingRule->getPurchasableIds()
                        : array_intersect($catalogPricingRule->getPurchasableIds(), $purchasableIds);
                }

                if (empty($applyPurchasableIds)) {
                    continue;
                }

                foreach ($applyPurchasableIds as $purchasableId) {
                    if (!isset($priceByPurchasableId[$purchasableId])) {
                        continue;
                    }

                    $row = $priceByPurchasableId[$purchasableId];

                    $catalogPrice = app(CatalogPricingRules::class)->generateRulePriceFromPrice(
                        $row->basePrice !== null ? (float)$row->basePrice : null,
                        $row->basePromotionalPrice !== null ? (float)$row->basePromotionalPrice : null,
                        $catalogPricingRule
                    );

                    if ($catalogPrice === null) {
                        continue;
                    }

                    $catalogPricing[] = [
                        $purchasableId,
                        $catalogPrice,
                        $store->id,
                        $catalogPricingRule->isPromotionalPrice,
                        $catalogPricingRule->id,
                        $catalogPricingRule->dateFrom ? \CraftCms\Cms\Support\Query::prepareDateForDb($catalogPricingRule->dateFrom) : null,
                        $catalogPricingRule->dateTo ? \CraftCms\Cms\Support\Query::prepareDateForDb($catalogPricingRule->dateTo) : null,
                        false,
                    ];
                }
            }
        }

        $cprExecutionLength = microtime(true) - $cprStartTime;
        $output?->write('done!');
        $output?->write(PHP_EOL . 'Created ' . count($catalogPricing) . ' rule price data in ' . round($cprExecutionLength, 2) . ' seconds' . PHP_EOL);

        // Concurrent generations would delete each other's freshly inserted rows
        $lock = Cache::lock('catalogpricinggenerate', 600);
        try {
            $lock->block(60);
        } catch (LockTimeoutException) {
            throw new \RuntimeException('Unable to acquire the catalog pricing generation lock.');
        }

        try {
            // Report progress outside the transaction: progress written inside it would hold a lock on the job's
            // progress row until it commits, and nobody else could see it before then anyway
            $this->setQueueProgress($queue, 40, 'Updating catalog prices');

            // TRUNCATE is DDL and causes an implicit commit on MySQL/MariaDB, so it runs before the transaction
            // opens. If a caller already has a transaction open, the rows are deleted inside it instead.
            $truncate = $isAllPurchasables && empty($catalogPricingRules) && DB::transactionLevel() === 0;
            if ($truncate) {
                DB::table(Table::CATALOG_PRICING)->truncate();
            }

            DB::beginTransaction();

            try {
                $this->insertCatalogPrices($purchasableIds, $isAllPurchasables, $truncate, $catalogPricingRules, $catalogPricing, $chunkSize, $output);
                DB::commit();
            } catch (\Throwable $e) {
                DB::rollBack();

                throw $e;
            }
        } finally {
            $lock->release();
        }

        $this->setQueueProgress($queue, 100);
    }

    /**
     * @param int[] $purchasableIds
     * @param CatalogPricingRuleData[]|null $catalogPricingRules
     * @param array<int, array<int, mixed>> $catalogPricing
     */
    private function insertCatalogPrices(array $purchasableIds, bool $isAllPurchasables, bool $truncated, ?array $catalogPricingRules, array $catalogPricing, int $chunkSize, ?OutputInterface $output): void
    {
        if (!$isAllPurchasables || !empty($catalogPricingRules)) {
            foreach (array_chunk($purchasableIds, 1000) as $chunk) {
                $where = ['purchasableId' => $chunk];
                $query = DB::table(Table::CATALOG_PRICING)->whereIn('purchasableId', $chunk);

                if (!empty($catalogPricingRules)) {
                    $ruleIds = array_column($catalogPricingRules, 'id');
                    $query->whereIn('catalogPricingRuleId', $ruleIds);
                }

                $query->delete();
            }
        } elseif (!$truncated) {
            DB::table(Table::CATALOG_PRICING)->delete();
        }

        if (empty($catalogPricingRules)) {
            $total = count($purchasableIds);
            $baseStateTime = microtime(true);
            $count = 1;

            $uuid = new Uuid();
            $now = new Now();

            foreach (array_chunk($purchasableIds, $chunkSize) as $chunk) {
                $fromCount = number_format($count, 0);
                $toCount = ($count + ($chunkSize - 1)) > $total ? $total : number_format($count + count($chunk) - 1, 0);

                $output?->write(PHP_EOL . sprintf('Generating base prices rows for purchasables %s to %s of %s... ', $fromCount, $toCount, $total));

                $chunk = array_map('intval', $chunk);

                DB::table(Table::CATALOG_PRICING)->insertUsing(
                    ['price', 'purchasableId', 'storeId', 'uid', 'dateCreated', 'dateUpdated'],
                    DB::table(Table::PURCHASABLES_STORES)
                        ->select(['basePrice', 'purchasableId', 'storeId', $uuid, $now, $now])
                        ->whereIn('purchasableId', $chunk),
                );

                DB::table(Table::CATALOG_PRICING)->insertUsing(
                    ['price', 'purchasableId', 'storeId', 'isPromotionalPrice', 'uid', 'dateCreated', 'dateUpdated'],
                    DB::table(Table::PURCHASABLES_STORES)
                        ->select(['basePromotionalPrice', 'purchasableId', 'storeId', new Value(true), $uuid, $now, $now])
                        ->whereNotNull('basePromotionalPrice')
                        ->whereIn('purchasableId', $chunk),
                );

                $output?->write('done!');
                $count += $chunkSize;
            }

            $baseExecutionLength = microtime(true) - $baseStateTime;
            $output?->write(PHP_EOL . 'Generated ' . $total . ' base prices in ' . round($baseExecutionLength, 2) . ' seconds' . PHP_EOL);
        }

        if (!empty($catalogPricing)) {
            $count = 1;
            $startTime = microtime(true);
            $total = count($catalogPricing);

            foreach (array_chunk($catalogPricing, $chunkSize) as $chunk) {
                $fromCount = number_format($count, 0);
                $toCount = ($count + ($chunkSize - 1)) > $total ? number_format($total, 0) : number_format($count + count($chunk) - 1, 0);

                $output?->write(PHP_EOL . sprintf('Inserting catalog pricing rule prices rows %s to %s of %s... ', $fromCount, $toCount, number_format($total, 0)));

                DB::table(Table::CATALOG_PRICING)->insert(array_map(fn($row) => [
                    'purchasableId' => $row[0],
                    'price' => $row[1],
                    'storeId' => $row[2],
                    'isPromotionalPrice' => $row[3],
                    'catalogPricingRuleId' => $row[4],
                    'dateFrom' => $row[5],
                    'dateTo' => $row[6],
                    'hasUpdatePending' => $row[7],
                    'uid' => Str::uuid()->toString(),
                    'dateCreated' => now()->toDateTimeString(),
                    'dateUpdated' => now()->toDateTimeString(),
                ], $chunk));

                $count += $chunkSize;

                $output?->write('done!');
            }

            $executionLength = microtime(true) - $startTime;
            $output?->write(PHP_EOL . 'Generated ' . number_format($total, 0) . ' prices in ' . round($executionLength, 2) . ' seconds' . PHP_EOL);
        }
    }

    public function getCatalogPrice(int $purchasableId, ?int $storeId = null, ?int $userId = null, bool $isPromotionalPrice = false): ?float
    {
        $storeId ??= app(Stores::class)->getCurrentStore()->id;

        // Rules that require login only apply when the request is for that customer
        $userKey = $userId === null ? 'all' : $userId . (app(Customers::class)->isCurrentRequestForCustomer($userId) ? '-own' : '');
        $promoKey = $isPromotionalPrice ? 'promo' : 'standard';
        $key = 'catalog-price-' . implode('-', [$storeId, $userKey, $promoKey]);

        if ($this->allCatalogPrices === null || !isset($this->allCatalogPrices[$key])) {
            $result = $this->createCatalogPricesQuery($userId, $storeId)
                ->addSelect(['purchasableId'])
                ->get()
                ->keyBy('purchasableId');

            $this->allCatalogPrices[$key] = $result->pluck(
                $isPromotionalPrice ? 'promotionalPrice' : 'price',
                'purchasableId'
            )->all();
        }

        $price = $this->allCatalogPrices[$key][$purchasableId] ?? null;

        // MySQL and Postgres return decimals as strings
        return $price !== null ? (float)$price : null;
    }

    /**
     * @return Collection<int, CatalogPricingModel>
     */
    public function getCatalogPricesByPurchasableId(int $purchasableId, ?int $storeId = null): Collection
    {
        $storeId ??= app(Stores::class)->getCurrentStore()->id;

        $rows = $this->createCatalogPricesQuery(storeId: $storeId, allPrices: true)
            ->select(['id', 'price', 'purchasableId', 'storeId', 'isPromotionalPrice', 'catalogPricingRuleId', 'dateFrom', 'dateTo', 'uid'])
            ->where('cp.purchasableId', $purchasableId)
            ->whereNotNull('cp.catalogPricingRuleId')
            ->get()
            ->all();

        return collect($rows)->map(fn($row) => new CatalogPricingModel((array) $row));
    }

    /**
     * @return Collection<int, CatalogPricingModel>
     */
    public function getCatalogPrices(int $storeId, ?CatalogPricingCondition $conditionBuilder = null, bool $includeBasePrices = true, ?string $searchText = null, ?int $limit = null, ?int $offset = null): Collection
    {
        $rows = $this->buildCatalogPricesQuery($storeId, $conditionBuilder, $includeBasePrices, $searchText, $limit, $offset)
            ->select(['price', 'purchasableId', 'storeId', 'isPromotionalPrice', 'catalogPricingRuleId', 'dateFrom', 'dateTo', 'cp.uid'])
            ->orderBy('purchasableId')
            ->orderBy(new NotIsNull('catalogPricingRuleId'))
            ->orderBy('catalogPricingRuleId')
            ->orderBy('isPromotionalPrice')
            ->get()
            ->all();

        return collect($rows)->map(fn($row) => new CatalogPricingModel((array) $row));
    }

    public function getCatalogPricesPageInfo(int $storeId, ?CatalogPricingCondition $conditionBuilder = null, bool $includeBasePrices = true, ?string $searchText = null, int $limit = 100, int $offset = 0): array
    {
        $total = $this->buildCatalogPricesQuery($storeId, $conditionBuilder, $includeBasePrices, $searchText)
            ->select(['purchasableId'])
            ->groupBy('purchasableId')
            ->getCountForPagination();

        return [
            'first' => $offset + 1,
            'last' => $offset + $limit,
            'total' => $total,
            'prevUrl' => null,
            'nextUrl' => null,
        ];
    }

    public function markPricesAsUpdatePending(int|array|null $catalogPricingRuleId = null, int|array|null $purchasableId = null, int|array|null $storeId = null): void
    {
        $query = DB::table(Table::CATALOG_PRICING);

        if ($catalogPricingRuleId !== null) {
            is_array($catalogPricingRuleId) ? $query->whereIn('catalogPricingRuleId', $catalogPricingRuleId) : $query->where('catalogPricingRuleId', $catalogPricingRuleId);
        }
        if ($purchasableId !== null) {
            is_array($purchasableId) ? $query->whereIn('purchasableId', $purchasableId) : $query->where('purchasableId', $purchasableId);
        }
        if ($storeId !== null) {
            is_array($storeId) ? $query->whereIn('storeId', $storeId) : $query->where('storeId', $storeId);
        }

        $query->update(['hasUpdatePending' => true]);
    }

    /**
     * @param int $priority Ignored — Laravel's queue has no per-dispatch priority concept. Kept for
     * backwards compatibility with callers still passing it.
     */
    public function createCatalogPricingJob(array $config = [], int $priority = 100): void
    {
        $catalogPricingRuleIds = $this->_normalizeIds($config['catalogPricingRuleIds'] ?? null);
        $purchasableIds = $this->_normalizeIds($config['purchasableIds'] ?? null);

        if ($catalogPricingRuleIds === [] && $purchasableIds === []) {
            return;
        }

        $storeId = $config['storeId'] ?? null;
        $this->markPricesAsUpdatePending($catalogPricingRuleIds, $purchasableIds, $storeId);

        // If a transaction or savepoint rolls back, restore the buffer to what it held before it began queueing, so
        // only its IDs are discarded. Ancestors get their snapshot now too, before this one's IDs are buffered, so a
        // child that commits can't leave its IDs, or a flush whose callback is gone, in a parent that rolls back.
        $this->transactionsWithRollbackSnapshot ??= new WeakMap();
        $bufferedQueueIds = $this->bufferedQueueIds;
        $flushScheduled = $this->flushScheduled;
        for (
            $transaction = app('db.transactions')->callbackApplicableTransactions()->last();
            $transaction && !isset($this->transactionsWithRollbackSnapshot[$transaction]);
            $transaction = $transaction->parent
        ) {
            $this->transactionsWithRollbackSnapshot[$transaction] = true;
            $transaction->addCallbackForRollback(function() use ($bufferedQueueIds, $flushScheduled) {
                $this->bufferedQueueIds = $bufferedQueueIds;
                $this->flushScheduled = $flushScheduled;
            });
        }

        // Queue purchasable-based and rule-based work into separate rows so they are never cross-contaminated.
        // Catalog pricing rules determine which purchasables are relevant, so the two must be processed independently.

        if (!empty($purchasableIds) || ($purchasableIds === null && empty($catalogPricingRuleIds))) {
            // Specific purchasable IDs: these will be regenerated against all applicable rules
            $this->bufferQueueIds($storeId, CatalogPricingQueueRecord::TYPE_PURCHASABLE, $purchasableIds);
        }

        if (!empty($catalogPricingRuleIds)) {
            $this->bufferQueueIds($storeId, CatalogPricingQueueRecord::TYPE_RULE, $catalogPricingRuleIds);
        }

        if ($this->flushScheduled) {
            return;
        }

        // Write the IDs once the outermost transaction commits, so an element save, such as a product saving
        // its variants, queues one job, and the queue lock is never held for the length of the save.
        // afterCommit() runs right away outside a transaction.
        $this->flushScheduled = true;
        DB::afterCommit(fn() => $this->flushBufferedCatalogPricingIds());
    }

    /**
     * Writes the buffered IDs to the queue table and dispatches one job to process them.
     *
     * The surrounding save has already committed, so failures are logged rather than thrown. When the queue table
     * can't be written to, a job that carries the IDs itself is dispatched instead.
     */
    public function flushBufferedCatalogPricingIds(): void
    {
        $buffered = $this->bufferedQueueIds;
        $this->bufferedQueueIds = [];
        $this->flushScheduled = false;

        if (empty($buffered)) {
            return;
        }

        $dispatchJob = false;

        foreach ($buffered as $entry) {
            if ($this->queueCatalogPricingIdsWithRetry($entry['storeId'], $entry['type'], $entry['ids'])) {
                $dispatchJob = true;
                continue;
            }

            $this->dispatchJobWithIds($entry);
        }

        if ($dispatchJob) {
            $this->dispatchJob(new CatalogPricingJob());
        }
    }

    public function hasUnreservedCatalogPricingQueueRows(): bool
    {
        return DB::table(Table::CATALOG_PRICING_QUEUE)->where('reserved', false)->exists();
    }

    /**
     * Returns whether any queue rows are waiting to be reserved, including rows whose job died without releasing them.
     *
     * @internal
     */
    public function hasPendingCatalogPricingQueueRows(): bool
    {
        return $this->wherePendingQueueRow(DB::table(Table::CATALOG_PRICING_QUEUE))->exists();
    }

    public function areCatalogPricingJobsRunning(): bool
    {
        return DB::table(Table::CATALOG_PRICING_QUEUE)->exists();
    }

    /**
     * Reserves one pending queue row for processing.
     *
     * A row whose job died without releasing it counts as pending once its reservation expires.
     *
     * @param int|null $timeout The calling job's timeout, in seconds. Defaults to {@see CatalogPricingJob}'s.
     */
    public function reserveCatalogPricingQueueRow(?int $timeout = null): ?CatalogPricingQueueRecord
    {
        $lock = Cache::lock('catalogpricingqueue', 30);

        // Use the same lock as the write methods so that reservation and inserts/merges are fully serialised.
        // Waits briefly for a write operation to finish, otherwise returns null and lets the next
        // queue job execution pick up the row instead.
        try {
            $lock->block(2);
        } catch (LockTimeoutException) {
            return null;
        }

        try {
            $pendingId = $this->wherePendingQueueRow(DB::table(Table::CATALOG_PRICING_QUEUE))
                // Unreserved rows first: newly queued work shouldn't wait behind rows whose job died
                ->orderBy('reserved')
                ->orderBy('id')
                ->value('id');

            if (!$pendingId) {
                return null;
            }

            // Laravel stops a job once it passes its timeout, so the row is free again after that
            $timeout ??= $this->defaultJobTimeout();

            // Claim the row only if it's still pending, in case another worker claimed it since it was selected
            // (the lock can expire, or not be shared between servers)
            $claimed = $this->wherePendingQueueRow(DB::table(Table::CATALOG_PRICING_QUEUE)->where('id', (int)$pendingId))
                ->update([
                    'reserved' => true,
                    'reservedUntil' => Query::prepareDateForDb(now('UTC')->addSeconds($timeout)),
                    'dateUpdated' => Query::prepareDateForDb(now()),
                ]);

            return $claimed ? CatalogPricingQueueRecord::find((int)$pendingId) : null;
        } finally {
            $lock->release();
        }
    }

    public function releaseCatalogPricingQueueRowById(int $id): void
    {
        $record = CatalogPricingQueueRecord::find($id);
        if ($record) {
            $record->reserved = false;
            $record->reservedUntil = null;
            $record->save();
        }
    }

    /**
     * Limits a query to unreserved rows and rows whose job died without releasing them.
     *
     * Rows reserved before `reservedUntil` existed count as abandoned once they've been reserved for twice the job's
     * timeout. Reserving a row updated it, and merges only touch unreserved rows, so their `dateUpdated` is when
     * they were reserved.
     *
     * @see https://github.com/craftcms/commerce/issues/4505
     */
    private function wherePendingQueueRow(\Illuminate\Database\Query\Builder $query): \Illuminate\Database\Query\Builder
    {
        $now = now('UTC');
        $legacyCutoff = $now->copy()->subSeconds($this->defaultJobTimeout() * 2);

        return $query->where(fn(\Illuminate\Database\Query\Builder $query) => $query
            ->where('reserved', false)
            ->orWhere(fn(\Illuminate\Database\Query\Builder $query) => $query
                ->where('reserved', true)
                ->where(fn(\Illuminate\Database\Query\Builder $query) => $query
                    ->where('reservedUntil', '<', Query::prepareDateForDb($now))
                    ->orWhere(fn(\Illuminate\Database\Query\Builder $query) => $query
                        ->whereNull('reservedUntil')
                        ->where('dateUpdated', '<', Query::prepareDateForDb($legacyCutoff))))));
    }

    private function defaultJobTimeout(): int
    {
        return (new CatalogPricingJob())->timeout;
    }

    public function deleteCatalogPricingQueueRowById(int $id): void
    {
        CatalogPricingQueueRecord::where('id', $id)->delete();
    }

    /**
     * Queues catalog pricing regeneration IDs by row type, merging into any existing unreserved row
     * for the same store and type.
     *
     * @throws \RuntimeException if the queue mutex cannot be acquired
     */
    private function _queueCatalogPricingIds(?int $storeId, string $type, ?array $ids): void
    {
        $lock = Cache::lock('catalogpricingqueue', 30);
        try {
            $lock->block(2);
        } catch (LockTimeoutException) {
            throw new \RuntimeException('Unable to acquire the catalog pricing queue mutex.');
        }

        try {
            // Merge into an existing unreserved row for the same store and type.
            $pendingRecord = CatalogPricingQueueRecord::where('storeId', $storeId)
                ->where('type', $type)
                ->where('reserved', false)
                ->first();

            if ($pendingRecord) {
                // Merge IDs, preserving null to represent the broader "all IDs" scope.
                $pendingIds = $pendingRecord->ids;
                $ids = ($pendingIds === null || $ids === null)
                    ? null
                    : $this->_normalizeIds(array_merge($pendingIds, $ids));

                $pendingRecord->ids = $ids;
                $pendingRecord->save();

                return;
            }

            $record = new CatalogPricingQueueRecord();
            $record->storeId = $storeId;
            $record->type = $type;
            $record->ids = $ids;
            $record->reserved = false;
            $record->save();
        } finally {
            $lock->release();
        }
    }

    /**
     * @param int[]|null $ids
     */
    private function bufferQueueIds(?int $storeId, string $type, ?array $ids): void
    {
        $key = ($storeId ?? 'null') . '|' . $type;

        if (!isset($this->bufferedQueueIds[$key])) {
            $this->bufferedQueueIds[$key] = ['storeId' => $storeId, 'type' => $type, 'ids' => $ids];
            return;
        }

        // Null means every ID, so it wins over a list
        $existing = $this->bufferedQueueIds[$key]['ids'];
        $this->bufferedQueueIds[$key]['ids'] = ($existing === null || $ids === null)
            ? null
            : $this->_normalizeIds(array_merge($existing, $ids));
    }

    /**
     * Writes IDs to the queue table, retrying once on lock contention.
     *
     * @param int[]|null $ids
     * @return bool whether the IDs were written
     */
    private function queueCatalogPricingIdsWithRetry(?int $storeId, string $type, ?array $ids): bool
    {
        try {
            $this->_queueCatalogPricingIds($storeId, $type, $ids);
            return true;
        } catch (\Throwable) {
            usleep(250000);
        }

        try {
            $this->_queueCatalogPricingIds($storeId, $type, $ids);
            return true;
        } catch (\Throwable $e) {
            Log::error('Unable to queue catalog pricing regeneration: ' . $e->getMessage(), ['exception' => $e]);
            return false;
        }
    }

    /**
     * Dispatches a job that carries its IDs itself, for when the queue table can't be written to.
     *
     * Jobs for every purchasable, or for rules without a store, can't carry their IDs, so they're only logged.
     *
     * @param array{storeId: int|null, type: string, ids: int[]|null} $entry
     */
    private function dispatchJobWithIds(array $entry): void
    {
        $isRule = $entry['type'] === CatalogPricingQueueRecord::TYPE_RULE;

        if ($entry['ids'] === null || ($isRule && $entry['storeId'] === null)) {
            Log::error('Unable to queue catalog pricing regeneration. Run `php craft commerce:pricing-catalog:generate` to regenerate catalog prices.');
            return;
        }

        $this->dispatchJob(new CatalogPricingJob(
            purchasableIds: $isRule ? null : $entry['ids'],
            catalogPricingRuleIds: $isRule ? $entry['ids'] : null,
            storeId: $entry['storeId'],
        ));
    }

    private function dispatchJob(CatalogPricingJob $job): void
    {
        try {
            dispatch($job);
        } catch (\Throwable $e) {
            Log::error('Unable to dispatch the catalog pricing job: ' . $e->getMessage(), ['exception' => $e]);
        }
    }

    private function _normalizeIds(?array $ids): ?array
    {
        if ($ids === null) {
            return null;
        }

        $ids = array_map(fn(mixed $id) => (int)$id, $ids);
        $ids = array_values(array_unique(array_filter($ids, fn(int $id) => $id > 0)));
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    /**
     * Creates a query for catalog prices, selecting price/promotionalPrice/salePrice columns.
     */
    public function createCatalogPricesQuery(?int $userId = null, int|string|null $storeId = null, bool $allPrices = false, ?CatalogPricingCondition $condition = null): \Illuminate\Database\Query\Builder
    {
        // SQLite (test suite only) returns MIN() of a decimal column as a float.
        $decimal = fn(Expression $expression): Expression => DB::connection()->getDriverName() === 'sqlite'
            ? new Cast($expression, 'DECIMAL(24,6)')
            : $expression;
        $minPrice = fn(bool $isPromotionalPrice): Min => new Min(new CaseGroup([
            new CaseRule('price', new Equal('isPromotionalPrice', new Value($isPromotionalPrice))),
        ]));

        $query = DB::table(Table::CATALOG_PRICING . ' as cp')
            ->select([
                new Alias($decimal($minPrice(false)), 'price'),
                new Alias($decimal($minPrice(true)), 'promotionalPrice'),
                new Alias($decimal(new Min('price')), 'salePrice'),
            ]);

        $condition ??= Conditions::createCondition([
            'class' => CatalogPricingCondition::class,
            'allPrices' => $allPrices,
        ]);

        if ($userId) {
            $condition->addConditionRule(Conditions::createConditionRule([
                'class' => CatalogPricingCustomerConditionRule::class,
                'customerId' => $userId,
            ]));
        }

        /** @var CatalogPricingCondition $condition */
        $condition->modifyQuery($query);

        // Plain where()s rather than whereRaw() — the column is camelCase, and an unquoted
        // raw fragment gets folded to lowercase by Postgres, no longer matching it.
        $query->where(function($q) {
            $q->whereNull('dateFrom')->orWhere('dateFrom', '<=', Query::prepareDateForDb(new DateTime()));
        })->where(function($q) {
            $q->whereNull('dateTo')->orWhere('dateTo', '>=', Query::prepareDateForDb(new DateTime()));
        });

        if (!$allPrices) {
            $query->groupBy(['purchasableId', 'storeId']);
        }

        if ($storeId) {
            $query->where('storeId', $storeId);
        }

        return $query;
    }

    /**
     * @deprecated in 5.1.0. Use createCatalogPricesQuery() instead.
     */
    public function createCatalogPricingQuery(?int $userId = null, int|string|null $storeId = null, ?bool $isPromotionalPrice = null, bool $allPrices = false, ?CatalogPricingCondition $condition = null): \Illuminate\Database\Query\Builder
    {
        $query = DB::table(Table::CATALOG_PRICING . ' as cp')
            ->select([new Alias(new Min('price'), 'price')]);

        $condition ??= Conditions::createCondition([
            'class' => CatalogPricingCondition::class,
            'allPrices' => $allPrices,
        ]);

        if ($userId) {
            $condition->addConditionRule(Conditions::createConditionRule([
                'class' => CatalogPricingCustomerConditionRule::class,
                'customerId' => $userId,
            ]));
        }

        /** @var CatalogPricingCondition $condition */
        $condition->modifyQuery($query);

        $query->where(function($q) {
            $q->whereNull('dateFrom')->orWhere('dateFrom', '<=', Query::prepareDateForDb(new DateTime()));
        })->where(function($q) {
            $q->whereNull('dateTo')->orWhere('dateTo', '>=', Query::prepareDateForDb(new DateTime()));
        })->orderBy('purchasableId')->orderBy('price');

        if (!$allPrices) {
            $query->groupBy(['purchasableId', 'storeId']);
        }

        if ($storeId) {
            $query->where('storeId', $storeId);
        }

        if ($isPromotionalPrice !== null) {
            $query->where('isPromotionalPrice', $isPromotionalPrice);
        }

        return $query;
    }

    private function buildCatalogPricesQuery(int $storeId, ?CatalogPricingCondition $conditionBuilder = null, bool $includeBasePrices = true, ?string $searchText = null, ?int $limit = null, ?int $offset = null): \Illuminate\Database\Query\Builder
    {
        $query = $this->createCatalogPricesQuery(storeId: $storeId, allPrices: true, condition: $conditionBuilder);

        if (!$includeBasePrices) {
            $query->whereNotNull('catalogPricingRuleId');
        }

        $subQuery = DB::table(Table::PURCHASABLES)->select('id');

        if ($limit) {
            $subQuery->limit($limit);
        }
        if ($offset) {
            $subQuery->offset($offset);
        }

        if ($searchText) {
            $likeOp = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $subQuery->where('description', $likeOp, '%' . $searchText . '%');
        }

        $query->joinSub($subQuery, 'purchasables', 'purchasables.id', '=', 'cp.purchasableId');

        if ($conditionBuilder !== null) {
            $conditionBuilder->modifyQuery($query);
        }

        return $query;
    }

    /**
     * $queue is deliberately untyped: it's either a `CraftCms\Cms\Queue\Job` instance (this
     * class's own createCatalogPricingJob()/CatalogPricingJob::handle() pass `$this`, which
     * widens the base class's normally-protected setProgress() to public), or a legacy
     * `yii\queue\Queue`/`craft\queue\QueueInterface` instance forwarded by the deprecated
     * `craft\commerce\services\CatalogPricing::generateCatalogPrices()` wrapper for
     * backwards-compatible callers. Both happen to expose a compatible setProgress(int, ?string)
     * method, but share no common interface to type-hint against, and the new Job base class's
     * own setProgress() isn't public - only CatalogPricingJob's override is - so this can't be
     * tightened without either breaking that legacy call path or making Job::setProgress()
     * public for every job.
     */
    private function setQueueProgress(mixed $queue, float $progress, ?string $label = null): void
    {
        if (is_object($queue) && method_exists($queue, 'setProgress')) {
            $queue->setProgress((int) $progress, $label);
        }
    }
}

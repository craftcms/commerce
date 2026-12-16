<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\services;

use Craft;
use craft\commerce\base\Purchasable;
use craft\commerce\db\Table;
use craft\commerce\elements\conditions\purchasables\CatalogPricingCondition;
use craft\commerce\elements\conditions\purchasables\CatalogPricingCustomerConditionRule;
use craft\commerce\models\CatalogPricing as CatalogPricingModel;
use craft\commerce\models\CatalogPricingRule;
use craft\commerce\Plugin;
use craft\commerce\queue\jobs\CatalogPricing as CatalogPricingJob;
use craft\commerce\records\CatalogPricingQueue as CatalogPricingQueueRecord;
use craft\db\Connection;
use craft\db\Query;
use craft\errors\DeprecationException;
use craft\errors\SiteNotFoundException;
use craft\events\ModelEvent;
use craft\helpers\ArrayHelper;
use craft\helpers\Console;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Queue as QueueHelper;
use craft\queue\QueueInterface;
use DateTime;
use Illuminate\Support\Collection;
use yii\base\Component;
use yii\base\InvalidConfigException;
use yii\db\Exception;
use yii\db\Expression;
use yii\queue\Queue;

/**
 * Catalog Pricing service.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.0.0
 */
class CatalogPricing extends Component
{
    /**
     * @var array|null
     */
    private ?array $_allCatalogPrices = null;

    /**
     * @var array<string, array{storeId: int|null, type: string, ids: int[]|null}>
     */
    private array $_bufferedQueueIds = [];

    /**
     * @var array<string, array{storeId: int|null, type: string, ids: int[]|null, priority: int|null}>
     */
    private array $_retryQueueIds = [];

    private ?int $_bufferedPriority = null;

    private bool $_flushHooked = false;

    /**
     * @var array{id: int, ttr: int}|null The queue row this process reserved and is working on
     */
    private ?array $_reservation = null;

    /**
     * @param Queue|QueueInterface|null $queue
     * @param float $progress
     * @param string|null $label
     * @return void
     */
    private function setQueueProgress(Queue|QueueInterface|null $queue, float $progress, ?string $label = null): void
    {
        if ($queue instanceof QueueInterface) {
            $queue->setProgress((int)$progress, $label);

            // Craft's queue keeps a job alive for another TTR each time it reports progress, so keep its row reserved too
            if ($this->_reservation) {
                Db::update(Table::CATALOG_PRICING_QUEUE, [
                    'reservedUntil' => Db::prepareDateForDb(DateTimeHelper::currentUTCDateTime()->modify(sprintf('+%d seconds', $this->_reservation['ttr']))),
                ], ['id' => $this->_reservation['id'], 'reserved' => true], updateTimestamp: false);
            }
        }
    }

    /**
     * @param array|null $purchasableIds
     * @param CatalogPricingRule[]|null $catalogPricingRules
     * @param bool $showConsoleOutput
     * @param Queue|QueueInterface|null $queue
     * @return void
     * @throws Exception
     * @throws InvalidConfigException
     */
    public function generateCatalogPrices(?array $purchasableIds = null, ?array $catalogPricingRules = null, bool $showConsoleOutput = false, Queue|QueueInterface $queue = null): void
    {
        if ($catalogPricingRules === []) {
            return;
        }

        $chunkSize = 1000;
        $this->setQueueProgress($queue, 10, 'Retrieving purchasables');

        $isAllPurchasables = $purchasableIds === null;
        if ($isAllPurchasables) {
            $purchasableIds = (new Query())
                ->select(['purchasables.id'])
                ->from(Table::PURCHASABLES . ' purchasables')
                ->innerJoin(\craft\db\Table::ELEMENTS . ' e', '[[e.id]] = [[purchasables.id]]')
                // Make sure we aren't putting and draft or revision purchasables in the catalog pricing table
                ->where(['e.revisionId' => null])
                ->andWhere(['e.draftId' => null])
                ->column();
        } else {
            // If purchasable IDs have been passed in remove all IDs that are revisions or drafts
            $allowedPurchasableIds = [];
            // Chunk through the IDs to avoid hitting the int limit in the where clause
            foreach (array_chunk($purchasableIds, 2000) as $purchasableIdsChunk) {
                $allowedPurchasableIds = array_merge($allowedPurchasableIds, (new Query())
                    ->select(['purchasables.id'])
                    ->from(Table::PURCHASABLES . ' purchasables')
                    ->innerJoin(\craft\db\Table::ELEMENTS . ' e', '[[e.id]] = [[purchasables.id]]')
                    ->where(['e.revisionId' => null])
                    ->andWhere(['e.draftId' => null])
                    ->andWhere(['purchasables.id' => $purchasableIdsChunk])
                    ->column());
            }

            $purchasableIds = $allowedPurchasableIds;
        }

        if (empty($purchasableIds)) {
            return;
        }

        // @TODO Consider marking catalog prices for the affected purchasables as pending here so consumers can detect a stale state while regeneration is in progress

        $cprStartTime = microtime(true);
        if ($showConsoleOutput) {
            Console::stdout(PHP_EOL . 'Generating price data from catalog pricing rules... ');
        }

        $this->setQueueProgress($queue, 20, 'Generating catalog pricing data');
        $catalogPricing = [];
        foreach (Plugin::getInstance()->getStores()->getAllStores() as $store) {
            $priceByPurchasableId = (new Query())
                ->select(['purchasableId', 'basePrice', 'basePromotionalPrice'])
                ->from([Table::PURCHASABLES_STORES])
                ->where(['storeId' => $store->id])
                ->indexBy('purchasableId')
                ->all();

            // Include rules that haven't started yet, as their prices only apply between the rule's dates
            $runCatalogPricingRules = $catalogPricingRules ?? Plugin::getInstance()->getCatalogPricingRules()->getAllEnabledCatalogPricingRules($store->id)
                ->filter(fn(CatalogPricingRule $rule) => $rule->dateTo === null || $rule->dateTo->getTimestamp() >= time())
                ->all();

            foreach ($runCatalogPricingRules as $catalogPricingRule) {
                // Skip rule processing if it isn't for this store.
                // This is in case incompatible rules were passed in.
                if ($catalogPricingRule->storeId !== $store->id) {
                    continue;
                }

                // Skip rule if the rule is not enabled
                if (!$catalogPricingRule->enabled) {
                    continue;
                }

                // If `getPurchasableIds()` is `null` this means all purchasables
                if ($catalogPricingRule->getPurchasableIds() === null) {
                    $applyPurchasableIds = $purchasableIds;
                } else {
                    $applyPurchasableIds = $isAllPurchasables ? $catalogPricingRule->getPurchasableIds() : array_intersect($catalogPricingRule->getPurchasableIds(), $purchasableIds);
                }

                if (empty($applyPurchasableIds)) {
                    continue;
                }

                foreach ($applyPurchasableIds as $purchasableId) {
                    if (!isset($priceByPurchasableId[$purchasableId])) {
                        continue;
                    }

                    $catalogPrice = Plugin::getInstance()->getCatalogPricingRules()->generateRulePriceFromPrice($priceByPurchasableId[$purchasableId]['basePrice'], $priceByPurchasableId[$purchasableId]['basePromotionalPrice'], $catalogPricingRule);

                    if ($catalogPrice === null) {
                        continue;
                    }

                    $catalogPricing[] = [
                        $purchasableId, // purchasableId
                        $catalogPrice, // price
                        $store->id, // storeId
                        $catalogPricingRule->isPromotionalPrice, // isPromotionalPrice
                        $catalogPricingRule->id, // catalogPricingRuleId
                        $catalogPricingRule->dateFrom ? Db::prepareDateForDb($catalogPricingRule->dateFrom) : null, // dateFrom
                        $catalogPricingRule->dateTo ? Db::prepareDateForDb($catalogPricingRule->dateTo) : null, // dateTo
                        false, // hasUpdatePending
                    ];
                }
            }
        }

        $cprExecutionLength = microtime(true) - $cprStartTime;
        if ($showConsoleOutput) {
            Console::stdout('done!');
            Console::stdout(PHP_EOL . 'Created ' . count($catalogPricing) . ' rule price data in ' . round($cprExecutionLength, 2) . ' seconds' . PHP_EOL);
        }

        $mutex = Craft::$app->getMutex();

        if (!$mutex->acquire('catalogpricinggenerate', 60)) {
            throw new \RuntimeException('Unable to acquire the catalog pricing generation mutex.');
        }

        $transaction = null;

        try {
            // Report progress outside the transaction: queue writes and reservation renewals made inside it would
            // hold locks until it commits, and a failure in them would leave a half-run transaction behind
            $this->setQueueProgress($queue, 40, 'Updating catalog prices');
            $transaction = Craft::$app->getDb()->beginTransaction();
            // Truncate the catalog pricing table
            if (!$isAllPurchasables || !empty($catalogPricingRules)) {
                // If purchasable IDs are passed in or catalog pricing rules are passed in
                // only delete the rows for those purchasable IDs and catalog pricing rules
                foreach (array_chunk($purchasableIds, 1000) as $purchasableIdsChunk) {
                    $where = ['purchasableId' => $purchasableIdsChunk];

                    // If passing catalog pricing rules only delete the rows for those rules
                    if (!empty($catalogPricingRules)) {
                        $where['catalogPricingRuleId'] = ArrayHelper::getColumn($catalogPricingRules, 'id');
                    }

                    Craft::$app->getDb()->createCommand()
                        ->delete(Table::CATALOG_PRICING, $where)
                        ->execute();
                }
            } else {
                Craft::$app->getDb()->createCommand()->truncateTable(Table::CATALOG_PRICING)->execute();
            }

            // If there are no specific catalog pricing rules passed in then copy the base prices into the catalog pricing table
            if (empty($catalogPricingRules)) {
                $total = count($purchasableIds);
                $baseStateTime = microtime(true);
                $count = 1;
                // Copy base prices into the catalog pricing table with a query for speed
                // Batch through the purchasable IDs as we don't know what is passed in and don't want to hit the int limit in the where clause
                foreach (array_chunk($purchasableIds, $chunkSize) as $purchasableIdsChunk) {
                    $fromCount = Craft::$app->getFormatter()->asDecimal($count, 0);
                    $toCount = ($count + ($chunkSize - 1)) > count($purchasableIds) ? $total : Craft::$app->getFormatter()->asDecimal($count + count($purchasableIdsChunk) - 1, 0);
                    if ($showConsoleOutput) {
                        Console::stdout(PHP_EOL . sprintf('Generating base prices rows for purchasables %s to %s of %s... ', $fromCount, $toCount, $total));
                    }

                    $uuidFunction = Craft::$app->getDb()->getIsPgsql() ? 'gen_random_uuid()' : 'UUID()';

                    $schema = Craft::$app->getDb()->getSchema();
                    $catalogPricingTable = $schema->getRawTableName(Table::CATALOG_PRICING);
                    $commercePurchasablesStoresTable = $schema->getRawTableName(Table::PURCHASABLES_STORES);

                    $insert = Craft::$app->getDb()->createCommand()->setSql('
        INSERT INTO [[' . $catalogPricingTable . ']] ([[price]], [[purchasableId]], [[storeId]], [[uid]], [[dateCreated]], [[dateUpdated]])
        SELECT [[basePrice]], [[purchasableId]], [[storeId]], ' . $uuidFunction . ', NOW(), NOW() FROM [[' . $commercePurchasablesStoresTable . ']]
        WHERE [[purchasableId]] IN (' . implode(',', $purchasableIdsChunk) . ')
                    ');
                    $insert->execute();

                    $insert = Craft::$app->getDb()->createCommand()->setSql('
        INSERT INTO [[' . $catalogPricingTable . ']] ([[price]], [[purchasableId]], [[storeId]], [[isPromotionalPrice]], [[uid]], [[dateCreated]], [[dateUpdated]])
        SELECT [[basePromotionalPrice]], [[purchasableId]], [[storeId]], true, ' . $uuidFunction . ', NOW(), NOW() FROM [[' . $commercePurchasablesStoresTable . ']]
        WHERE (NOT ([[basePromotionalPrice]] is null)) AND [[purchasableId]] IN (' . implode(',', $purchasableIdsChunk) . ')
                    ');
                    $insert->execute();

                    if ($showConsoleOutput) {
                        Console::stdout('done!');
                    }
                    $count += $chunkSize;
                }
                $baseExecutionLength = microtime(true) - $baseStateTime;
                if ($showConsoleOutput) {
                    Console::stdout(PHP_EOL . 'Generated ' . $total . ' base prices in ' . round($baseExecutionLength, 2) . ' seconds' . PHP_EOL);
                }
            }

            // Batch through `$catalogPricing` and insert into the catalog pricing table
            if (!empty($catalogPricing)) {
                $count = 1;
                $startTime = microtime(true);
                $total = Craft::$app->getFormatter()->asDecimal(count($catalogPricing), 0);
                foreach (array_chunk($catalogPricing, $chunkSize) as $catalogPricingChunk) {
                    $fromCount = Craft::$app->getFormatter()->asDecimal($count, 0);
                    $toCount = ($count + ($chunkSize - 1)) > count($catalogPricing) ? $total : Craft::$app->getFormatter()->asDecimal($count + count($catalogPricingChunk) - 1, 0);
                    if ($showConsoleOutput) {
                        Console::stdout(PHP_EOL . sprintf('Inserting catalog pricing rule prices rows %s to %s of %s... ', $fromCount, $toCount, $total));
                    }
                    Craft::$app->getDb()->createCommand()->batchInsert(Table::CATALOG_PRICING, [
                        'purchasableId',
                        'price',
                        'storeId',
                        'isPromotionalPrice',
                        'catalogPricingRuleId',
                        'dateFrom',
                        'dateTo',
                        'hasUpdatePending',
                    ], $catalogPricingChunk)->execute();
                    $count += $chunkSize;
                    if ($showConsoleOutput) {
                        Console::stdout('done!');
                    }
                }

                $executionLength = microtime(true) - $startTime;
                if ($showConsoleOutput) {
                    Console::stdout(PHP_EOL . 'Generated ' . $total . ' prices in ' . round($executionLength, 2) . ' seconds' . PHP_EOL);
                }
            }

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction?->rollBack();

            throw $e;
        } finally {
            $mutex->release('catalogpricinggenerate');
        }
        $this->setQueueProgress($queue, 100);
    }

    /**
     * Return the catalog price for a purchasable.
     *
     * @param int $purchasableId
     * @param int|null $storeId
     * @param int|null $userId
     * @param bool $isPromotionalPrice
     * @return float|null
     * @throws InvalidConfigException
     */
    public function getCatalogPrice(int $purchasableId, ?int $storeId = null, ?int $userId = null, bool $isPromotionalPrice = false): ?float
    {
        $storeId ??= Plugin::getInstance()->getStores()->getCurrentStore()->id;
        $userKey = $userId ?? 'all';
        $promoKey = $isPromotionalPrice ? 'promo' : 'standard';
        $key = 'catalog-price-' . implode('-', [$storeId, $userKey, $promoKey]);

        if ($this->_allCatalogPrices === null || !isset($this->_allCatalogPrices[$key])) {
            $query = $this->createCatalogPricesQuery($userId, $storeId)
                ->addSelect(['purchasableId'])
                ->indexBy('purchasableId')
                ->collect();

            $this->_allCatalogPrices[$key] = $query->pluck($isPromotionalPrice ? 'promotionalPrice' : 'price', 'purchasableId');
        }

        return $this->_allCatalogPrices[$key][$purchasableId] ?? null;
    }

    /**
     * @param int $purchasableId
     * @param int|null $storeId
     * @return Collection<CatalogPricingModel>
     * @throws InvalidConfigException
     * @throws SiteNotFoundException
     */
    public function getCatalogPricesByPurchasableId(int $purchasableId, ?int $storeId = null): Collection
    {
        $storeId ??= Plugin::getInstance()->getStores()->getCurrentStore()->id;

        $allPriceRows = $this->createCatalogPricesQuery(storeId: $storeId, allPrices: true)
            // Override select to prevent `min`/grouping
            ->select([
                'id', 'price', 'purchasableId', 'storeId', 'isPromotionalPrice', 'catalogPricingRuleId', 'dateFrom', 'dateTo', 'uid',
            ])
            ->andWhere(['purchasableId' => $purchasableId])
            ->andWhere(['not', ['catalogPricingRuleId' => null]])
            ->all();

        $allPrices = [];
        foreach ($allPriceRows as $catalogPrice) {
            $allPrices[] = Craft::createObject(['class' => CatalogPricingModel::class, 'attributes' => $catalogPrice]);
        }

        return collect($allPrices);
    }

    /**
     * @param int $storeId
     * @param CatalogPricingCondition|null $conditionBuilder
     * @param string|null $searchText
     * @param int|null $limit
     * @param int|null $offset
     * @param bool $includeBasePrices
     * @return Collection
     * @throws InvalidConfigException
     */
    public function getCatalogPrices(int $storeId, ?CatalogPricingCondition $conditionBuilder = null, bool $includeBasePrices = true, ?string $searchText = null, ?int $limit = null, ?int $offset = null): Collection
    {
        $query = $this->_createCatalogPricesQuery($storeId, $conditionBuilder, $includeBasePrices, $searchText, $limit, $offset)
            ->select([
                'price', 'purchasableId', 'storeId', 'isPromotionalPrice', 'catalogPricingRuleId', 'dateFrom', 'dateTo', 'cp.uid',
            ]);

        $query->orderBy('purchasableId ASC, catalogPricingRuleId ASC');
        $results = $query->all();

        $catalogPrices = [];
        foreach ($results as $result) {
            $catalogPrices[] = Craft::createObject([
                'class' => CatalogPricingModel::class,
                'attributes' => $result,
            ]);
        }

        return collect($catalogPrices);
    }

    public function getCatalogPricesPageInfo(int $storeId, ?CatalogPricingCondition $conditionBuilder = null, bool $includeBasePrices = true, ?string $searchText = null, int $limit = 100, int $offset = 0)
    {
        $results = $this->_createCatalogPricesQuery($storeId, $conditionBuilder, $includeBasePrices, $searchText)
            ->select(['purchasableId'])
            ->groupBy(['purchasableId'])
            ->all();

        $total = count($results);

        return [
            'first' => $offset + 1,
            'last' => $offset + $limit,
            'total' => $total,
            'prevUrl' => null,
            'nextUrl' => null,
        ];
    }

    /**
     * @param int|array|null $catalogPricingRuleId
     * @param int|array|null $purchasableId
     * @param int|array|null $storeId
     * @return void
     * @throws Exception
     */
    public function markPricesAsUpdatePending(int|array|null $catalogPricingRuleId = null, int|array|null $purchasableId = null, int|array|null $storeId = null): void
    {
        $conditions = [];

        if ($catalogPricingRuleId !== null) {
            $conditions['catalogPricingRuleId'] = $catalogPricingRuleId;
        }

        if ($purchasableId !== null) {
            $conditions['purchasableId'] = $purchasableId;
        }

        if ($storeId !== null) {
            $conditions['storeId'] = $storeId;
        }

        Craft::$app->getDb()->createCommand()
            ->update(Table::CATALOG_PRICING, ['hasUpdatePending' => true], $conditions)
            ->execute();
    }

    /**
     * @param int $storeId
     * @param CatalogPricingCondition|null $conditionBuilder
     * @param string|null $searchText
     * @param bool $includeBasePrices
     * @param int|null $limit
     * @param int|null $offset
     * @return Query
     * @throws InvalidConfigException
     */
    private function _createCatalogPricesQuery(int $storeId, ?CatalogPricingCondition $conditionBuilder = null, bool $includeBasePrices = true, ?string $searchText = null, ?int $limit = null, ?int $offset = null): Query
    {
        $query = Plugin::getInstance()->getCatalogPricing()->createCatalogPricesQuery(storeId: $storeId, allPrices: true, condition: $conditionBuilder);

        if ($includeBasePrices === false) {
            $query->andWhere(['not', ['catalogPricingRuleId' => null]]);
        }

        $subQuery = (new Query())
            ->from(Table::PURCHASABLES)
            ->select(['id']);

        if ($limit) {
            $subQuery->limit($limit);
        }

        if ($offset) {
            $subQuery->offset($offset);
        }

        if ($searchText) {
            $likeOperator = Craft::$app->getDb()->getIsPgsql() ? 'ilike' : 'like';
            $subQuery->andWhere([$likeOperator, 'purchasables.description', $searchText]);
        }

        $query->innerJoin(['purchasables' => $subQuery], '[[purchasables.id]] = [[cp.purchasableId]]');

        // If there is a condition builder, modify the query
        $conditionBuilder?->modifyQuery($query);

        return $query;
    }

    /**
     * @param ModelEvent $event
     * @return void
     * @throws InvalidConfigException
     * @since 5.0.0
     * @deprecated in 5.5.0
     */
    public function afterSavePurchasableHandler(ModelEvent $event): void
    {
        $purchasable = $event->sender;
        if (!$purchasable instanceof Purchasable || $purchasable->propagating || $purchasable->getIsDraft() || $purchasable->getIsRevision()) {
            return;
        }

        $this->createCatalogPricingJob(['purchasableIds' => [$purchasable->id], 'storeId' => $purchasable->storeId]);
    }

    /**
     * @param array $config
     * @param int $priority
     * @return void
     * @throws InvalidConfigException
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

        // Queue purchasable-based and rule-based work into separate rows so they are never cross-contaminated.
        // Catalog pricing rules determine which purchasables are relevant, so the two must be processed independently.

        if (!empty($purchasableIds) || ($purchasableIds === null && empty($catalogPricingRuleIds))) {
            // Specific purchasable IDs: these will be regenerated against all applicable rules
            $this->_bufferQueueIds($storeId, CatalogPricingQueueRecord::TYPE_PURCHASABLE, $purchasableIds);
        }

        if (!empty($catalogPricingRuleIds)) {
            $this->_bufferQueueIds($storeId, CatalogPricingQueueRecord::TYPE_RULE, $catalogPricingRuleIds);
        }

        $this->_bufferedPriority = min($this->_bufferedPriority ?? $priority, $priority);

        $db = Craft::$app->getDb();

        if ($db->getTransaction() === null) {
            $this->flushBufferedCatalogPricingIds();
            return;
        }

        $this->_hookFlush();
    }

    /**
     * Writes any buffered catalog pricing IDs to the queue table and pushes a single queue job.
     *
     * Called once the outermost database transaction commits, so the queue mutex is only held briefly
     * and never for the duration of an element save.
     *
     * Failures are logged and never thrown. If a row can't be written, a job carrying the IDs is pushed instead,
     * unless the IDs are null or belong to a rule with no store. Those entries, and any whose job push also fails,
     * are retried on the next flush in the same process only. If the final job push fails, the rows stay queued
     * until the next job is pushed. Running `commerce/pricing-catalog/generate` regenerates prices directly, but
     * doesn't drain the queued rows.
     *
     * @return void
     * @since 5.7.11
     */
    public function flushBufferedCatalogPricingIds(): void
    {
        $buffered = $this->_bufferedQueueIds;
        $retry = $this->_retryQueueIds;
        $priorities = $this->_bufferedPriority !== null ? [$this->_bufferedPriority] : [];
        $this->_bufferedQueueIds = [];
        $this->_retryQueueIds = [];
        $this->_bufferedPriority = null;

        foreach ($retry as $entry) {
            $this->_mergeQueueIds($buffered, $entry['storeId'], $entry['type'], $entry['ids']);

            if ($entry['priority'] !== null) {
                $priorities[] = $entry['priority'];
            }
        }

        $priority = $priorities ? min($priorities) : 100;

        if (empty($buffered)) {
            return;
        }

        $pushJob = false;

        foreach ($buffered as $entry) {
            if ($this->_queueCatalogPricingIdsWithRetry($entry['storeId'], $entry['type'], $entry['ids'])) {
                $pushJob = true;
                continue;
            }

            if (!$this->_pushJobWithIds($entry, $priority)) {
                $this->_mergeQueueIds($this->_retryQueueIds, $entry['storeId'], $entry['type'], $entry['ids'], $priority);
            }
        }

        if (!$pushJob) {
            return;
        }

        try {
            QueueHelper::push(Craft::createObject(CatalogPricingJob::class, [['priority' => $priority]]), $priority);
        } catch (\Throwable $e) {
            Craft::error('Unable to push the catalog pricing job: ' . $e->getMessage(), __METHOD__);
            Craft::$app->getErrorHandler()->logException($e);
        }
    }

    /**
     * Pushes a job that carries its IDs directly, for when the queue table can't be written to.
     *
     * @param array{storeId: int|null, type: string, ids: int[]|null} $entry
     * @param int $priority
     * @return bool whether the job was pushed
     */
    private function _pushJobWithIds(array $entry, int $priority): bool
    {
        $isRule = $entry['type'] === CatalogPricingQueueRecord::TYPE_RULE;

        if ($entry['ids'] === null || ($isRule && $entry['storeId'] === null)) {
            return false;
        }

        $config = ['storeId' => $entry['storeId']];
        $config[$isRule ? 'catalogPricingRuleIds' : 'purchasableIds'] = $entry['ids'];

        try {
            QueueHelper::push(Craft::createObject(CatalogPricingJob::class, [$config]), $priority);
            return true;
        } catch (\Throwable $e) {
            Craft::error('Unable to push the catalog pricing job: ' . $e->getMessage(), __METHOD__);
            Craft::$app->getErrorHandler()->logException($e);
            return false;
        }
    }

    /**
     * @return void
     */
    private function _hookFlush(): void
    {
        if ($this->_flushHooked) {
            return;
        }

        $this->_flushHooked = true;
        $db = Craft::$app->getDb();

        $onFinish = function(bool $commit) use ($db, &$onCommit, &$onRollback) {
            if ($db->getTransaction() !== null) {
                return;
            }

            $db->off(Connection::EVENT_COMMIT_TRANSACTION, $onCommit);
            $db->off(Connection::EVENT_ROLLBACK_TRANSACTION, $onRollback);
            $this->_flushHooked = false;

            if ($commit) {
                $this->flushBufferedCatalogPricingIds();
            } else {
                $this->_bufferedQueueIds = [];
                $this->_bufferedPriority = null;
            }
        };

        $onCommit = fn() => $onFinish(true);
        $onRollback = fn() => $onFinish(false);

        $db->on(Connection::EVENT_COMMIT_TRANSACTION, $onCommit);
        $db->on(Connection::EVENT_ROLLBACK_TRANSACTION, $onRollback);
    }

    /**
     * @param int|null $storeId
     * @param string $type
     * @param int[]|null $ids
     * @return void
     */
    private function _bufferQueueIds(?int $storeId, string $type, ?array $ids): void
    {
        $this->_mergeQueueIds($this->_bufferedQueueIds, $storeId, $type, $ids);
    }

    /**
     * @param array<string, array{storeId: int|null, type: string, ids: int[]|null, priority?: int|null}> $entries
     * @param int|null $storeId
     * @param string $type
     * @param int[]|null $ids
     * @param int|null $priority
     * @return void
     */
    private function _mergeQueueIds(array &$entries, ?int $storeId, string $type, ?array $ids, ?int $priority = null): void
    {
        $key = ($storeId ?? 'null') . '|' . $type;

        if (!isset($entries[$key])) {
            $entries[$key] = ['storeId' => $storeId, 'type' => $type, 'ids' => $ids, 'priority' => $priority];
            return;
        }

        $priorities = array_filter([$entries[$key]['priority'] ?? null, $priority], fn($p) => $p !== null);
        $entries[$key]['priority'] = $priorities ? min($priorities) : null;

        $existing = $entries[$key]['ids'];
        $entries[$key]['ids'] = ($existing === null || $ids === null)
            ? null
            : $this->_normalizeIds(array_merge($existing, $ids));
    }

    /**
     * Writes IDs to the queue table, retrying briefly on lock contention. The surrounding save has already
     * committed, so a failure is logged and reported to the caller rather than thrown.
     *
     * @param int|null $storeId
     * @param string $type
     * @param int[]|null $ids
     * @return bool whether the IDs were written to the queue table
     */
    private function _queueCatalogPricingIdsWithRetry(?int $storeId, string $type, ?array $ids): bool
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
            Craft::error('Unable to queue catalog pricing regeneration: ' . $e->getMessage(), __METHOD__);
            Craft::$app->getErrorHandler()->logException($e);
            return false;
        }
    }

    /**
     * @return bool
     */
    public function areCatalogPricingJobsRunning(): bool
    {
        return (new Query())
            ->from(Table::CATALOG_PRICING_QUEUE)
            ->exists();
    }

    /**
     * Returns whether any queue rows are waiting to be reserved.
     *
     * @return bool
     * @since 5.7.11
     */
    public function hasUnreservedCatalogPricingQueueRows(): bool
    {
        return (new Query())
            ->from(Table::CATALOG_PRICING_QUEUE)
            ->where(['reserved' => false])
            ->exists();
    }

    /**
     * Reserves one pending queue row for processing.
     *
     * A row whose job died without releasing it counts as pending once its reservation expires.
     *
     * @param int|null $ttr The time to reserve the queue gave the calling job, in seconds. Defaults to the queue’s `ttr`.
     * @return CatalogPricingQueueRecord|null
     * @since 5.7.0
     */
    public function reserveCatalogPricingQueueRow(?int $ttr = null): ?CatalogPricingQueueRecord
    {
        $mutex = Craft::$app->getMutex();

        // Use the same lock as the write methods so that reservation and inserts/merges are fully serialised.
        // Waits briefly for a write operation to finish, otherwise returns null and lets the next
        // queue job execution pick up the row instead.
        if (!$mutex->acquire('catalogpricingqueue', 2)) {
            return null;
        }

        $record = null;
        $hasStaleRows = false;

        try {
            $pendingCondition = ['or', ['reserved' => false], $this->_staleCatalogPricingQueueRowCondition()];

            $pendingId = (new Query())
                ->select(['id'])
                ->from(Table::CATALOG_PRICING_QUEUE)
                ->where($pendingCondition)
                // Unreserved rows first: newly queued work shouldn't wait behind rows whose job died
                ->orderBy(['reserved' => SORT_ASC, 'id' => SORT_ASC])
                ->scalar();

            if ($pendingId) {
                // Queue workers stop a job once it passes its TTR, so the row is free again after that
                $ttr ??= Craft::$app->getQueue()->ttr;

                // Claim the row only if it's still pending. The job that owns a stale row can renew it
                // without this mutex, and if it did, the row is still its own. Unreserved rows were picked
                // first, so there's nothing else here for this job to take.
                $claimed = Db::update(Table::CATALOG_PRICING_QUEUE, [
                    'reserved' => true,
                    // UTC, so adding seconds across a daylight saving change doesn't shorten the reservation
                    'reservedUntil' => Db::prepareDateForDb(DateTimeHelper::currentUTCDateTime()->modify(sprintf('+%d seconds', $ttr))),
                ], ['and', ['id' => (int)$pendingId], $pendingCondition]);

                if ($claimed) {
                    $record = CatalogPricingQueueRecord::findOne((int)$pendingId);
                }
            }

            if ($record) {
                $this->_reservation = ['id' => $record->id, 'ttr' => $ttr];

                $hasStaleRows = (new Query())
                    ->from(Table::CATALOG_PRICING_QUEUE)
                    ->where($this->_staleCatalogPricingQueueRowCondition())
                    ->exists();
            }
        } finally {
            $mutex->release('catalogpricingqueue');
        }

        // Stale rows have no job of their own, so chain one job at a time through them. Push after releasing
        // the mutex, so the new job can't start and give up while this one still holds it. If the push fails,
        // the rows stay stale and the next catalog pricing job picks up the chain.
        if ($hasStaleRows) {
            try {
                QueueHelper::push(Craft::createObject(CatalogPricingJob::class));
            } catch (\Throwable $e) {
                // The caller never gets the row, so release it here rather than leave it reserved until it goes stale
                $this->releaseCatalogPricingQueueRowById($record->id);
                throw $e;
            }
        }

        return $record;
    }

    /**
     * Returns the condition for rows whose job died without releasing them.
     *
     * Rows reserved before `reservedUntil` existed fall back to the queue’s `ttr`. Reserving a row saved it,
     * and merges only touch unreserved rows, so their `dateUpdated` is when they were reserved.
     *
     * @see https://github.com/craftcms/commerce/issues/4505
     */
    private function _staleCatalogPricingQueueRowCondition(): array
    {
        $now = DateTimeHelper::currentUTCDateTime();
        $legacyCutoff = (clone $now)->modify(sprintf('-%d seconds', Craft::$app->getQueue()->ttr * 2));

        return [
            'and',
            ['reserved' => true],
            [
                'or',
                ['<', 'reservedUntil', Db::prepareDateForDb($now)],
                ['and', ['reservedUntil' => null], ['<', 'dateUpdated', Db::prepareDateForDb($legacyCutoff)]],
            ],
        ];
    }

    /**
     * @param int $id
     * @return void
     * @throws Exception
     * @since 5.7.0
     */
    public function releaseCatalogPricingQueueRowById(int $id): void
    {
        $this->_forgetReservation($id);
        $record = CatalogPricingQueueRecord::findOne($id);
        if ($record) {
            $record->reserved = false;
            $record->reservedUntil = null;
            $record->save(false);
        }
    }

    /**
     * @param int $id
     * @return void
     * @since 5.7.0
     */
    public function deleteCatalogPricingQueueRowById(int $id): void
    {
        $this->_forgetReservation($id);
        CatalogPricingQueueRecord::deleteAll(['id' => $id]);
    }

    private function _forgetReservation(int $id): void
    {
        if ($this->_reservation && $this->_reservation['id'] === $id) {
            $this->_reservation = null;
        }
    }

    /**
     * Queues catalog pricing regeneration IDs by row type, merging into any existing unreserved row
     * for the same store and type.
     *
     * @param int|null $storeId
     * @param string $type
     * @param array|null $ids
     * @return void
     * @throws Exception
     * @throws \RuntimeException if the queue mutex cannot be acquired
     */
    private function _queueCatalogPricingIds(?int $storeId, string $type, ?array $ids): void
    {
        $mutex = Craft::$app->getMutex();

        if (!$mutex->acquire('catalogpricingqueue', 2)) {
            throw new \RuntimeException('Unable to acquire the catalog pricing queue mutex.');
        }

        try {
            // Merge into an existing unreserved row for the same store and type.
            // _mergeIdSets keeps null when either side is null (broader scope wins).
            /** @var CatalogPricingQueueRecord|null $pendingRecord */
            $pendingRecord = CatalogPricingQueueRecord::findOne([
                'storeId' => $storeId,
                'type' => $type,
                'reserved' => false,
            ]);

            if ($pendingRecord) {
                // Merge IDs, preserving null to represent the broader "all IDs" scope.
                $pendingIds = $pendingRecord->getIds();
                $ids = ($pendingIds === null || $ids === null)
                    ? null
                    : $this->_normalizeIds(array_merge($pendingIds, $ids));

                $pendingRecord->setIds($ids);
                $pendingRecord->save(false);

                return;
            }

            $record = new CatalogPricingQueueRecord();
            $record->storeId = $storeId;
            $record->type = $type;
            $record->setIds($ids);
            $record->reserved = false;
            $record->save(false);
        } finally {
            $mutex->release('catalogpricingqueue');
        }
    }

    /**
     * @param array|null $ids
     * @return array|null
     * @since 5.7.0
     */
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
     * Creates query for catalog pricing.
     *
     * @param int|null $userId
     * @param int|string|null $storeId
     * @param bool|null $isPromotionalPrice
     * @param bool $allPrices
     * @param CatalogPricingCondition|null $condition
     * @return Query
     * @throws InvalidConfigException
     * @throws DeprecationException
     * @deprecated in 5.1.0. Use `createCatalogPricesQuery()` instead.
     */
    public function createCatalogPricingQuery(?int $userId = null, int|string|null $storeId = null, ?bool $isPromotionalPrice = null, bool $allPrices = false, ?CatalogPricingCondition $condition = null): Query
    {
        Craft::$app->getDeprecator()->log(__METHOD__, 'CatalogPricing `' . __METHOD__ . '()` method has been deprecated. Use `createCatalogPricesQuery()` instead.');
        $query = (new Query())
            ->select([new Expression('MIN(price) as price')])
            ->from([Table::CATALOG_PRICING . ' cp']);

        // Use condition builder to tweak the query for reusability
        $condition ??= Craft::$app->getConditions()->createCondition([
            'class' => CatalogPricingCondition::class,
            'allPrices' => $allPrices,
        ]);

        if ($userId) {
            $condition->addConditionRule(Craft::$app->getConditions()->createConditionRule([
                'class' => CatalogPricingCustomerConditionRule::class,
                'customerId' => $userId,
            ]));
        }

        $condition->modifyQuery($query);

        $query
            ->andWhere(['or', ['dateFrom' => null], ['<=', 'dateFrom', Db::prepareDateForDb(new DateTime())]])
            ->andWhere(['or', ['dateTo' => null], ['>=', 'dateTo', Db::prepareDateForDb(new DateTime())]])
            ->orderBy(['purchasableId' => SORT_ASC, 'price' => SORT_ASC]);

        // If we're not getting all prices, we need to group by purchasableId and storeId
        if (!$allPrices) {
            $query->groupBy(['purchasableId', 'storeId']);
        }

        if ($storeId) {
            $query->andWhere(['storeId' => $storeId]);
        }

        if ($isPromotionalPrice !== null) {
            $query->andWhere(['isPromotionalPrice' => $isPromotionalPrice]);
        }

        return $query;
    }

    /**
     * Returns rows of purchasable prices.
     *
     * @param int|null $userId
     * @param int|string|null $storeId
     * @param bool $allPrices
     * @param CatalogPricingCondition|null $condition
     * @return Query
     * @throws InvalidConfigException
     * @since 5.1.0
     */
    public function createCatalogPricesQuery(?int $userId = null, int|string|null $storeId = null, bool $allPrices = false, ?CatalogPricingCondition $condition = null): Query
    {
        $query = (new Query())
            ->select([
                new Expression('MIN(CASE WHEN [[isPromotionalPrice]] = FALSE THEN [[price]] END) AS [[price]]'),
                new Expression('MIN(CASE WHEN [[isPromotionalPrice]] = TRUE THEN [[price]] END) AS [[promotionalPrice]]'),
                new Expression('MIN([[price]]) AS [[salePrice]]'),
            ])
            ->from([Table::CATALOG_PRICING . ' cp']);

        // Use condition builder to tweak the query for reusability
        $condition ??= Craft::$app->getConditions()->createCondition([
            'class' => CatalogPricingCondition::class,
            'allPrices' => $allPrices,
        ]);

        if ($userId) {
            $condition->addConditionRule(Craft::$app->getConditions()->createConditionRule([
                'class' => CatalogPricingCustomerConditionRule::class,
                'customerId' => $userId,
            ]));
        }

        $condition->modifyQuery($query);

        $query
            ->andWhere(['or', ['dateFrom' => null], ['<=', 'dateFrom', Db::prepareDateForDb(new DateTime())]])
            ->andWhere(['or', ['dateTo' => null], ['>=', 'dateTo', Db::prepareDateForDb(new DateTime())]]);

        // If we're not getting all prices, we need to group by purchasableId and storeId
        if (!$allPrices) {
            $query->groupBy(['purchasableId', 'storeId']);
        }

        if ($storeId) {
            $query->andWhere(['storeId' => $storeId]);
        }

        return $query;
    }
}

<?php

declare(strict_types=1);

namespace CraftCms\Commerce\CatalogPricing\Jobs;

use CraftCms\Cms\Queue\Job;
use CraftCms\Commerce\CatalogPricing\CatalogPricing;
use CraftCms\Commerce\CatalogPricing\CatalogPricingRules;
use CraftCms\Commerce\CatalogPricing\Models\CatalogPricingQueue as CatalogPricingQueueRecord;
use Illuminate\Support\Facades\Log;

class CatalogPricingJob extends Job
{
    public int $tries = 3;

    public function __construct(
        public readonly ?array $purchasableIds = null,
        public readonly ?array $catalogPricingRuleIds = null,
        public readonly ?int $storeId = null,
    ) {
        parent::__construct();
    }

    public function handle(): void
    {
        $catalogPricingService = app(CatalogPricing::class);
        $isConsolidatedJob = $this->storeId === null && $this->purchasableIds === null && $this->catalogPricingRuleIds === null;

        if (!$isConsolidatedJob) {
            $this->process($this->storeId, $this->purchasableIds, $this->catalogPricingRuleIds, null);
            return;
        }

        // New method of processing catalog pricing via queue table: reserve a pending row and process based on its type and IDs
        $reservedRecord = $catalogPricingService->reserveCatalogPricingQueueRow($this->timeout);

        if ($reservedRecord) {
            $purchasableIds = null;
            $catalogPricingRuleIds = null;

            if ($reservedRecord->type === CatalogPricingQueueRecord::TYPE_PURCHASABLE) {
                // Specific purchasable IDs: regenerate against all applicable rules
                $purchasableIds = $reservedRecord->ids;
            } elseif ($reservedRecord->type === CatalogPricingQueueRecord::TYPE_RULE) {
                $catalogPricingRuleIds = $reservedRecord->ids;
            } else {
                $catalogPricingService->releaseCatalogPricingQueueRowById($reservedRecord->id);
                throw new \UnexpectedValueException("Unrecognized catalog pricing queue row type: {$reservedRecord->type}");
            }

            $this->process($reservedRecord->storeId, $purchasableIds, $catalogPricingRuleIds, $reservedRecord->id);
        }

        // Rows queued while this one was processing, left behind when the lock was busy, or whose job died need a job
        // of their own. This only runs after a row succeeds, so a row that keeps failing stops at the retry limit.
        if ($catalogPricingService->hasPendingCatalogPricingQueueRows()) {
            try {
                dispatch(new self());
            } catch (\Throwable $e) {
                Log::error('Unable to re-queue the catalog pricing job: ' . $e->getMessage(), ['exception' => $e]);
            }
        }
    }

    private function process(?int $storeId, ?array $purchasableIds, ?array $catalogPricingRuleIds, ?int $reservedRowId): void
    {
        $catalogPricingService = app(CatalogPricing::class);

        // Anything that fails from here on must release the reserved row, so a later job can process it
        try {
            // Rules may have changed since this worker last loaded them
            app(CatalogPricingRules::class)->clearCaches();
            $catalogPricingRules = null;

            if (!empty($catalogPricingRuleIds)) {
                $catalogPricingRules = app(CatalogPricingRules::class)
                    ->getAllCatalogPricingRules($storeId)
                    ->whereIn('id', $catalogPricingRuleIds)
                    ->all();

                if (empty($catalogPricingRules)) {
                    if ($reservedRowId) {
                        $catalogPricingService->deleteCatalogPricingQueueRowById($reservedRowId);
                    }

                    return;
                }
            }

            $catalogPricingService->generateCatalogPrices($purchasableIds, $catalogPricingRules, queue: $this);

            if ($reservedRowId) {
                $catalogPricingService->deleteCatalogPricingQueueRowById($reservedRowId);
            }
        } catch (\Throwable $e) {
            if ($reservedRowId) {
                $catalogPricingService->releaseCatalogPricingQueueRowById($reservedRowId);
            }

            throw $e;
        }
    }

    /**
     * Widened to public so {@see CatalogPricing::generateCatalogPrices()} can report progress
     * on this job via its duck-typed `$queue` parameter.
     */
    #[\Override]
    public function setProgress(int $progress, ?string $label = null): void
    {
        parent::setProgress($progress, $label);
    }

    #[\Override]
    protected function defaultDescription(): string
    {
        return 'Generating catalog pricing.';
    }
}

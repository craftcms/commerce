<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\queue\jobs;

use craft\commerce\Plugin;
use craft\commerce\records\CatalogPricingQueue as CatalogPricingQueueRecord;
use craft\queue\BaseJob;

class CatalogPricing extends BaseJob
{
    /**
     * @var array|null
     */
    public ?array $purchasableIds = null;

    /**
     * @var array|null
     */
    public ?array $catalogPricingRuleIds = null;

    /**
     * @var int|null
     */
    public ?int $storeId = null;

    /**
     * @var int|null The time to reserve the queue gave this job, set just before it runs
     */
    private ?int $_ttr = null;

    /**
     * Sets the time to reserve the queue gave this job, so its queue row stays reserved for that long.
     *
     * @param int $ttr
     * @internal
     */
    public function setTtr(int $ttr): void
    {
        $this->_ttr = $ttr;
    }

    public function execute($queue): void
    {
        $catalogPricingService = Plugin::getInstance()->getCatalogPricing();
        $isConsolidatedJob = $this->storeId === null && $this->purchasableIds === null && $this->catalogPricingRuleIds === null;
        $catalogPricingRules = null;
        $reservedRecord = null;
        $reservedRowId = null;

        // @TODO: remove these properties and behaviour at next breaking change
        $storeId = $this->storeId;
        $purchasableIds = $this->purchasableIds;
        $catalogPricingRuleIds = $this->catalogPricingRuleIds;

        if ($isConsolidatedJob) {
            // New method of processing catalog pricing via queue table: reserve a row and process based on its type and IDs
            $reservedRecord = $catalogPricingService->reserveCatalogPricingQueueRow($this->_ttr);

            if (!$reservedRecord) {
                return;
            }

            $reservedRowId = $reservedRecord->id;
        }

        // Anything that fails from here on must release the reserved row, so a later job can process it
        try {
            if ($reservedRecord) {
                $storeId = $reservedRecord->storeId;

                if ($reservedRecord->type === CatalogPricingQueueRecord::TYPE_PURCHASABLE) {
                    // Specific purchasable IDs: regenerate against all applicable rules
                    $purchasableIds = $reservedRecord->getIds();
                } elseif ($reservedRecord->type === CatalogPricingQueueRecord::TYPE_RULE) {
                    $catalogPricingRuleIds = $reservedRecord->getIds();
                } else {
                    throw new \UnexpectedValueException("Unrecognized catalog pricing queue row type: {$reservedRecord->type}");
                }
            }

            if (!empty($catalogPricingRuleIds)) {
                $catalogPricingRules = Plugin::getInstance()->getCatalogPricingRules()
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

            $catalogPricingService->generateCatalogPrices($purchasableIds, $catalogPricingRules, queue: $queue);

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

    protected function defaultDescription(): ?string
    {
        return 'Generating catalog pricing.';
    }
}

<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\services;

use Craft;
use craft\commerce\base\Purchasable;
use craft\commerce\base\PurchasableInterface;
use craft\commerce\db\Table;
use craft\commerce\elements\Order;
use craft\commerce\events\SaleEvent;
use craft\commerce\events\SaleMatchEvent;
use craft\commerce\helpers\Currency as CurrencyHelper;
use craft\commerce\models\Sale;
use craft\commerce\models\SaleConversion;
use craft\commerce\Plugin;
use craft\commerce\records\Sale as SaleRecord;
use craft\commerce\records\SaleCategory as SaleCategoryRecord;
use craft\commerce\records\SalePurchasable as SalePurchasableRecord;
use craft\commerce\records\SaleUserGroup as SaleUserGroupRecord;
use craft\db\Query;
use craft\elements\Category;
use craft\elements\Entry;
use craft\errors\SiteNotFoundException;
use craft\helpers\ArrayHelper;
use craft\helpers\DateTimeHelper;
use DateTime;
use yii\base\Component;
use yii\base\Exception;
use yii\base\InvalidConfigException;
use yii\db\StaleObjectException;
use function in_array;

/**
 * Sale service.
 *
 * @property Sale[] $allSales
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 2.0
 */
class Sales extends Component
{
    /**
     * @event SaleMatchEvent The event that is triggered before Commerce attempts to match a sale to a purchasable.
     *
     * The `isValid` event property can be set to `false` to prevent the application of the matched sale.
     *
     * ```php
     * use craft\commerce\events\SaleMatchEvent;
     * use craft\commerce\services\Sales;
     * use craft\commerce\base\PurchasableInterface;
     * use craft\commerce\models\Sale;
     * use yii\base\Event;
     *
     * Event::on(
     *     Sales::class,
     *     Sales::EVENT_BEFORE_MATCH_PURCHASABLE_SALE,
     *     function(SaleMatchEvent $event) {
     *         // @var Sale $sale
     *         $sale = $event->sale;
     *         // @var PurchasableInterface $purchasable
     *         $purchasable = $event->purchasable;
     *         // @var bool $isNew
     *         $isNew = $event->isNew;
     *
     *         // Use custom business logic to exclude purchasable from sale
     *         // with `$event->isValid = false`
     *         // ...
     *     }
     * );
     * ```
     */
    public const EVENT_BEFORE_MATCH_PURCHASABLE_SALE = 'beforeMatchPurchasableSale';

    /**
     * @event SaleEvent The event that is triggered before a sale is saved.
     * @since 2.2
     *
     * ```php
     * use craft\commerce\events\SaleEvent;
     * use craft\commerce\services\Sales;
     * use craft\commerce\models\Sale;
     * use yii\base\Event;
     *
     * Event::on(
     *     Sales::class,
     *     Sales::EVENT_BEFORE_SAVE_SALE,
     *     function(SaleEvent $event) {
     *         // @var Sale $sale
     *         $sale = $event->sale;
     *         // @var bool $isNew
     *         $isNew = $event->isNew;
     *         // ...
     *     }
     * );
     * ```
     */
    public const EVENT_BEFORE_SAVE_SALE = 'beforeSaveSale';

    /**
     * @event SaleEvent The event that is triggered after a sale is saved.
     * @since 2.2
     *
     * ```php
     * use craft\commerce\events\SaleEvent;
     * use craft\commerce\services\Sales;
     * use craft\commerce\models\Sale;
     * use yii\base\Event;
     *
     * Event::on(
     *     Sales::class,
     *     Sales::EVENT_BEFORE_SAVE_SALE,
     *     function(SaleEvent $event) {
     *         // @var Sale $sale
     *         $sale = $event->sale;
     *         // @var bool $isNew
     *         $isNew = $event->isNew;
     *         // ...
     *     }
     * );
     * ```
     */
    public const EVENT_AFTER_SAVE_SALE = 'afterSaveSale';

    /**
     * @event SaleEvent The event that is triggered after a sale is deleted.
     *
     * ```php
     * use craft\commerce\events\SaleEvent;
     * use craft\commerce\services\Sales;
     * use craft\commerce\models\Sale;
     * use yii\base\Event;
     *
     * Event::on(
     *     Sales::class,
     *     Sales::EVENT_AFTER_DELETE_SALE,
     *     function(SaleEvent $event) {
     *         // @var Sale $sale
     *         $sale = $event->sale;
     *
     *         // do something
     *         // ...
     *     }
     * );
     * ```
     */
    public const EVENT_AFTER_DELETE_SALE = 'afterDeleteSale';

    /**
     * @var Sale[]|null
     */
    private ?array $_allSales = null;

    /**
     * @var Sale[]|null
     */
    private ?array $_allActiveSales = null;

    /**
     * @var array
     */
    private array $_purchasableSaleMatch = [];

    /**
     * @return bool
     * @throws InvalidConfigException
     * @throws SiteNotFoundException
     * @since 5.0.0
     */
    public function canUseSales(): bool
    {
        $singleStore = Plugin::getInstance()->getStores()->getAllStores()->count() === 1;
        $noCatalogPricingRules = Plugin::getInstance()->getCatalogPricingRules()->getAllCatalogPricingRules()->isEmpty();
        return $singleStore && $noCatalogPricingRules;
    }

    /**
     * Get a sale by its ID.
     */
    public function getSaleById(int $id): ?Sale
    {
        foreach ($this->getAllSales() as $sale) {
            if ($sale->id == $id) {
                return $sale;
            }
        }

        return null;
    }

    /**
     * Get all sales.
     *
     * @return Sale[]
     */
    public function getAllSales(): array
    {
        if (!isset($this->_allSales)) {
            $sales = (new Query())->select([
                'sales.id',
                'sales.name',
                'sales.description',
                'sales.dateFrom',
                'sales.dateTo',
                'sales.apply',
                'sales.applyAmount',
                'sales.stopProcessing',
                'sales.ignorePrevious',
                'sales.allGroups',
                'sales.allPurchasables',
                'sales.allCategories',
                'sales.sortOrder',
                'sales.categoryRelationshipType',
                'sales.enabled',
                'sales.dateCreated',
                'sales.dateUpdated',
                'sp.purchasableId',
                'spt.categoryId',
                'sug.userGroupId',
            ])
                ->from(Table::SALES . ' sales')
                ->leftJoin(Table::SALE_PURCHASABLES . ' sp', '[[sp.saleId]] = [[sales.id]]')
                ->leftJoin(Table::SALE_CATEGORIES . ' spt', '[[spt.saleId]] = [[sales.id]]')
                ->leftJoin(Table::SALE_USERGROUPS . ' sug', '[[sug.saleId]] = [[sales.id]]')
                ->orderBy(['sales.sortOrder' => 'ASC'])
                ->all();

            $allSalesById = [];
            $purchasables = [];
            $categories = [];
            $groups = [];

            foreach ($sales as $sale) {
                $id = $sale['id'];
                if ($sale['purchasableId']) {
                    $purchasables[$id][] = $sale['purchasableId'];
                }

                if ($sale['categoryId']) {
                    $categories[$id][] = $sale['categoryId'];
                }

                if ($sale['userGroupId']) {
                    $groups[$id][] = $sale['userGroupId'];
                }

                unset($sale['purchasableId'], $sale['userGroupId'], $sale['categoryId']);

                if (!isset($allSalesById[$id])) {
                    $allSalesById[$id] = new Sale($sale);
                }
            }

            foreach ($allSalesById as $id => $sale) {
                $sale->setPurchasableIds($purchasables[$id] ?? []);
                $sale->setCategoryIds($categories[$id] ?? []);
                $sale->setUserGroupIds($groups[$id] ?? []);
            }

            $this->_allSales = $allSalesById;
        }

        return $this->_allSales;
    }

    /**
     * Returns the sales that match the purchasable.
     *
     * @param Order|null $order
     * @return Sale[]
     * @throws InvalidConfigException
     */
    public function getSalesForPurchasable(PurchasableInterface $purchasable, Order $order = null): array
    {
        $matchedSales = [];

        foreach ($this->_getAllEnabledSales() as $sale) {
            if ($this->matchPurchasableAndSale($purchasable, $sale, $order)) {
                $matchedSales[] = $sale;

                if ($sale->stopProcessing) {
                    break;
                }
            }
        }

        return $matchedSales;
    }

    /**
     * @param PurchasableInterface $purchasable
     * @return array
     */
    public function getSalesRelatedToPurchasable(PurchasableInterface $purchasable): array
    {
        /** @var Purchasable $purchasable */
        $sales = [];
        $id = $purchasable->getId();

        if ($id) {
            foreach ($this->getAllSales() as $sale) {
                // Get related by product specifically
                $purchasableIds = $sale->getPurchasableIds();

                // Get related via category
                $relatedTo = [$sale->categoryRelationshipType => $purchasable->getPromotionRelationSource()];
                $saleCategories = $sale->getCategoryIds();

                $relatedCategories = Category::find()
                    ->id($saleCategories)
                    ->relatedTo($relatedTo)
                    ->siteId($purchasable->siteId)
                    ->ids();
                $relatedEntries = Entry::find()
                    ->id($saleCategories)
                    ->relatedTo($relatedTo)
                    ->siteId($purchasable->siteId)
                    ->ids();
                $relatedCategoriesOrEntries = array_merge($relatedCategories, $relatedEntries);

                if (in_array($id, $purchasableIds, false) || !empty($relatedCategoriesOrEntries)) {
                    $sales[] = $sale;
                }
            }
        }

        return $sales;
    }

    /**
     * Returns the salePrice of the purchasable based on all the sales.
     *
     * @param Order|null $order
     */
    public function getSalePriceForPurchasable(PurchasableInterface $purchasable, Order $order = null): float
    {
        $sales = $this->getSalesForPurchasable($purchasable, $order);

        return $this->_getSalePriceFromSales($purchasable->getPrice(), $sales);
    }

    /**
     * Returns the price after applying the matched sales, in order, to the original price.
     *
     * @param Sale[] $sales
     */
    private function _getSalePriceFromSales(float $originalPrice, array $sales): float
    {
        $takeOffAmount = 0;
        $newPrice = null;

        /** @var Sale $sale */
        foreach ($sales as $sale) {
            switch ($sale->apply) {
                case SaleRecord::APPLY_BY_PERCENT:
                    // applyAmount is stored as a negative already
                    $takeOffAmount += ($sale->applyAmount * $originalPrice);
                    if ($sale->ignorePrevious) {
                        $newPrice = $originalPrice + ($sale->applyAmount * $originalPrice);
                    }
                    break;
                case SaleRecord::APPLY_TO_PERCENT:
                    // applyAmount needs to be reversed since it is stored as negative
                    $newPrice = (-$sale->applyAmount * $originalPrice);
                    break;
                case SaleRecord::APPLY_BY_FLAT:
                    // applyAmount is stored as a negative already
                    $takeOffAmount += $sale->applyAmount;
                    if ($sale->ignorePrevious) {
                        // applyAmount is always negative so add the negative amount to the original price for the new price.
                        $newPrice = $originalPrice + $sale->applyAmount;
                    }
                    break;
                case SaleRecord::APPLY_TO_FLAT:
                    // applyAmount needs to be reversed since it is stored as negative
                    $newPrice = -$sale->applyAmount;
                    break;
            }

            // If the stop processing flag is true, it must been the last
            // since the sales for this purchasable would have returned it last.
            if ($sale->stopProcessing) {
                break;
            }
        }

        $salePrice = ($originalPrice + $takeOffAmount);

        // A newPrice has been set so use it.
        if ($newPrice !== null) {
            $salePrice = $newPrice;
        }

        if ($salePrice < 0) {
            $salePrice = 0;
        }

        return CurrencyHelper::round($salePrice);
    }

    /**
     * Match a product and a sale and return the result.
     *
     * @param Order|null $order
     * @throws InvalidConfigException
     */
    public function matchPurchasableAndSale(PurchasableInterface $purchasable, Sale $sale, Order $order = null): bool
    {
        /** @var Purchasable $purchasable */
        $purchasableId = $purchasable->id;
        $saleId = $sale->id;

        if (!isset($this->_purchasableSaleMatch[$purchasableId])) {
            $this->_purchasableSaleMatch[$purchasableId] = [];
        }

        if (!isset($this->_purchasableSaleMatch[$purchasableId][$saleId])) {
            $this->_purchasableSaleMatch[$purchasableId][$saleId] = null;
        }

        // Only use memoized data if we are matching outside of the context of an order
        if (!$order && $this->_purchasableSaleMatch[$purchasableId][$saleId] !== null) {
            return $this->_purchasableSaleMatch[$purchasableId][$saleId];
        }

        // default response is no match
        $this->_purchasableSaleMatch[$purchasableId][$saleId] = false;

        // can't match something not promotable
        if (!$purchasable->getIsPromotable()) {
            return false;
        }

        // Purchasable ID match
        if (!$sale->allPurchasables && !in_array($purchasable->getId(), $sale->getPurchasableIds(), false)) {
            return false;
        }

        $date = new DateTime();

        if ($order) {
            // Date we care about in the context of an order is the date the order was placed.
            // If the order is still a cart, use the current date time.
            $date = $order->isCompleted ? $order->dateOrdered : $date;
        }

        if ($sale->dateFrom && $sale->dateFrom >= $date) {
            return false;
        }

        if ($sale->dateTo && $sale->dateTo <= $date) {
            return false;
        }

        if ($order) {
            $user = $order->getCustomer();

            // Guests can set any user as the order’s customer, so only use their groups when they’re logged in
            if ($user && !Plugin::getInstance()->getCustomers()->isCurrentRequestForCustomer($user->id)) {
                $user = null;
            }

            if (!$sale->allGroups) {
                // User group condition means we have to have a real user
                if (null === $user) {
                    return false;
                }
                // User groups of the order's user
                $userGroups = ArrayHelper::getColumn($user->getGroups(), 'id');
                if (!$userGroups || !array_intersect($userGroups, $sale->getUserGroupIds())) {
                    return false;
                }
            }
        }

        // Are we dealing with the current session outside of any cart/order context
        if (!$order && !$sale->allGroups) {
            // User groups of the currently logged in user
            $userGroups = null;
            if ($currentUser = Craft::$app->getUser()->getIdentity()) {
                $userGroups = ArrayHelper::getColumn($currentUser->getGroups(), 'id');
            }

            if (!$userGroups || !array_intersect($userGroups, $sale->getUserGroupIds())) {
                return false;
            }
        }

        // Category match
        if (!$sale->allCategories) {
            $relatedTo = [$sale->categoryRelationshipType => $purchasable->getPromotionRelationSource()];
            $saleCategories = $sale->getCategoryIds();
            $relatedCategories = Category::find()
                ->id($saleCategories)
                ->relatedTo($relatedTo)
                ->siteId($purchasable->siteId)
                ->ids();
            $relatedEntries = Entry::find()
                ->id($saleCategories)
                ->relatedTo($relatedTo)
                ->siteId($purchasable->siteId)
                ->ids();
            $relatedCategoriesOrEntries = array_merge($relatedCategories, $relatedEntries);
            if (empty($relatedCategoriesOrEntries)) {
                return false;
            }
        }

        $saleMatchEvent = new SaleMatchEvent(compact('sale', 'purchasable'));

        // Raising the 'beforeMatchPurchasableSale' event
        if ($this->hasEventHandlers(self::EVENT_BEFORE_MATCH_PURCHASABLE_SALE)) {
            $this->trigger(self::EVENT_BEFORE_MATCH_PURCHASABLE_SALE, $saleMatchEvent);
        }

        // If an order has been supplied we do not want to memoize the match
        if ($order) {
            unset($this->_purchasableSaleMatch[$purchasableId][$saleId]);
            return $saleMatchEvent->isValid;
        }

        $this->_purchasableSaleMatch[$purchasableId][$saleId] = $saleMatchEvent->isValid;
        return $this->_purchasableSaleMatch[$purchasableId][$saleId];
    }

    /**
     * Save a Sale.
     *
     * @param bool $runValidation should we validate this before saving.
     * @throws Exception
     * @throws \Exception
     */
    public function saveSale(Sale $model, bool $runValidation = true): bool
    {
        $isNewSale = !$model->id;

        if ($isNewSale) {
            $record = new SaleRecord();
        } else {
            $record = SaleRecord::findOne($model->id);

            if (!$record) {
                throw new Exception(Craft::t('commerce', 'No sale exists with the ID “{id}”',
                    ['id' => $model->id]));
            }
        }

        if ($runValidation && !$model->validate()) {
            Craft::info('Sale not saved due to validation error.', __METHOD__);

            return false;
        }

        $fields = [
            'name',
            'description',
            'dateFrom',
            'dateTo',
            'apply',
            'applyAmount',
            'stopProcessing',
            'ignorePrevious',
            'categoryRelationshipType',
            'enabled',
        ];
        foreach ($fields as $field) {
            $record->$field = $model->$field;
        }

        if ($record->allGroups = $model->allGroups) {
            $model->setUserGroupIds([]);
        }
        if ($record->allCategories = $model->allCategories) {
            $model->setCategoryIds([]);
        }
        if ($record->allPurchasables = $model->allPurchasables) {
            $model->setPurchasableIds([]);
        }

        // Make sure `dateCreated` and `dateUpdated` are set on the model
        if (!$isNewSale) {
            $model->dateCreated = DateTimeHelper::toDateTime($record->dateCreated);
            $model->dateUpdated = DateTimeHelper::toDateTime($record->dateUpdated);
        }

        // Fire an 'beforeSaveSection' event
        if ($this->hasEventHandlers(self::EVENT_BEFORE_SAVE_SALE)) {
            $this->trigger(self::EVENT_BEFORE_SAVE_SALE, new SaleEvent([
                'sale' => $model,
                'isNew' => $isNewSale,
            ]));
        }

        $db = Craft::$app->getDb();
        $transaction = $db->beginTransaction();

        try {
            $record->save(false);
            $model->id = $record->id;

            // Update datetime attributes
            $model->dateCreated = DateTimeHelper::toDateTime($record->dateCreated);
            $model->dateUpdated = DateTimeHelper::toDateTime($record->dateUpdated);

            SaleUserGroupRecord::deleteAll(['saleId' => $model->id]);
            SalePurchasableRecord::deleteAll(['saleId' => $model->id]);
            SaleCategoryRecord::deleteAll(['saleId' => $model->id]);

            foreach ($model->getUserGroupIds() as $groupId) {
                $relation = new SaleUserGroupRecord();
                $relation->userGroupId = $groupId;
                $relation->saleId = $model->id;
                $relation->save();
            }

            foreach ($model->getCategoryIds() as $categoryId) {
                $relation = new SaleCategoryRecord();
                $relation->categoryId = $categoryId;
                $relation->saleId = $model->id;
                $relation->save();
            }

            foreach ($model->getPurchasableIds() as $purchasableId) {
                $relation = new SalePurchasableRecord();
                $relation->purchasableId = $purchasableId;
                $purchasable = Craft::$app->getElements()->getElementById($purchasableId, null, null, ['trashed' => null]);
                $relation->purchasableType = $purchasable::class;
                $relation->saleId = $model->id;
                $relation->save();

                Craft::$app->getElements()->invalidateCachesForElement($purchasable);
            }

            $transaction->commit();

            $this->_clearCaches();

            // Fire an 'beforeSaveSection' event
            if ($this->hasEventHandlers(self::EVENT_AFTER_SAVE_SALE)) {
                $this->trigger(self::EVENT_AFTER_SAVE_SALE, new SaleEvent([
                    'sale' => $model,
                    'isNew' => $isNewSale,
                ]));
            }

            return true;
        } catch (\Exception $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /**
     * Reorder Sales based on a list of ids.
     *
     * @param int[] $ids
     * @return bool
     * @throws \yii\db\Exception
     */
    public function reorderSales(array $ids): bool
    {
        foreach ($ids as $sortOrder => $id) {
            Craft::$app->getDb()->createCommand()
                ->update(Table::SALES, ['sortOrder' => $sortOrder + 1], ['id' => $id])
                ->execute();
        }

        $this->_clearCaches();

        return true;
    }

    /**
     * Delete a sale by its id.
     *
     * @param int $id
     * @return bool
     * @throws StaleObjectException
     */
    public function deleteSaleById(int $id): bool
    {
        $saleRecord = SaleRecord::findOne($id);

        if (!$saleRecord) {
            return false;
        }

        $sale = $this->getSaleById($saleRecord->id);

        $this->_clearCaches();
        $result = (bool)$saleRecord->delete();

        //Raise the afterDeleteSale event
        if ($result && $this->hasEventHandlers(self::EVENT_AFTER_DELETE_SALE)) {
            $this->trigger(self::EVENT_AFTER_DELETE_SALE, new SaleEvent([
                'sale' => $sale,
                'isNew' => false,
            ]));
        }


        return $result;
    }

    /**
     * Returns the catalog pricing rules that would replace each sale, without saving them.
     *
     * @return SaleConversion[]
     * @since 5.8.0
     */
    public function getCatalogPricingRuleConversions(): array
    {
        $storeId = Plugin::getInstance()->getStores()->getPrimaryStore()->id;

        return array_values(array_map(fn(Sale $sale) => SaleConversion::create($sale, $storeId), $this->getAllSales()));
    }

    /**
     * Returns the prices that would change if the sales were replaced by the converted catalog pricing rules.
     *
     * Prices are compared right now, for guests and for each user group, on the primary site. Each row has the
     * purchasable’s `purchasableId` and `sku`, the `customer` it applies to, the current `salePrice`, the `rulePrice`
     * it would have, the `saleIds` that apply to it, and the `reason` they differ.
     *
     * @param SaleConversion[] $conversions
     * @return array[]
     * @since 5.8.0
     */
    public function getConversionPriceDifferences(array $conversions): array
    {
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $storeId = Plugin::getInstance()->getStores()->getPrimaryStore()->id;
        $now = new DateTime();

        // Guests, each user group, and each combination of groups a user belongs to, as group sales stack for them
        $groupNames = [];
        foreach (Craft::$app->getUserGroups()->getAllGroups() as $group) {
            $groupNames[$group->id] = $group->name;
        }
        $customers = [[[], Craft::t('commerce', 'Guests')]];
        foreach ($groupNames as $groupId => $name) {
            $customers[] = [[$groupId], $name];
        }
        $groupIdsByUser = [];
        $memberships = (new Query())
            ->select(['userId', 'groupId'])
            ->from(\craft\db\Table::USERGROUPS_USERS)
            ->orderBy(['groupId' => SORT_ASC]);
        foreach ($memberships->each(10000) as $membership) {
            $groupIdsByUser[$membership['userId']][] = (int)$membership['groupId'];
        }
        $combinations = [];
        foreach ($groupIdsByUser as $groupIds) {
            if (count($groupIds) > 1) {
                $combinations[implode(',', $groupIds)] = $groupIds;
            }
        }
        foreach ($combinations as $groupIds) {
            $customers[] = [$groupIds, implode(' + ', array_map(fn($id) => $groupNames[$id] ?? $id, $groupIds))];
        }

        // Elements related to each sale’s categories or entries, in either direction and in any site. A purchasable
        // related to none of them can’t match the sale, so its two category queries per purchasable can be skipped.
        $relatedIdsBySale = [];
        $categoryIds = [];
        foreach ($this->_getAllEnabledSales() as $sale) {
            if (!$sale->allCategories) {
                array_push($categoryIds, ...$sale->getCategoryIds());
            }
        }
        if ($categoryIds) {
            $relatedIds = [];
            $relations = (new Query())
                ->select(['sourceId', 'targetId'])
                ->from(\craft\db\Table::RELATIONS)
                ->where(['or', ['sourceId' => $categoryIds], ['targetId' => $categoryIds]])
                ->all();
            foreach ($relations as $relation) {
                $relatedIds[$relation['sourceId']][$relation['targetId']] = true;
                $relatedIds[$relation['targetId']][$relation['sourceId']] = true;
            }
            foreach ($this->_getAllEnabledSales() as $sale) {
                if (!$sale->allCategories) {
                    $relatedIdsBySale[$sale->id] = array_replace([], ...array_map(fn($id) => $relatedIds[$id] ?? [], $sale->getCategoryIds()));
                }
            }
        }

        // Purchasables any rule matches, plus those with base promotional prices, which sales ignore but rules don’t
        $purchasableIds = [];
        foreach ($conversions as $conversion) {
            foreach ($conversion->rules as $rule) {
                $ruleIds = $rule->getPurchasableIds();
                if ($ruleIds === null) {
                    $purchasableIds = null;
                    break 2;
                }
                array_push($purchasableIds, ...$ruleIds);
            }
        }

        if ($purchasableIds === null) {
            $purchasableIds = (new Query())->select(['id'])->from(Table::PURCHASABLES)->column();
        } else {
            array_push($purchasableIds, ...(new Query())
                ->select(['purchasableId'])
                ->from(Table::PURCHASABLES_STORES)
                ->where(['storeId' => $storeId])
                ->andWhere(['not', ['basePromotionalPrice' => null]])
                ->column());
        }

        $typesById = (new Query())
            ->select(['type'])
            ->from(\craft\db\Table::ELEMENTS)
            ->where(['id' => array_unique($purchasableIds), 'dateDeleted' => null])
            ->indexBy('id')
            ->column();

        $differences = [];
        foreach (array_unique($typesById) as $type) {
            $ids = array_keys(array_filter($typesById, fn($t) => $t === $type));
            foreach (array_chunk($ids, 100) as $idsChunk) {
                /** @var Purchasable $purchasable */
                foreach ($type::find()->id($idsChunk)->siteId($siteId)->status(null)->all() as $purchasable) {
                    array_push($differences, ...$this->_getConversionPriceDifferences($purchasable, $conversions, $customers, $now, $relatedIdsBySale));
                }
            }
        }

        // Matching for the comparison memoized results for copies of the sales
        $this->_clearCaches();

        return $differences;
    }

    /**
     * Replaces sales with the catalog pricing rules from their conversions, deletes the sales, and queues the catalog
     * prices to be regenerated.
     *
     * @param SaleConversion[] $conversions
     * @throws \Throwable if a rule can’t be saved, in which case nothing changes
     * @since 5.8.0
     */
    public function convertToCatalogPricingRules(array $conversions): void
    {
        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            foreach ($conversions as $conversion) {
                foreach ($conversion->rules as $rule) {
                    if (!Plugin::getInstance()->getCatalogPricingRules()->saveCatalogPricingRule($rule, generatePrices: false)) {
                        throw new Exception(sprintf('Couldn’t save the catalog pricing rule for sale #%s: %s', $conversion->sale->id, implode(' ', $rule->getErrorSummary(true))));
                    }
                }

                $this->deleteSaleById($conversion->sale->id);
            }

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        // Base prices are used once the sales are gone, so regenerate every price rather than just the new rules’
        Plugin::getInstance()->getCatalogPricing()->createCatalogPricingJob([
            'storeId' => Plugin::getInstance()->getStores()->getPrimaryStore()->id,
        ]);
    }

    /**
     * @param SaleConversion[] $conversions
     * @param array $customers `[userGroupIds, label]` pairs
     * @param array $relatedIdsBySale IDs of the elements related to each sale’s categories, as keys
     * @return array[]
     */
    private function _getConversionPriceDifferences(Purchasable $purchasable, array $conversions, array $customers, DateTime $now, array $relatedIdsBySale): array
    {
        $relationSourceIds = array_flip((array)$purchasable->getPromotionRelationSource());

        // Sales that match the purchasable for any customer, in order. Copies are matched so group checks are skipped.
        $matchedSales = [];
        foreach ($this->_getAllEnabledSales() as $sale) {
            if (!$sale->allCategories && !array_intersect_key($relatedIdsBySale[$sale->id] ?? [], $relationSourceIds)) {
                continue;
            }

            $anyGroupSale = clone $sale;
            $anyGroupSale->allGroups = true;
            if ($this->matchPurchasableAndSale($purchasable, $anyGroupSale)) {
                $matchedSales[] = $sale;
            }
        }

        $appliesTo = fn(Sale $sale, array $groupIds) => $sale->allGroups || array_intersect($groupIds, $sale->getUserGroupIds());
        $basePrice = (float)$purchasable->basePrice;
        $differences = [];

        foreach ($customers as [$groupIds, $label]) {
            $appliedSales = [];
            foreach ($matchedSales as $sale) {
                if ($appliesTo($sale, $groupIds)) {
                    $appliedSales[] = $sale;
                    if ($sale->stopProcessing) {
                        break;
                    }
                }
            }
            // Purchasables ignore a sale price above the base price
            $salePrice = $appliedSales ? min($this->_getSalePriceFromSales($basePrice, $appliedSales), $basePrice) : $basePrice;

            $rulePrices = [$basePrice];
            if ($purchasable->basePromotionalPrice !== null) {
                $rulePrices[] = (float)$purchasable->basePromotionalPrice;
            }
            foreach ($conversions as $conversion) {
                if (!$appliesTo($conversion->sale, $groupIds)) {
                    continue;
                }
                foreach ($conversion->rules as $rule) {
                    $ruleIds = $rule->getPurchasableIds();
                    if (
                        !$rule->enabled ||
                        ($rule->dateFrom && $rule->dateFrom > $now) ||
                        ($rule->dateTo && $rule->dateTo < $now) ||
                        ($ruleIds !== null && !in_array($purchasable->id, $ruleIds, false))
                    ) {
                        continue;
                    }
                    $rulePrices[] = $rule->getRulePriceFromPrice($basePrice);
                }
            }
            // Sale prices are rounded to the store currency, so compare rule prices at the same precision
            $rulePrice = CurrencyHelper::round(min($rulePrices));

            if ($salePrice == $rulePrice) {
                continue;
            }

            if ($purchasable->basePromotionalPrice !== null && $purchasable->basePromotionalPrice < $salePrice) {
                $reason = Craft::t('commerce', 'The base promotional price applies, which sales ignore.');
            } elseif (count($appliedSales) > 1) {
                $reason = Craft::t('commerce', 'Several sales apply, and rules don’t combine.');
            } elseif ($appliedSales && end($appliedSales)->stopProcessing) {
                $reason = Craft::t('commerce', 'A sale stops processing later sales, and rules can’t.');
            } else {
                $reason = Craft::t('commerce', 'The sale and its rules match different purchasables.');
            }

            $differences[] = [
                'purchasableId' => $purchasable->id,
                'sku' => $purchasable->getSku(),
                'customer' => $label,
                'salePrice' => $salePrice,
                'rulePrice' => $rulePrice,
                'saleIds' => array_map(fn(Sale $sale) => $sale->id, $appliedSales),
                'reason' => $reason,
            ];
        }

        return $differences;
    }

    /**
     * Get all enabled sales.
     *
     * @return array
     */
    private function _getAllEnabledSales(): array
    {
        if (!isset($this->_allActiveSales)) {
            $sales = $this->getAllSales();
            $activeSales = [];
            foreach ($sales as $sale) {
                if ($sale->enabled) {
                    $activeSales[] = $sale;
                }
            }

            $this->_allActiveSales = $activeSales;
        }

        return $this->_allActiveSales;
    }

    /**
     * Clear memoization caches
     *
     * @since 3.1.4
     */
    private function _clearCaches(): void
    {
        $this->_allActiveSales = null;
        $this->_allSales = null;
        $this->_purchasableSaleMatch = [];
    }
}

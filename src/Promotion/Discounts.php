<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Promotion;

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Commerce\Database\Table;
use CraftCms\Commerce\Formula\Formulas;
use CraftCms\Commerce\Order\Adjuster\Discount as DiscountAdjuster;
use CraftCms\Commerce\Order\Data\OrderNotice;
use CraftCms\Commerce\Order\Elements\Order;
use CraftCms\Commerce\Order\Enums\OrderNoticeType;
use CraftCms\Commerce\Order\LineItem\Data\LineItem;
use CraftCms\Commerce\Order\LineItem\Enums\LineItemType;
use CraftCms\Commerce\Promotion\Data\Coupon;
use CraftCms\Commerce\Promotion\Data\Discount;
use CraftCms\Commerce\Promotion\Events\DiscountEvent;
use CraftCms\Commerce\Promotion\Events\MatchLineItemEvent;
use CraftCms\Commerce\Promotion\Events\MatchOrderEvent;
use CraftCms\Commerce\Promotion\Models\Coupon as CouponRecord;
use CraftCms\Commerce\Promotion\Models\CustomerDiscountUse;
use CraftCms\Commerce\Promotion\Models\Discount as DiscountRecord;
use CraftCms\Commerce\Promotion\Models\DiscountEntry as DiscountEntryRecord;
use CraftCms\Commerce\Promotion\Models\DiscountPurchasable as DiscountPurchasableRecord;
use CraftCms\Commerce\Promotion\Models\EmailDiscountUse as EmailDiscountUseRecord;
use CraftCms\Commerce\Purchasable\Contracts\PurchasableInterface;
use CraftCms\Commerce\Store\Stores;
use DateTime;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tpetry\QueryExpressions\Function\Aggregate\Count;
use Tpetry\QueryExpressions\Function\Aggregate\Sum;
use Tpetry\QueryExpressions\Function\Conditional\Coalesce;
use Tpetry\QueryExpressions\Function\String\Lower;
use Tpetry\QueryExpressions\Language\Alias;
use Tpetry\QueryExpressions\Value\Number;
use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\t;

#[Scoped]
class Discounts
{
    /** @var array<int, Collection<int, Discount>>|null */
    private ?array $allDiscounts = null;

    /** @var array<string, Discount[]>|null */
    private ?array $activeDiscountsByKey = null;

    /** @var array<string, bool>|null */
    private ?array $matchingLineItemEntryCondition = null;

    public function getDiscountById(int $id, ?int $storeId = null): ?Discount
    {
        $storeId ??= app(Stores::class)->getCurrentStore()->id;

        $rows = $this->query()
            ->where('discounts.id', $id)
            ->where('storeId', $storeId)
            ->get()
            ->all();

        if (!$rows) {
            return null;
        }

        $populated = $this->populateDiscounts($rows);
        return reset($populated) ?: null;
    }

    /**
     * @return Collection<int, Discount>
     */
    public function getAllDiscounts(?int $storeId = null): Collection
    {
        $storeId ??= app(Stores::class)->getCurrentStore()->id;

        if ($this->allDiscounts === null || !isset($this->allDiscounts[$storeId])) {
            $rows = $this->query()->where('storeId', $storeId)->get()->all();

            $this->allDiscounts ??= [];
            $this->allDiscounts[$storeId] = collect($rows ? $this->populateDiscounts($rows) : []);
        }

        return $this->allDiscounts[$storeId];
    }

    /**
     * Get all currently active discounts, pre-filtered for the given order.
     *
     * @return Discount[]
     */
    public function getAllActiveDiscounts(?Order $order = null): array
    {
        $purchasableIds = [];
        if ($order) {
            $purchasableIds = collect($order->getLineItems())->pluck('purchasableId')->unique()->all();
        }

        if ($order && $order->dateOrdered) {
            $date = $order->dateOrdered;
        } else {
            $date = new DateTime();
            $date->setTime((int) $date->format('H'), (int) (round($date->format('i') / 1) * 1));
        }

        $store = $order ? $order->getStore() : app(Stores::class)->getCurrentStore();

        $couponKey = ($order && $order->couponCode) ? $order->couponCode : '*';
        $dateKey = $date->format('c');
        $storeKey = $order ? $order->getStore()->id : '*';
        $purchasablesKey = !empty($purchasableIds) ? md5(serialize($purchasableIds)) : '*';
        $itemSubtotalKey = $order ? $order->getItemSubtotal() : '*';
        $orderTotalQtyKey = $order ? $order->getTotalQty() : '*';
        $orderEmailKey = ($order && $order->getEmail()) ? $order->getEmail() : '*';

        $cacheKeyMd5 = md5(implode(':', [$couponKey, $dateKey, $storeKey, $purchasablesKey, $itemSubtotalKey, $orderTotalQtyKey, $orderEmailKey]));

        if (isset($this->activeDiscountsByKey[$cacheKeyMd5])) {
            return $this->activeDiscountsByKey[$cacheKeyMd5];
        }

        $discountQuery = $this->query()
            ->where('enabled', true)
            ->where('storeId', $store->id)
            ->where(function($q) use ($date) {
                $q->whereNull('dateFrom')->orWhere('dateFrom', '<=', Query::prepareDateForDb($date));
            })
            ->where(function($q) use ($date) {
                $q->whereNull('dateTo')->orWhere('dateTo', '>=', Query::prepareDateForDb($date));
            })
            ->where(function($q) {
                $q->where('totalDiscountUseLimit', 0)
                  ->orWhereColumn('totalDiscountUses', '<', 'totalDiscountUseLimit');
            });

        if ($order) {
            if ($order->getEmail()) {
                $emailUsesSubQuery = DB::table(Table::EMAIL_DISCOUNTUSES . ' as edu')
                    ->select(new Coalesce([new Sum('edu.uses'), new Number(0)]))
                    ->whereColumn('edu.discountId', 'discounts.id')
                    ->where('edu.email', $order->getEmail());

                $discountQuery->where(function($q) use ($emailUsesSubQuery) {
                    $q->where('perEmailLimit', 0)
                      ->orWhere(function($q2) use ($emailUsesSubQuery) {
                          $q2->where('perEmailLimit', '>', 0)
                             ->where('perEmailLimit', '>', $emailUsesSubQuery);
                      });
                });
            } else {
                $discountQuery->where('perEmailLimit', 0);
            }

            $discountQuery->where(function($q) use ($order) {
                $q->where('purchaseTotal', 0)
                  ->orWhere(function($q2) use ($order) {
                      $q2->where('allPurchasables', true)->where('allEntries', true)->where('purchaseTotal', '<=', $order->getItemSubtotal());
                  })
                  ->orWhere('allPurchasables', false)
                  ->orWhere('allEntries', false);
            });

            $discountQuery->where(function($q) use ($order) {
                $q->where(function($q2) {
                    $q2->where('purchaseQty', 0)->where('maxPurchaseQty', 0);
                })
                  ->orWhere(function($q2) use ($order) {
                      $q2->where('allPurchasables', true)->where('allEntries', true)
                         ->where('purchaseQty', '>', 0)->where('maxPurchaseQty', 0)->where('purchaseQty', '<=', $order->getTotalQty());
                  })
                  ->orWhere(function($q2) use ($order) {
                      $q2->where('allPurchasables', true)->where('allEntries', true)
                         ->where('maxPurchaseQty', '>', 0)->where('purchaseQty', 0)->where('maxPurchaseQty', '>=', $order->getTotalQty());
                  })
                  ->orWhere(function($q2) use ($order) {
                      $q2->where('allPurchasables', true)->where('allEntries', true)
                         ->where('maxPurchaseQty', '>', 0)->where('purchaseQty', '>', 0)
                         ->where('purchaseQty', '<=', $order->getTotalQty())->where('maxPurchaseQty', '>=', $order->getTotalQty());
                  })
                  ->orWhere('allPurchasables', false)
                  ->orWhere('allEntries', false);
            });
        }

        if ($order && $order->couponCode) {
            $code = $order->couponCode;
            $discountQuery->where(function($q) use ($code) {
                $q->whereExists(function($sub) use ($code) {
                    $sub->from(Table::COUPONS . ' as coupons')
                        ->whereColumn('coupons.discountId', 'discounts.id')
                        ->where('requireCouponCode', true);
                    $this->whereCouponCode($sub, $code);
                    $sub->where(function($q2) {
                        $q2->whereNull('maxUses')->orWhereColumn('uses', '<', 'maxUses');
                    });
                })->orWhere('requireCouponCode', false);
            });
        } elseif ($order) {
            $discountQuery->where('requireCouponCode', false);
        }

        if ($order && !empty($purchasableIds)) {
            $discountQuery->where(function($q) use ($purchasableIds) {
                $q->where('allPurchasables', true)
                  ->orWhereExists(function($sub) use ($purchasableIds) {
                      $sub->from(Table::DISCOUNT_PURCHASABLES . ' as subdp')
                          ->whereColumn('subdp.discountId', 'discounts.id')
                          ->whereIn('subdp.purchasableId', $purchasableIds);
                  });
            });
        }

        $rows = $discountQuery->get()->all();
        $discounts = $this->populateDiscounts($rows);
        $this->activeDiscountsByKey[$cacheKeyMd5] = $discounts;

        return $discounts;
    }

    public function orderCouponAvailable(Order $order, ?string &$explanation = null): bool
    {
        $discount = $this->getDiscountByCode($order->couponCode, $order->storeId);

        if (!$discount) {
            $explanation = t('Coupon not valid.', category: 'commerce');
            return false;
        }

        if (!$discount->requireCouponCode) {
            $explanation = t('Coupon not valid.', category: 'commerce');
            return false;
        }

        if (!$this->isDiscountCouponCodeValid($order, $discount)) {
            $explanation = t('Coupon not valid.', category: 'commerce');
            return false;
        }

        if ($discount->hasOrderCondition() && !$discount->getOrderCondition()->matchElement($order)) {
            $explanation = t('Coupon can not apply discount to this order.', category: 'commerce');
            return false;
        }

        if ($discount->hasCustomerCondition() && (!$order->getCustomer() || !$discount->getCustomerCondition()->matchElement($order->getCustomer()))) {
            $explanation = t('Coupon can not apply discount to this order due to customer mismatch.', category: 'commerce');
            return false;
        }

        if ($discount->hasShippingAddressCondition() && (!$order->getShippingAddress() || !$discount->getShippingAddressCondition()->matchElement($order->getShippingAddress()))) {
            $explanation = t('Coupon can not apply discount to this order due to address mismatch.', category: 'commerce');
            return false;
        }

        if ($discount->hasBillingAddressCondition() && (!$order->getBillingAddress() || !$discount->getBillingAddressCondition()->matchElement($order->getBillingAddress()))) {
            $explanation = t('Coupon can not apply discount to this order due to address mismatch.', category: 'commerce');
            return false;
        }

        if (!$this->isDiscountConditionFormulaValid($order, $discount)) {
            $explanation = t('Discount is not allowed for the order', category: 'commerce');
            return false;
        }

        if (!$this->isDiscountDateValid($order, $discount)) {
            $explanation = t('Discount is out of date.', category: 'commerce');
            return false;
        }

        if (!$this->isDiscountTotalUseLimitValid($discount)) {
            $explanation = t('Discount use has reached its limit.', category: 'commerce');
            return false;
        }

        if (!$this->isDiscountPerUserUsageValid($discount, $order->getCustomer())) {
            $explanation = t('This coupon is for registered users and limited to {limit} uses.', ['limit' => $discount->perUserLimit], category: 'commerce');
            return false;
        }

        if (!$this->isDiscountEmailRequirementValid($discount, $order)) {
            $explanation = t('This coupon requires an email address.', category: 'commerce');
            return false;
        }

        if (!$this->isDiscountPerEmailLimitValid($discount, $order)) {
            $explanation = t('This coupon is limited to {limit} uses.', ['limit' => $discount->perEmailLimit], category: 'commerce');
            return false;
        }

        return true;
    }

    public function getDiscountByCode(?string $code, ?int $storeId = null): ?Discount
    {
        if ($code === null || $code === '') {
            return null;
        }

        $storeId ??= app(Stores::class)->getCurrentStore()->id;

        $query = $this->query()
            ->where('storeId', $storeId)
            ->join(Table::COUPONS . ' as coupons', 'coupons.discountId', '=', 'discounts.id');
        $this->whereCouponCode($query, $code);

        $rows = $query->get()->all();

        if (!$rows) {
            return null;
        }

        $discounts = $this->populateDiscounts($rows);

        foreach ($discounts as $discount) {
            if (!$discount->enabled) {
                continue;
            }
            foreach ($discount->getCoupons() as $coupon) {
                if (strcasecmp((string) $coupon->code, $code) === 0) {
                    return $discount;
                }
            }
        }

        return null;
    }

    /**
     * @return Discount[]
     */
    public function getDiscountsRelatedToPurchasable(PurchasableInterface $purchasable): array
    {
        $discounts = [];

        if ($purchasable->getId()) {
            foreach ($this->getAllDiscounts($purchasable->getStoreId()) as $discount) {
                $purchasableIds = $discount->getPurchasableIds();
                $id = $purchasable->getId();

                $relatedTo = [$discount->entryRelationshipType => $purchasable->getPromotionRelationSource()];
                $relatedEntries = Entry::find()->id($discount->getEntryIds())->relatedTo($relatedTo)->ids();

                if (in_array($id, $purchasableIds, false) || !empty($relatedEntries)) {
                    $discounts[$discount->id] = $discount;
                }
            }
        }

        return $discounts;
    }

    public function matchLineItem(LineItem $lineItem, Discount $discount, bool $matchOrder = false): bool
    {
        if ($matchOrder && !$this->matchOrder($lineItem->getOrder(), $discount)) {
            return false;
        }

        $siteId = $lineItem->getOrder()->orderSiteId ?? Sites::getCurrentSite()->id;

        if ($lineItem->getOnPromotion() && $discount->excludeOnPromotion) {
            return false;
        }

        if (!$lineItem->getIsPromotable()) {
            return false;
        }

        if ($lineItem->type === LineItemType::Purchasable) {
            $purchasable = $lineItem->getPurchasable();

            // The purchasable may have been deleted, so there's nothing to match against
            if ($purchasable === null) {
                return false;
            }

            if (!$discount->allPurchasables && !in_array($purchasable->id, $discount->getPurchasableIds(), false)) {
                return false;
            }

            if (!$discount->allEntries) {
                $key = 'relationshipType:' . $discount->entryRelationshipType . ':purchasableId:' . $purchasable->getId() . ':entryIds:' . implode('|', $discount->getEntryIds());

                if (!isset($this->matchingLineItemEntryCondition[$key])) {
                    $relatedTo = [$discount->entryRelationshipType => $purchasable->getPromotionRelationSource()];

                    $relatedEntries = Entry::find()->siteId($siteId)->relatedTo($relatedTo)->ids();
                    $purchasableIsRelated = (bool) array_intersect($relatedEntries, $discount->getEntryIds());

                    $this->matchingLineItemEntryCondition[$key] = $purchasableIsRelated;
                    if (!$purchasableIsRelated) {
                        return false;
                    }
                } elseif ($this->matchingLineItemEntryCondition[$key] === false) {
                    return false;
                }
            }
        }

        $event = new MatchLineItemEvent(lineItem: $lineItem, discount: $discount);
        event($event);

        return $event->isValid;
    }

    public function matchOrder(Order $order, Discount $discount): bool
    {
        if (!$discount->enabled) {
            return false;
        }

        if ($discount->hasOrderCondition() && !$discount->getOrderCondition()->matchElement($order)) {
            return false;
        }

        if ($discount->hasCustomerCondition() && (!$order->getCustomer() || !$discount->getCustomerCondition()->matchElement($order->getCustomer()))) {
            return false;
        }

        if ($discount->hasShippingAddressCondition() && (!$order->getShippingAddress() || !$discount->getShippingAddressCondition()->matchElement($order->getShippingAddress()))) {
            return false;
        }

        if ($discount->hasBillingAddressCondition() && (!$order->getBillingAddress() || !$discount->getBillingAddressCondition()->matchElement($order->getBillingAddress()))) {
            return false;
        }

        if (!$this->isDiscountCouponCodeValid($order, $discount)) {
            return false;
        }

        if (!$this->isDiscountDateValid($order, $discount)) {
            return false;
        }

        if (!$this->isDiscountTotalUseLimitValid($discount)) {
            return false;
        }

        if (!$this->isDiscountPerUserUsageValid($discount, $order->getCustomer())) {
            return false;
        }

        if (!$this->isDiscountEmailRequirementValid($discount, $order)) {
            return false;
        }

        if (!$this->isDiscountPerEmailLimitValid($discount, $order)) {
            return false;
        }

        if (!$this->isDiscountConditionFormulaValid($order, $discount)) {
            return false;
        }

        $allItemsMatch = ($discount->allPurchasables && $discount->allEntries);

        if ($allItemsMatch && $discount->purchaseTotal > 0 && $order->getItemSubtotal() < $discount->purchaseTotal) {
            return false;
        }

        if ($allItemsMatch && $discount->purchaseQty > 0 && $order->getTotalQty() < $discount->purchaseQty) {
            return false;
        }

        if ($allItemsMatch && $discount->maxPurchaseQty > 0 && $order->getTotalQty() > $discount->maxPurchaseQty) {
            return false;
        }

        if (!$discount->allPurchasables || !$discount->allEntries) {
            $matchingItems = collect($order->getLineItems())
                ->filter(fn($item) => $this->matchLineItem($item, $discount));

            if ($matchingItems->isEmpty()) {
                return false;
            }

            $matchingQty = $matchingItems->sum('qty');
            $matchingTotal = $matchingItems->sum('subtotal');

            if ($discount->purchaseTotal > 0 && $matchingTotal < $discount->purchaseTotal) {
                return false;
            }
            if ($discount->purchaseQty > 0 && $matchingQty < $discount->purchaseQty) {
                return false;
            }
            if ($discount->maxPurchaseQty > 0 && $matchingQty > $discount->maxPurchaseQty) {
                return false;
            }
        }

        $event = new MatchOrderEvent(order: $order, discount: $discount);
        event($event);

        return $event->isValid;
    }

    public function saveDiscount(Discount $model, bool $runValidation = true): bool
    {
        $isNew = !$model->id;

        if ($model->id) {
            $record = DiscountRecord::find($model->id);

            if (!$record) {
                throw new \RuntimeException(t('No discount exists with the ID “{id}”', ['id' => $model->id], category: 'commerce'));
            }
        } else {
            $record = new DiscountRecord();
        }

        if (!$isNew) {
            /** @phpstan-ignore-next-line */
            $model->dateCreated = DateTimeHelper::toDateTime($record->dateCreated);
            /** @phpstan-ignore-next-line */
            $model->dateUpdated = DateTimeHelper::toDateTime($record->dateUpdated);
        }

        $ev = new DiscountEvent(discount: $model, isNew: $isNew);
        event($ev);

        if ($runValidation && !$model->validate()) {
            Log::info('Discount not saved due to validation error.');
            return false;
        }

        $record->storeId = $model->storeId;
        $record->name = $model->name;
        $record->description = $model->description;
        $record->setAttribute('dateFrom', Query::prepareDateForDb($model->dateFrom));
        $record->setAttribute('dateTo', Query::prepareDateForDb($model->dateTo));
        $record->enabled = $model->enabled;
        $record->stopProcessing = $model->stopProcessing;
        $record->orderCondition = $model->hasOrderCondition() ? $model->getOrderCondition()->getConfig() : null;
        $record->customerCondition = $model->hasCustomerCondition() ? $model->getCustomerCondition()->getConfig() : null;
        $record->shippingAddressCondition = $model->hasShippingAddressCondition() ? $model->getShippingAddressCondition()->getConfig() : null;
        $record->billingAddressCondition = $model->hasBillingAddressCondition() ? $model->getBillingAddressCondition()->getConfig() : null;
        $record->requireCouponCode = $model->requireCouponCode;
        $record->orderConditionFormula = $model->orderConditionFormula;
        $record->purchaseQty = $model->purchaseQty;
        $record->maxPurchaseQty = $model->maxPurchaseQty;
        $record->baseDiscount = $model->baseDiscount;
        $record->purchaseTotal = $model->purchaseTotal;
        $record->perItemDiscount = $model->perItemDiscount;
        $record->percentDiscount = $model->percentDiscount;
        $record->percentageOffSubject = $model->percentageOffSubject;
        $record->hasFreeShippingForMatchingItems = $model->hasFreeShippingForMatchingItems;
        $record->hasFreeShippingForOrder = $model->hasFreeShippingForOrder;
        $record->excludeOnPromotion = $model->excludeOnPromotion;
        $record->perUserLimit = $model->perUserLimit;
        $record->perEmailLimit = $model->perEmailLimit;
        $record->totalDiscountUseLimit = $model->totalDiscountUseLimit;
        $record->ignorePromotions = $model->ignorePromotions;
        $record->appliedTo = $model->appliedTo;
        $record->purchasableIds = $model->getPurchasableIds();
        $record->entryIds = $model->getEntryIds();
        $record->sortOrder = $record->sortOrder ?: 0;
        $record->couponFormat = $model->couponFormat;
        $record->entryRelationshipType = $model->entryRelationshipType;

        if ($record->allEntries = $model->allEntries) {
            $model->setEntryIds([]);
            $record->entryIds = null;
        }
        if ($record->allPurchasables = $model->allPurchasables) {
            $model->setPurchasableIds([]);
            $record->purchasableIds = null;
        }

        DB::beginTransaction();

        try {
            $record->save();
            $model->id = $record->id;

            /** @phpstan-ignore-next-line */
            $model->dateCreated = DateTimeHelper::toDateTime($record->dateCreated);
            /** @phpstan-ignore-next-line */
            $model->dateUpdated = DateTimeHelper::toDateTime($record->dateUpdated);

            DiscountPurchasableRecord::where('discountId', $model->id)->delete();
            DiscountEntryRecord::where('discountId', $model->id)->delete();

            $siteIds = $model->getStore()->getSites()->pluck('id')->all();

            foreach ($model->getEntryIds() as $entryId) {
                $relation = new DiscountEntryRecord();
                $relation->entryId = $entryId;
                $relation->discountId = $model->id;
                $relation->save();
            }

            foreach ($model->getPurchasableIds() as $purchasableId) {
                $relation = new DiscountPurchasableRecord();
                $element = Elements::getElementById($purchasableId, siteId: $siteIds);
                $relation->purchasableType = $element::class;
                $relation->purchasableId = $purchasableId;
                $relation->discountId = $model->id;
                $relation->save();
            }

            if (!app(\CraftCms\Commerce\Promotion\Coupons::class)->saveDiscountCoupons($model)) {
                DB::rollBack();

                if ($isNew) {
                    $model->id = null;
                }

                Log::info('Discount not saved due to coupon validation error.');
                return false;
            }

            DB::commit();

            $this->ensureSortOrder($model->storeId);

            $afterEv = new DiscountEvent(discount: $model, isNew: $isNew);
            event($afterEv);

            $this->clearCaches();

            return true;
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function deleteDiscountById(int $id): bool
    {
        $discountRecord = DiscountRecord::find($id);

        if (!$discountRecord) {
            return false;
        }

        $discount = $this->getDiscountById($id, $discountRecord->storeId);
        $storeId = $discount->storeId;

        $result = (bool) $discountRecord->delete();

        if ($result) {
            $this->ensureSortOrder($storeId);

            $ev = new DiscountEvent(discount: $discount, isNew: false);
            event($ev);
        }

        $this->clearCaches();

        return $result;
    }

    public function ensureSortOrder(?int $storeId = null): void
    {
        $storeId ??= app(Stores::class)->getCurrentStore()->id;

        // Driver-agnostic re-sequencing (rather than a MySQL/PostgreSQL-only raw statement, which
        // isn't valid SQL against a sqlite connection) — the discount count per store is small
        // enough that a per-row update isn't a meaningful performance concern.
        $ids = DB::table(Table::DISCOUNTS)
            ->where('storeId', $storeId)
            ->orderBy('sortOrder')
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $index => $id) {
            DB::table(Table::DISCOUNTS)->where('id', $id)->update(['sortOrder' => $index + 1]);
        }

        $this->clearCaches();
    }

    public function clearCustomerUsageHistoryById(int $id): void
    {
        DB::table(Table::CUSTOMER_DISCOUNTUSES)->where('discountId', $id)->delete();
        $this->clearCaches();
    }

    public function clearEmailUsageHistoryById(int $id): void
    {
        DB::table(Table::EMAIL_DISCOUNTUSES)->where('discountId', $id)->delete();
        $this->clearCaches();
    }

    public function clearDiscountUsesById(int $id): void
    {
        DB::table(Table::DISCOUNTS)->where('id', $id)->update(['totalDiscountUses' => 0]);
        $this->clearCaches();
    }

    public function reorderDiscounts(array $ids): bool
    {
        foreach ($ids as $sortOrder => $id) {
            DB::table(Table::DISCOUNTS)->where('id', $id)->update(['sortOrder' => $sortOrder + 1]);
        }

        $this->clearCaches();

        return true;
    }

    /**
     * Moves a discount to an absolute 0-based rank across the whole store-wide ordered set —
     * used by the paginated `Table` Node's within-page reorder and "move to page" action, where
     * the client only has one page's ids loaded, not the full list {@see reorderDiscounts()}
     * needs.
     *
     * Re-derives the full id list and delegates to {@see reorderDiscounts()} rather than
     * shifting a `sortOrder` value directly: `sortOrder` isn't guaranteed contiguous (a deleted
     * discount leaves a gap), so treating the target as a literal value would land the wrong
     * rank whenever a gap precedes it. This is rank-correct regardless of gaps, and self-heals
     * any that already exist.
     */
    public function moveDiscountToPosition(int $id, int $toPosition): bool
    {
        // Only reorder the discount's own store, so other stores' discounts keep their places
        $storeId = DB::table(Table::DISCOUNTS)->where('id', $id)->value('storeId');

        if ($storeId === null) {
            return false;
        }

        $ids = DB::table(Table::DISCOUNTS)->where('storeId', $storeId)->orderBy('sortOrder')->pluck('id')->all();
        $currentIndex = array_search($id, $ids); // loose: ids may come back as strings

        if ($currentIndex === false) {
            return false;
        }

        array_splice($ids, $currentIndex, 1);
        $toPosition = max(0, min($toPosition, count($ids)));
        array_splice($ids, $toPosition, 0, [$id]);

        return $this->reorderDiscounts($ids);
    }

    public function appendCouponCode(int $discountId, string|Coupon $coupon, ?int $maxUses = null): bool
    {
        $discount = $this->getDiscountById($discountId);

        if (!$discount) {
            throw new \RuntimeException('No discount exists with the ID "' . $discountId . '"');
        }

        if (!$discount->requireCouponCode) {
            throw new \RuntimeException('The discount with ID "' . $discountId . '" does not require a coupon code');
        }

        if (is_string($coupon)) {
            $couponModel = new Coupon();
            $couponModel->discountId = $discountId;
            $couponModel->code = $coupon;
            $couponModel->maxUses = $maxUses;
            $couponModel->uses = 0;
        } else {
            $couponModel = $coupon;
            $couponModel->discountId = $discountId;
        }

        $result = app(\CraftCms\Commerce\Promotion\Coupons::class)->saveCoupon($couponModel);

        if ($result) {
            $this->clearCaches();
        }

        return $result;
    }

    public function getEmailUsageStatsById(int $id): array
    {
        return (array) DB::table(Table::EMAIL_DISCOUNTUSES)
            ->select([
                new Alias(new Coalesce([new Sum('uses'), new Number(0)]), 'uses'),
                new Alias(new Count('email'), 'emails'),
            ])
            ->where('discountId', $id)
            ->first();
    }

    public function getCustomerUsageStatsById(int $id): array
    {
        return (array) DB::table(Table::CUSTOMER_DISCOUNTUSES)
            ->select([
                new Alias(new Coalesce([new Sum('uses'), new Number(0)]), 'uses'),
                new Alias(new Count('customerId'), 'users'),
            ])
            ->where('discountId', $id)
            ->first();
    }

    public function orderCompleteHandler(Order $order): void
    {
        $discountAdjustments = $order->getAdjustmentsByType(DiscountAdjuster::ADJUSTMENT_TYPE);

        if (empty($discountAdjustments)) {
            return;
        }

        $discounts = [];
        foreach ($discountAdjustments as $discountAdjustment) {
            $snapshot = $discountAdjustment->sourceSnapshot ?? null;
            if (!$snapshot || !isset($snapshot['discountUseId']) || isset($discounts[$snapshot['discountUseId']])) {
                continue;
            }
            $discounts[$snapshot['discountUseId']] = $snapshot;
        }

        if (empty($discounts)) {
            return;
        }

        $user = $order->getCustomer();

        foreach ($discounts as $discount) {
            if ($user && $user->getIsCredentialed()) {
                $userDiscountUseRecord = CustomerDiscountUse::where('customerId', $user->id)
                    ->where('discountId', $discount['discountUseId'])
                    ->first();

                if (!$userDiscountUseRecord) {
                    $userDiscountUseRecord = new CustomerDiscountUse();
                    $userDiscountUseRecord->customerId = $user->id;
                    $userDiscountUseRecord->discountId = $discount['discountUseId'];
                    $userDiscountUseRecord->uses = 1;
                    $userDiscountUseRecord->save();
                } else {
                    DB::table(Table::CUSTOMER_DISCOUNTUSES)
                        ->where('customerId', $order->getCustomerId())
                        ->where('discountId', $discount['discountUseId'])
                        ->increment('uses');
                }
            }

            $emailRecord = EmailDiscountUseRecord::where('email', $order->getEmail())
                ->where('discountId', $discount['discountUseId'])
                ->first();

            if (!$emailRecord) {
                $emailRecord = new EmailDiscountUseRecord();
                $emailRecord->email = $order->getEmail();
                $emailRecord->discountId = $discount['discountUseId'];
                $emailRecord->uses = 1;
                $emailRecord->save();
            } else {
                DB::table(Table::EMAIL_DISCOUNTUSES)
                    ->where('email', $order->getEmail())
                    ->where('discountId', $discount['discountUseId'])
                    ->increment('uses');
            }

            DB::table(Table::DISCOUNTS)->where('id', $discount['discountUseId'])->increment('totalDiscountUses');

            // Check if the total use limit has been exceeded (race condition / oversell scenario)
            if (($discount['totalDiscountUseLimit'] ?? 0) > 0) {
                $updatedUses = DB::table(Table::DISCOUNTS)
                    ->where('id', $discount['discountUseId'])
                    ->value('totalDiscountUses');
                if ($updatedUses > $discount['totalDiscountUseLimit']) {
                    $notice = new OrderNotice([
                        'type' => 'discountUsageExceeded',
                        'attribute' => 'couponCode',
                        'message' => t('The discount “{name}” has exceeded its total usage limit of {limit}.', [
                            'name' => $discount['name'] ?? $discount['discountUseId'],
                            'limit' => $discount['totalDiscountUseLimit'],
                        ], category: 'commerce'),
                        'noticeType' => OrderNoticeType::Admin,
                    ]);
                    $order->addNotice($notice);
                }
            }

            if ($order->couponCode) {
                $couponQuery = CouponRecord::from(Table::COUPONS . ' as coupons')
                    ->where('discountId', $discount['discountUseId']);
                $this->whereCouponCode($couponQuery, $order->couponCode);
                $coupon = $couponQuery->first();
                if ($coupon) {
                    DB::table(Table::COUPONS)->where('id', $coupon->id)->increment('uses');

                    // Check if the coupon's max uses has been exceeded
                    if ($coupon->maxUses !== null && ($coupon->uses + 1) > $coupon->maxUses) {
                        $notice = new OrderNotice([
                            'type' => 'couponUsageExceeded',
                            'attribute' => 'couponCode',
                            'message' => t('The coupon “{code}” has exceeded its usage limit of {limit}.', [
                                'code' => $order->couponCode,
                                'limit' => $coupon->maxUses,
                            ], category: 'commerce'),
                            'noticeType' => OrderNoticeType::Admin,
                        ]);
                        $order->addNotice($notice);
                    }
                }
            }

            $this->clearCaches();
        }
    }

    private function isDiscountCouponCodeValid(Order $order, Discount $discount): bool
    {
        if (!$discount->requireCouponCode) {
            return true;
        }

        $coupons = $discount->getCoupons();
        if (empty($coupons)) {
            return false;
        }

        foreach ($coupons as $coupon) {
            if (strcasecmp((string) $coupon->code, (string) $order->couponCode) === 0 && ($coupon->maxUses === null || $coupon->maxUses > $coupon->uses)) {
                return true;
            }
        }

        return false;
    }

    private function isDiscountDateValid(Order $order, Discount $discount): bool
    {
        $now = new DateTime();

        if ($order->isCompleted && $order->dateOrdered) {
            $now = $order->dateOrdered;
        }

        $from = $discount->dateFrom;
        $to = $discount->dateTo;

        return !(($from && $from > $now) || ($to && $to < $now));
    }

    private function isDiscountConditionFormulaValid(Order $order, Discount $discount): bool
    {
        if ($discount->orderConditionFormula) {
            $fieldsAsArray = $order->getSerializedFieldValues();
            $orderAsArray = $order->toArray([], ['lineItems.snapshot', 'shippingAddress', 'billingAddress']);
            $orderConditionParams = ['order' => array_merge($orderAsArray, $fieldsAsArray)];

            return app(Formulas::class)->evaluateCondition($discount->orderConditionFormula, $orderConditionParams, 'Evaluate Order Discount Condition Formula');
        }

        return true;
    }

    private function isDiscountTotalUseLimitValid(Discount $discount): bool
    {
        if ($discount->totalDiscountUseLimit > 0) {
            if ($discount->totalDiscountUses >= $discount->totalDiscountUseLimit) {
                return false;
            }
        }

        return true;
    }

    private function isDiscountPerUserUsageValid(Discount $discount, ?User $user): bool
    {
        if ($discount->perUserLimit > 0) {
            if (!$user) {
                return false;
            }

            if (request()->isSiteRequest()) {
                $currentUser = currentUserElement();
                $isCustomerCurrentUser = ($currentUser && $currentUser->id == $user->id);

                if (!$isCustomerCurrentUser) {
                    return false;
                }
            }

            $usage = DB::table(Table::CUSTOMER_DISCOUNTUSES)
                ->where('customerId', $user->id)
                ->where('discountId', $discount->id)
                ->value('uses');

            if ($usage && $usage >= $discount->perUserLimit) {
                return false;
            }
        }

        return true;
    }

    private function isDiscountEmailRequirementValid(Discount $discount, Order $order): bool
    {
        if ($discount->perEmailLimit > 0 && !$order->getEmail()) {
            return false;
        }

        return true;
    }

    private function isDiscountPerEmailLimitValid(Discount $discount, Order $order): bool
    {
        if ($discount->perEmailLimit > 0 && $order->getEmail()) {
            $usage = DB::table(Table::EMAIL_DISCOUNTUSES)
                ->where('email', $order->getEmail())
                ->where('discountId', $discount->id)
                ->value('uses');

            if ($usage && $usage >= $discount->perEmailLimit) {
                return false;
            }
        }

        return true;
    }

    /**
     * Adds a condition that matches the coupons table’s code column exactly, ignoring case.
     *
     * MySQL’s default collations are already case-insensitive, while PostgreSQL and SQLite need both sides lowercased.
     * The query must alias the coupons table as `coupons`.
     */
    private function whereCouponCode(\Illuminate\Contracts\Database\Query\Builder $query, string $code): void
    {
        if (DB::isMysql()) {
            $query->where('coupons.code', $code);

            return;
        }

        $query->where(new Lower('coupons.code'), mb_strtolower($code));
    }

    private function clearCaches(): void
    {
        $this->allDiscounts = null;
        $this->activeDiscountsByKey = null;
        $this->matchingLineItemEntryCondition = null;
    }

    /**
     * @param object[] $rows
     * @return Discount[]
     */
    private function populateDiscounts(array $rows): array
    {
        $discounts = [];
        foreach ($rows as $row) {
            $data = (array) $row;
            $data['purchasableIds'] = !empty($data['purchasableIds']) ? json_decode($data['purchasableIds'], true) : [];
            $data['entryIds'] = !empty($data['entryIds']) ? json_decode($data['entryIds'], true) : [];
            $data['orderCondition'] ??= '';
            $data['customerCondition'] ??= '';
            $data['billingAddressCondition'] ??= '';
            $data['shippingAddressCondition'] ??= '';

            $discounts[] = new Discount($data);
        }

        return $discounts;
    }

    private function query(): \Illuminate\Database\Query\Builder
    {
        return DB::table(Table::DISCOUNTS . ' as discounts')
            ->select([
                'discounts.allEntries',
                'discounts.allPurchasables',
                'discounts.appliedTo',
                'discounts.baseDiscount',
                'discounts.entryRelationshipType',
                'discounts.couponFormat',
                'discounts.dateCreated',
                'discounts.dateFrom',
                'discounts.dateTo',
                'discounts.dateUpdated',
                'discounts.description',
                'discounts.enabled',
                'discounts.excludeOnPromotion',
                'discounts.hasFreeShippingForMatchingItems',
                'discounts.hasFreeShippingForOrder',
                'discounts.id',
                'discounts.ignorePromotions',
                'discounts.maxPurchaseQty',
                'discounts.name',
                'discounts.orderCondition',
                'discounts.orderConditionFormula',
                'discounts.percentageOffSubject',
                'discounts.percentDiscount',
                'discounts.perEmailLimit',
                'discounts.perItemDiscount',
                'discounts.perUserLimit',
                'discounts.purchaseTotal',
                'discounts.purchaseQty',
                'discounts.requireCouponCode',
                'discounts.sortOrder',
                'discounts.stopProcessing',
                'discounts.storeId',
                'discounts.totalDiscountUseLimit',
                'discounts.totalDiscountUses',
                'discounts.customerCondition',
                'discounts.shippingAddressCondition',
                'discounts.billingAddressCondition',
                'discounts.purchasableIds',
                'discounts.entryIds',
            ])
            ->leftJoin(Table::DISCOUNT_PURCHASABLES . ' as dp', 'dp.discountId', '=', 'discounts.id')
            ->leftJoin(Table::DISCOUNT_ENTRIES . ' as dpt', 'dpt.discountId', '=', 'discounts.id')
            ->groupBy('discounts.id')
            ->orderBy('discounts.sortOrder');
    }
}

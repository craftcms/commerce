<?php

declare(strict_types=1);

namespace CraftCms\Commerce\PurchaseOrder\Elements;

use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Cp\Html\StatusHtml;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionInterface;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\Enums\ElementActionContext;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Money as MoneyHelper;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Url;
use CraftCms\Commerce\Helpers\Currency;
use CraftCms\Commerce\Http\ViewModels\PurchaseOrderEditViewModel;
use CraftCms\Commerce\Inventory\Data\InventoryLocation;
use CraftCms\Commerce\Inventory\InventoryLocations;
use CraftCms\Commerce\Product\Variant\Elements\Variant;
use CraftCms\Commerce\PurchaseOrder\Conditions\PurchaseOrderCondition;
use CraftCms\Commerce\PurchaseOrder\Data\PurchaseOrderDetail;
use CraftCms\Commerce\PurchaseOrder\Data\Supplier;
use CraftCms\Commerce\PurchaseOrder\Enums\PurchaseOrderStatusType;
use CraftCms\Commerce\PurchaseOrder\Models\PurchaseOrder as PurchaseOrderRecord;
use CraftCms\Commerce\PurchaseOrder\Models\PurchaseOrderDetail as PurchaseOrderDetailRecord;
use CraftCms\Commerce\PurchaseOrder\PurchaseOrders;
use CraftCms\Commerce\PurchaseOrder\Queries\PurchaseOrderQuery;
use CraftCms\Commerce\PurchaseOrder\Suppliers;
use CraftCms\Commerce\PurchaseOrder\Validation\PurchaseOrderRules;
use CraftCms\RulesetValidation\Attributes\Ruleset;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Validator;
use Money\Money;
use Override;

use function CraftCms\Cms\t;

/**
 * A purchase order for stock from a {@see Supplier}, delivered to an inventory location.
 *
 * Its status only changes through {@see PurchaseOrders}: marking it as ordered puts its items into the
 * destination's incoming stock, receiving moves them to available stock, and closing cancels what's left.
 */
#[Ruleset(PurchaseOrderRules::class)]
class PurchaseOrder extends Element
{
    /**
     * Attributes that only {@see PurchaseOrders} may change, so a posted form can't skip the workflow.
     */
    private const array WORKFLOW_ATTRIBUTES = [
        'purchaseOrderStatus',
        'dateOrdered',
        'dateCompleted',
        'savingWorkflowChange',
    ];

    /**
     * Attributes that are fixed once the order has been sent to the supplier.
     */
    private const array DRAFT_ONLY_ATTRIBUTES = [
        'supplierId',
        'destinationLocationId',
        'currency',
        'reference',
        'paymentTerms',
        'shippingCost',
        'taxTotal',
        'details',
    ];

    public ?string $reference = null;

    public PurchaseOrderStatusType $purchaseOrderStatus = PurchaseOrderStatusType::DRAFT;

    public ?int $supplierId = null;

    public ?int $destinationLocationId = null;

    public ?string $currency = null;

    public ?string $paymentTerms = null;

    public ?DateTimeInterface $expectedDeliveryDate = null;

    public ?string $shippingCarrier = null;

    public ?string $trackingNumber = null;

    /**
     * A note printed on the order for the supplier.
     */
    public ?string $supplierNote = null;

    public float $shippingCost = 0;

    public float $taxTotal = 0;

    public ?DateTimeInterface $dateOrdered = null;

    public ?DateTimeInterface $dateCompleted = null;

    /**
     * Set by {@see PurchaseOrders} while it saves a workflow change. Once a purchase order has been ordered, a workflow
     * change only writes its status, dates and receipt counters, and any other save only writes its delivery details,
     * so neither can restore what the other changed.
     *
     * @internal
     */
    public bool $savingWorkflowChange = false;

    /** @var PurchaseOrderDetail[]|null */
    private ?array $_details = null;

    #[Override]
    public function __toString(): string
    {
        if ($this->reference) {
            return $this->reference;
        }

        if ($supplier = $this->getSupplier()) {
            return t('Purchase order from {supplier}', ['supplier' => $supplier->name], category: 'commerce');
        }

        return t('Purchase Order', category: 'commerce');
    }

    #[Override]
    public static function displayName(): string
    {
        return t('Purchase Order', category: 'commerce');
    }

    #[Override]
    public static function lowerDisplayName(): string
    {
        return t('purchase order', category: 'commerce');
    }

    #[Override]
    public static function pluralDisplayName(): string
    {
        return t('Purchase Orders', category: 'commerce');
    }

    #[Override]
    public static function pluralLowerDisplayName(): string
    {
        return t('purchase orders', category: 'commerce');
    }

    #[Override]
    public static function refHandle(): ?string
    {
        return 'purchaseOrder';
    }

    #[Override]
    public static function find(): PurchaseOrderQuery
    {
        return new PurchaseOrderQuery();
    }

    #[Override]
    public static function createCondition(): ElementConditionInterface
    {
        return new PurchaseOrderCondition(static::class);
    }

    #[Override]
    protected static function defineSources(string $context): array
    {
        $statusSources = [];
        foreach (PurchaseOrderStatusType::cases() as $status) {
            $statusSources[] = [
                'key' => $status->value,
                'status' => $status->color(),
                'label' => $status->label(),
                'badgeCount' => static::find()->purchaseOrderStatus($status->value)->count(),
                'criteria' => [
                    'purchaseOrderStatus' => $status->value,
                ],
            ];
        }

        return [
            [
                'key' => '*',
                'label' => t('All Purchase Orders', category: 'commerce'),
                'criteria' => [],
            ],
            [
                'heading' => t('Purchase Order Status', category: 'commerce'),
            ],
            ...$statusSources,
        ];
    }

    #[Override]
    protected static function defineSearchableAttributes(): array
    {
        return ['reference', 'supplier', 'trackingNumber'];
    }

    #[Override]
    protected function searchKeywords(string $attribute): string
    {
        return match ($attribute) {
            'supplier' => $this->getSupplier()->name ?? '',
            default => parent::searchKeywords($attribute),
        };
    }

    #[Override]
    protected static function defineSortOptions(): array
    {
        return [
            [
                'label' => t('Reference', category: 'commerce'),
                'orderBy' => 'commerce_purchaseorders.reference',
                'attribute' => 'reference',
            ],
            [
                'label' => t('Expected Delivery', category: 'commerce'),
                'orderBy' => 'commerce_purchaseorders.expectedDeliveryDate',
                'attribute' => 'expectedDeliveryDate',
                'defaultDir' => 'asc',
            ],
            [
                'label' => t('Date Ordered', category: 'commerce'),
                'orderBy' => 'commerce_purchaseorders.dateOrdered',
                'attribute' => 'dateOrdered',
                'defaultDir' => 'desc',
            ],
            [
                'label' => t('Date Created', category: 'app'),
                'orderBy' => 'elements.dateCreated',
                'attribute' => 'dateCreated',
                'defaultDir' => 'desc',
            ],
            [
                'label' => t('Date Updated', category: 'app'),
                'orderBy' => 'elements.dateUpdated',
                'attribute' => 'dateUpdated',
                'defaultDir' => 'desc',
            ],
        ];
    }

    #[Override]
    protected static function defineTableAttributes(): array
    {
        return [
            'reference' => ['label' => t('Reference', category: 'commerce')],
            'id' => ['label' => t('ID', category: 'app')],
            'uid' => ['label' => t('UID', category: 'app')],
            'purchaseOrderStatus' => ['label' => t('Status', category: 'commerce')],
            'supplier' => ['label' => t('Supplier', category: 'commerce')],
            'destinationLocation' => ['label' => t('Destination', category: 'commerce')],
            'total' => ['label' => t('Total', category: 'commerce')],
            'received' => ['label' => t('Received', category: 'commerce')],
            'expectedDeliveryDate' => ['label' => t('Expected Delivery', category: 'commerce')],
            'dateOrdered' => ['label' => t('Date Ordered', category: 'commerce')],
            'dateCreated' => ['label' => t('Date Created', category: 'app')],
            'dateUpdated' => ['label' => t('Date Updated', category: 'app')],
        ];
    }

    #[Override]
    protected static function defineDefaultTableAttributes(string $source): array
    {
        // The title column already shows the reference
        return [
            'purchaseOrderStatus',
            'supplier',
            'destinationLocation',
            'total',
            'received',
            'expectedDeliveryDate',
        ];
    }

    #[Override]
    protected function attributeHtml(string $attribute): string
    {
        return match ($attribute) {
            'reference' => Html::encode($this->reference ?? ''),
            'purchaseOrderStatus' => $this->statusHtml(),
            'supplier' => Html::encode($this->getSupplier()->name ?? ''),
            'destinationLocation' => Html::encode($this->getDestinationLocation()?->getUiLabel() ?? ''),
            'total' => $this->currency ? Currency::formatAsCurrency($this->getTotal(), $this->currency) : '',
            'received' => $this->getTotalReceived() . '/' . $this->getTotalQuantity(),
            // A calendar day, so it's formatted in UTC rather than converted to the user's time zone
            'expectedDeliveryDate' => $this->expectedDeliveryDate
                ? Html::encode(Date::instance($this->expectedDeliveryDate)->locale(app()->getLocale())->isoFormat('ll'))
                : '',
            default => parent::attributeHtml($attribute),
        };
    }

    #[Override]
    protected function cpEditUrl(): ?string
    {
        return Url::cpUrl("commerce/inventory/purchase-orders/{$this->getCanonicalId()}");
    }

    #[Override]
    public function getPostEditUrl(): ?string
    {
        return Url::cpUrl('commerce/inventory/purchase-orders');
    }

    #[Override]
    protected function metadata(): array
    {
        $metadata = parent::metadata();
        $metadata[t('Status', category: 'commerce')] = $this->statusHtml();

        if ($this->dateOrdered) {
            $metadata[t('Date Ordered', category: 'commerce')] = $this->dateOrdered->format('Y-m-d');
        }

        if ($this->dateCompleted) {
            $metadata[t('Date Completed', category: 'commerce')] = $this->dateCompleted->format('Y-m-d');
        }

        return $metadata;
    }

    private function statusHtml(): string
    {
        $status = $this->getPurchaseOrderStatus();

        return app(StatusHtml::class)->statusIndicatorHtml($status->label(), ['color' => $status->color()])
            . ' ' . Html::tag('span', $status->label());
    }

    #[Override]
    public static function editViewModelClass(): string
    {
        return PurchaseOrderEditViewModel::class;
    }

    /**
     * @return list<ActionItem>
     */
    #[Override]
    protected function crumbs(): array
    {
        return [
            new ActionItem()->label(t('Commerce', category: 'commerce'))->href(Url::cpUrl('commerce')),
            new ActionItem()->label(static::pluralDisplayName())->href(Url::cpUrl('commerce/inventory/purchase-orders')),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    #[Override]
    protected function extraActionMenuDescriptors(ElementActionContext $context = ElementActionContext::Editor): array
    {
        if (!$this->id || $this->getIsDraft()) {
            return [];
        }

        $items = [];
        $user = request()->craftUser();
        $canManage = (bool)$user?->can('commerce-managePurchaseOrders');

        if ($canManage && $this->isDraft() && count($this->getDetails()) > 0) {
            $items[] = [
                'label' => t('Mark as Ordered', category: 'commerce'),
                'icon' => 'paper-plane',
                'behavior' => [
                    'type' => 'submit',
                    'actionUrl' => Url::actionUrl('commerce/purchase-orders/mark-as-ordered'),
                    'params' => ['purchaseOrderId' => $this->id],
                    'confirm' => t('Are you sure you want to mark this purchase order as ordered? Its items will show as incoming at the destination and can no longer be changed.', category: 'commerce'),
                ],
            ];
        }

        if ($this->canBeReceived() && $user?->can('commerce-receivePurchaseOrders')) {
            $items[] = [
                'label' => t('Receive Inventory', category: 'commerce'),
                'icon' => 'arrow-down',
                'behavior' => [
                    'type' => 'formModal',
                    'modalUrl' => Url::actionUrl('commerce/purchase-orders/prepare-receive-modal'),
                    'actionUrl' => Url::actionUrl('commerce/purchase-orders/receive'),
                    'params' => ['purchaseOrderId' => $this->id],
                ],
            ];
        }

        if ($canManage && $this->canBeClosed()) {
            $items[] = [
                'label' => t('Close Purchase Order', category: 'commerce'),
                'icon' => 'xmark',
                'behavior' => [
                    'type' => 'submit',
                    'actionUrl' => Url::actionUrl('commerce/purchase-orders/close'),
                    'params' => ['purchaseOrderId' => $this->id],
                    'confirm' => t('Are you sure you want to close this purchase order? Anything not yet received will be removed from incoming stock.', category: 'commerce'),
                ],
            ];
        }

        return $items;
    }

    #[Override]
    public function getFieldLayout(): ?FieldLayout
    {
        return app(PurchaseOrders::class)->getFieldLayout();
    }

    /**
     * Keeps workflow attributes out of posted values, and freezes the supplier, destination, currency and
     * items once the order has been sent.
     *
     * @param array<string, mixed> $values
     */
    #[Override]
    public function setAttributesFromRequest(array $values): void
    {
        $values = array_diff_key($values, array_flip(self::WORKFLOW_ATTRIBUTES));

        if (!$this->isDraft()) {
            $values = array_diff_key($values, array_flip(self::DRAFT_ONLY_ATTRIBUTES));
        }

        // The Money and DateTime controls post arrays, which only these setters understand. They run after the
        // other values so money amounts are parsed in the posted currency.
        $setters = [
            'shippingCost' => $this->setShippingCost(...),
            'taxTotal' => $this->setTaxTotal(...),
            'expectedDeliveryDate' => $this->setExpectedDeliveryDate(...),
        ];
        $controlValues = array_intersect_key($values, $setters);

        parent::setAttributesFromRequest(array_diff_key($values, $setters));

        foreach ($controlValues as $attribute => $value) {
            $setters[$attribute]($value);
        }
    }

    #[Override]
    public function afterValidate(?Validator $validator = null): void
    {
        if ($this->ruleset->inScenarios(PurchaseOrderRules::SCENARIO_DEFAULT, PurchaseOrderRules::SCENARIO_LIVE)) {
            $this->validateSupplierAndDestination();
            $this->validateDetails();
        }

        parent::afterValidate($validator);
    }

    private function validateSupplierAndDestination(): void
    {
        if ($this->supplierId && $this->getSupplier() === null) {
            $this->errors()->add('supplierId', t('The supplier doesn’t exist.', category: 'commerce'));
        }

        if ($this->destinationLocationId && $this->getDestinationLocation() === null) {
            $this->errors()->add('destinationLocationId', t('The destination doesn’t exist.', category: 'commerce'));
        }
    }

    private function validateDetails(): void
    {
        if ($this->getTotalQuantity() < 1) {
            $this->errors()->add('details', t('Purchase order must have at least one item.', category: 'commerce'));
        }

        // Lines whose inventory item was deleted keep a null ID, and several of them aren't duplicates
        $inventoryItemIds = array_filter(array_map(fn(PurchaseOrderDetail $detail) => $detail->inventoryItemId, $this->getDetails()));
        if (count($inventoryItemIds) !== count(array_unique($inventoryItemIds))) {
            $this->errors()->add('details', t('Each inventory item can only be listed once.', category: 'commerce'));
        }

        foreach ($this->getDetails() as $detail) {
            if (!$detail->validate()) {
                $this->addModelErrors($detail, 'details');
            }
        }
    }

    /**
     * @return PurchaseOrderDetail[]
     */
    public function getDetails(): array
    {
        if ($this->_details === null) {
            $this->_details = $this->id
                ? app(PurchaseOrders::class)->getPurchaseOrderDetailsByPurchaseOrderId($this->id)
                : [];

            foreach ($this->_details as $detail) {
                $detail->setPurchaseOrder($this);
            }
        }

        return $this->_details;
    }

    /**
     * @param array<int|string, PurchaseOrderDetail|mixed> $value Details, or posted `{id, uid, inventoryItemId, supplierSku, quantity, unitCost}`
     * arrays. A line added in the editor posts the `variantId` picked for it instead of an `inventoryItemId`.
     */
    public function setDetails(array $value): void
    {
        $details = [];

        foreach ($value as $detail) {
            if (!$detail instanceof PurchaseOrderDetail) {
                if (!is_array($detail)) {
                    continue;
                }

                if (array_key_exists('unitCost', $detail)) {
                    $detail['unitCost'] = $this->normalizeMoney($detail['unitCost']);
                }

                if (empty($detail['inventoryItemId']) && !empty($detail['variantId']) && is_numeric($detail['variantId'])) {
                    $detail['inventoryItemId'] = Variant::find()->id((int)$detail['variantId'])->status(null)->one()?->inventoryItemId;
                }

                // Receipt counters only change through receiving, which works on the detail objects
                $detail = new PurchaseOrderDetail(array_intersect_key($detail, array_flip([
                    'id', 'uid', 'inventoryItemId', 'supplierSku', 'quantity', 'unitCost',
                ])));
            }

            if (!$detail->inventoryItemId) {
                continue;
            }

            $detail->setPurchaseOrder($this);
            $details[] = $detail;
        }

        $this->_details = $details;
    }

    public function setShippingCost(mixed $value): void
    {
        $this->shippingCost = $this->normalizeMoney($value);
    }

    public function setTaxTotal(mixed $value): void
    {
        $this->taxTotal = $this->normalizeMoney($value);
    }

    /**
     * Accepts a date, a date string, or a DateTime control value (`{date, time, timezone}`). The expected delivery
     * is a calendar day, so it's kept as midnight UTC on that day. Users in other time zones then see the same day,
     * as long as it's shown without converting it to their zone.
     */
    public function setExpectedDeliveryDate(mixed $value): void
    {
        if (is_array($value)) {
            $value = !empty($value['date']) && is_string($value['date']) ? $value['date'] : null;
        }

        // A date string is read as UTC, and kept there so its day doesn't move
        $date = match (true) {
            !$value => null,
            $value instanceof DateTimeInterface => $value,
            default => DateTimeHelper::toDateTime($value, setToSystemTimeZone: false) ?: null,
        };
        $this->expectedDeliveryDate = $date ? new DateTimeImmutable($date->format('Y-m-d'), new DateTimeZone('UTC')) : null;
    }

    /**
     * Accepts a number, a numeric string, or a Money control value (`{value, locale, currency?}`).
     */
    private function normalizeMoney(mixed $value): float
    {
        if ($value instanceof Money) {
            return (float)MoneyHelper::toDecimal($value);
        }

        if (is_array($value)) {
            if (($value['value'] ?? '') === '') {
                return 0;
            }

            $money = MoneyHelper::toMoney($value + ['currency' => $this->currency ?? 'USD']);

            return $money ? (float)MoneyHelper::toDecimal($money) : 0;
        }

        return is_numeric($value) ? (float)$value : 0;
    }

    public function getSupplier(): ?Supplier
    {
        return $this->supplierId ? app(Suppliers::class)->getSupplierById($this->supplierId) : null;
    }

    public function getDestinationLocation(): ?InventoryLocation
    {
        return $this->destinationLocationId
            // Including deactivated locations, so purchase orders keep showing where their stock went
            ? app(InventoryLocations::class)->getInventoryLocationById($this->destinationLocationId, withTrashed: true)
            : null;
    }

    public function getPurchaseOrderStatus(): PurchaseOrderStatusType
    {
        return $this->purchaseOrderStatus;
    }

    public function setPurchaseOrderStatus(PurchaseOrderStatusType|string $status): void
    {
        $this->purchaseOrderStatus = is_string($status) ? PurchaseOrderStatusType::from($status) : $status;
    }

    public function isDraft(): bool
    {
        return $this->purchaseOrderStatus === PurchaseOrderStatusType::DRAFT;
    }

    /**
     * Whether the order has been sent and is still waiting on some of its items.
     */
    public function canBeReceived(): bool
    {
        return in_array($this->purchaseOrderStatus, [PurchaseOrderStatusType::ORDERED, PurchaseOrderStatusType::PARTIAL], true);
    }

    public function canBeClosed(): bool
    {
        return $this->canBeReceived();
    }

    /**
     * Sets the status to partial or received from what's been received so far. Only orders waiting on a
     * delivery change.
     */
    public function updatePurchaseOrderStatus(): void
    {
        if (!$this->canBeReceived()) {
            return;
        }

        if ($this->isAllReceived()) {
            $this->purchaseOrderStatus = PurchaseOrderStatusType::RECEIVED;
            $this->dateCompleted ??= now();
        } elseif ($this->getTotalReceived() > 0) {
            $this->purchaseOrderStatus = PurchaseOrderStatusType::PARTIAL;
        } else {
            $this->purchaseOrderStatus = PurchaseOrderStatusType::ORDERED;
        }
    }

    public function isAllReceived(): bool
    {
        return array_all($this->getDetails(), fn(PurchaseOrderDetail $detail) => $detail->getOutstanding() === 0);
    }

    public function getTotalQuantity(): int
    {
        return array_sum(array_map(fn(PurchaseOrderDetail $detail) => $detail->quantity, $this->getDetails()));
    }

    public function getTotalAccepted(): int
    {
        return array_sum(array_map(fn(PurchaseOrderDetail $detail) => $detail->quantityAccepted, $this->getDetails()));
    }

    public function getTotalRejected(): int
    {
        return array_sum(array_map(fn(PurchaseOrderDetail $detail) => $detail->quantityRejected, $this->getDetails()));
    }

    public function getTotalReceived(): int
    {
        return $this->getTotalAccepted() + $this->getTotalRejected();
    }

    public function getTotalOutstanding(): int
    {
        return array_sum(array_map(fn(PurchaseOrderDetail $detail) => $detail->getOutstanding(), $this->getDetails()));
    }

    /**
     * The cost of the items, before shipping and tax.
     */
    public function getSubtotal(): float
    {
        return round(array_sum(array_map(fn(PurchaseOrderDetail $detail) => $detail->getLineTotal(), $this->getDetails())), 4);
    }

    public function getTotal(): float
    {
        return round($this->getSubtotal() + $this->shippingCost + $this->taxTotal, 4);
    }

    #[Override]
    public function afterSave(bool $isNew): void
    {
        if (!$this->propagating) {
            DB::transaction(function(): void {
                $record = PurchaseOrderRecord::lockForUpdate()->find($this->getCanonicalId()) ?? new PurchaseOrderRecord();

                // Once ordered, a save only writes its own side: a workflow change (receiving or closing) writes the status
                // and receipt counters, and any other save writes the delivery details. This is decided from the stored
                // status, so neither can restore what the other changed after this copy was loaded.
                if ($record->exists && $record->purchaseOrderStatus !== PurchaseOrderStatusType::DRAFT->value) {
                    if ($this->savingWorkflowChange) {
                        $record->purchaseOrderStatus = $this->purchaseOrderStatus->value;
                        $record->dateOrdered = Query::prepareDateForDb($this->dateOrdered);
                        $record->dateCompleted = Query::prepareDateForDb($this->dateCompleted);
                        $record->save();
                        $this->saveDetails();

                        return;
                    }

                    $record->expectedDeliveryDate = Query::prepareDateForDb($this->expectedDeliveryDate);
                    $record->shippingCarrier = $this->shippingCarrier ?: null;
                    $record->trackingNumber = $this->trackingNumber ?: null;
                    $record->supplierNote = $this->supplierNote ?: null;
                    $record->save();

                    return;
                }

                $record->id = $this->id;
                $record->reference = $this->reference ?: null;
                $record->purchaseOrderStatus = $this->purchaseOrderStatus->value;
                $record->supplierId = $this->supplierId;
                $record->destinationLocationId = $this->destinationLocationId;
                $record->currency = $this->currency ? strtoupper($this->currency) : null;
                $record->paymentTerms = $this->paymentTerms ?: null;
                $record->expectedDeliveryDate = Query::prepareDateForDb($this->expectedDeliveryDate);
                $record->shippingCarrier = $this->shippingCarrier ?: null;
                $record->trackingNumber = $this->trackingNumber ?: null;
                $record->supplierNote = $this->supplierNote ?: null;
                $record->shippingCost = $this->shippingCost;
                $record->taxTotal = $this->taxTotal;
                $record->dateOrdered = Query::prepareDateForDb($this->dateOrdered);
                $record->dateCompleted = Query::prepareDateForDb($this->dateCompleted);
                $record->save();

                $this->saveDetails();
            });
        }

        parent::afterSave($isNew);
    }

    private function saveDetails(): void
    {
        $existingIds = PurchaseOrderDetailRecord::where('purchaseOrderId', $this->id)->pluck('id')->all();
        $currentIds = [];

        foreach ($this->getDetails() as $detail) {
            $record = ($detail->id ? PurchaseOrderDetailRecord::where('purchaseOrderId', $this->id)->find($detail->id) : null)
                ?? new PurchaseOrderDetailRecord();

            if ($detail->uid && !$record->exists) {
                $record->uid = $detail->uid;
            }

            $record->purchaseOrderId = $this->id;
            $record->inventoryItemId = $detail->inventoryItemId;
            $record->inventoryItemDescription = $detail->getInventoryItem()?->getSku() ?: $detail->inventoryItemDescription;
            $record->supplierSku = $detail->supplierSku ?: null;
            $record->quantity = $detail->quantity;
            $record->unitCost = $detail->unitCost;
            $record->quantityAccepted = $detail->quantityAccepted;
            $record->quantityRejected = $detail->quantityRejected;
            $record->save();

            $detail->id = $record->id;
            $detail->uid = $record->uid;
            $detail->inventoryItemDescription = $record->inventoryItemDescription;
            $currentIds[] = $record->id;
        }

        $deletedIds = array_diff($existingIds, $currentIds);

        if ($deletedIds !== []) {
            PurchaseOrderDetailRecord::whereIn('id', $deletedIds)->delete();
        }
    }
}

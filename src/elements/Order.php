<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\elements;

use CommerceGuys\Addressing\AddressInterface;
use Craft;
use craft\base\Element;
use craft\base\FieldInterface;
use craft\base\NameTrait;
use craft\commerce\base\AdjusterInterface;
use craft\commerce\base\Gateway;
use craft\commerce\base\GatewayInterface;
use craft\commerce\base\HasStoreInterface;
use craft\commerce\base\Purchasable;
use craft\commerce\base\PurchasableInterface;
use craft\commerce\base\ShippingMethodInterface;
use craft\commerce\base\StoreTrait;
use craft\commerce\behaviors\CurrencyAttributeBehavior;
use craft\commerce\behaviors\CustomerBehavior;
use craft\commerce\db\Table;
use craft\commerce\elements\traits\OrderElementTrait;
use craft\commerce\elements\traits\OrderNoticesTrait;
use craft\commerce\elements\traits\OrderValidatorsTrait;
use craft\commerce\enums\ContainsPurchasablesMatch;
use craft\commerce\enums\LineItemType;
use craft\commerce\errors\CurrencyException;
use craft\commerce\errors\LineItemNotFoundException;
use craft\commerce\errors\OrderAdjustmentNotFoundException;
use craft\commerce\errors\OrderCompletedException;
use craft\commerce\errors\OrderNumberConflictException;
use craft\commerce\errors\OrderStatusException;
use craft\commerce\events\AddLineItemEvent;
use craft\commerce\events\LineItemEvent;
use craft\commerce\events\OrderLineItemsRefreshEvent;
use craft\commerce\events\OrderNoticeEvent;
use craft\commerce\helpers\Currency;
use craft\commerce\helpers\Order as OrderHelper;
use craft\commerce\models\LineItem;
use craft\commerce\models\OrderAdjustment;
use craft\commerce\models\OrderHistory;
use craft\commerce\models\OrderNotice;
use craft\commerce\models\OrderStatus;
use craft\commerce\models\PaymentSource;
use craft\commerce\models\ShippingMethod;
use craft\commerce\models\ShippingMethodOption;
use craft\commerce\models\Store;
use craft\commerce\models\Transaction;
use craft\commerce\Plugin;
use craft\commerce\records\LineItem as LineItemRecord;
use craft\commerce\records\Order as OrderRecord;
use craft\commerce\records\OrderNotice as OrderNoticeRecord;
use craft\commerce\records\Transaction as TransactionRecord;
use craft\db\Query;
use craft\elements\Address as AddressElement;
use craft\elements\User;
use craft\errors\DeprecationException;
use craft\errors\ElementNotFoundException;
use craft\errors\InvalidElementException;
use craft\errors\MutexException;
use craft\errors\UnsupportedSiteException;
use craft\fields\BaseRelationField;
use craft\helpers\ArrayHelper;
use craft\helpers\Component;
use craft\helpers\Cp;
use craft\helpers\Db;
use craft\helpers\Html;
use craft\helpers\StringHelper;
use craft\helpers\Template;
use craft\helpers\UrlHelper;
use craft\i18n\Locale;
use craft\models\Site;
use DateTime;
use Illuminate\Support\Collection;
use Money\Teller;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Throwable;
use Twig\Markup;
use yii\base\Exception;
use yii\base\InvalidArgumentException;
use yii\base\InvalidCallException;
use yii\base\InvalidConfigException;
use yii\db\StaleObjectException;
use yii\log\Logger;

/**
 * Order or Cart model.
 *
 * @property OrderAdjustment[] $adjustments
 * @property string $email the email for this order
 * @property LineItem[] $lineItems
 * @property AddressElement|null $billingAddress
 * @property AddressElement|null $shippingAddress
 * @property PaymentSource|null $paymentSource
 * @property string $paymentCurrency the payment currency for this order
 * @property string $recalculationMode the mode of recalculation.
 * @property string $origin
 * @property int|null $customerId The order customer ID
 * @property-read bool $activeCart Is the current order the same as the active cart
 * @property-read User|null $customer
 * @property-read Gateway $gateway
 * @property-read OrderStatus $orderStatus
 * @property-read float $outstandingBalance The balance amount to be paid on the Order
 * @property-read ShippingMethodInterface $shippingMethod
 * @property-read User|null $user
 * @property-read OrderAdjustment[] $orderAdjustments
 * @property-read string $pdfUrl the URL to the order’s PDF invoice
 * @property-read float|int $adjustmentSubtotal the total of adjustments made to order
 * @property-read float $adjustmentsTotal
 * @property-read OrderHistory[] $histories order histories
 * @property-read bool $isPaid if the order is paid
 * @property-read bool $isUnpaid if the order is not paid
 * @property-read float $itemTotal
 * @property-read int $itemSubtotal the total of all line item subtotals
 * @property-read bool $isActiveCart the order has the same ID as the current sessions cart
 * @property-read bool $isEmpty the order has no line items with any qty
 * @property-read null|Transaction $lastTransaction The last transaction on the order.
 * @property-read Transaction[] $nestedTransactions transactions for the order that have child transactions set on them
 * @property-read string $paidStatus the order’s paid status
 * @property-read string $paidStatusHtml the order’s paid status as HTML
 * @property-read string $shortNumber
 * @property-read float $totalPaid the total `purchase` and `captured` transactions belonging to this order
 * @property-read float $total
 * @property-read float $totalPrice
 * @property-read int $totalPromotionalAmount the total sale amount
 * @property-read int $totalQty the total number of items
 * @property-read int $totalWeight
 * @property-read string $orderStatusHtml
 * @property-read string $customerLinkHtml
 * @property-read string $adjustmentSubtotalAsCurrency
 * @property-read string $adjustmentsTotalAsCurrency
 * @property-read string $itemSubtotalAsCurrency
 * @property-read string $itemTotalAsCurrency
 * @property-read string $outstandingBalanceAsCurrency
 * @property-read string $totalPaidAsCurrency
 * @property-read string $totalAsCurrency
 * @property-read string $totalPriceAsCurrency
 * @property-read string $totalSaleAmountAsCurrency
 * @property-read string $totalTaxAsCurrency
 * @property-read string $totalTaxIncludedAsCurrency
 * @property-read string $totalShippingCostAsCurrency
 * @property-read string $totalDiscountAsCurrency
 * @property-read string $storedTotalAsCurrency
 * @property-read string $storedTotalPriceAsCurrency
 * @property-read string $storedTotalPaidAsCurrency
 * @property-read string $storedItemTotalAsCurrency
 * @property-read string $storedItemSubtotalAsCurrency
 * @property-read string $storedTotalShippingCostAsCurrency
 * @property-read string $storedTotalDiscountAsCurrency
 * @property-read string $storedTotalTaxAsCurrency
 * @property-read string $storedTotalTaxIncludedAsCurrency
 * @property-read Site|null $orderSite
 * @property null|array|AddressElement $estimatedBillingAddress
 * @property float $totalDiscount
 * @property null|array|AddressElement $estimatedShippingAddress
 * @property float $totalTaxIncluded
 * @property float $totalTax
 * @property float $totalShippingCost
 * @property-read ShippingMethodOption[] $availableShippingMethodOptions
 * @property-read float|int $totalAuthorized
 * @property float $paymentAmount
 * @property-read null|string $loadCartUrl
 * @property-read array $metadata
 * @property-read int $totalCommittedStock
 * @property-read \Money\Teller $teller
 * @property-read float $totalSaleAmount
 * @property-read Transaction[] $transactions
 * @customer Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 2.0
 */
class Order extends Element implements HasStoreInterface
{
    use OrderValidatorsTrait;
    use OrderElementTrait;
    use OrderNoticesTrait;
    use StoreTrait;

    /**
     * Payments exceed order total.
     */
    public const PAID_STATUS_OVERPAID = 'overPaid';

    /**
     * Payments equal order total.
     */
    public const PAID_STATUS_PAID = 'paid';

    /**
     * Payments less than order total.
     */
    public const PAID_STATUS_PARTIAL = 'partial';

    /**
     * Payments total zero on non-free order.
     */
    public const PAID_STATUS_UNPAID = 'unpaid';

    /**
     * Recalculates line items, populates from purchasables, and regenerates adjustments.
     */
    public const RECALCULATION_MODE_ALL = 'all';

    /**
     * Recalculates adjustments only; does not recalculate line items or populate from purchasables.
     */
    public const RECALCULATION_MODE_ADJUSTMENTS_ONLY = 'adjustmentsOnly';

    /**
     * Does not recalculate anything on the order.
     */
    public const RECALCULATION_MODE_NONE = 'none';

    /**
     * Order created from the front end.
     */
    public const ORIGIN_WEB = 'web';

    /**
     * Order created from the control panel.
     */
    public const ORIGIN_CP = 'cp';

    /**
     * Order created by a remote source.
     */
    public const ORIGIN_REMOTE = 'remote';

    /**
     * @event \yii\base\Event The event that is triggered before a new line item has been added to the order.
     *
     * ```php
     * use craft\commerce\elements\Order;
     * use craft\commerce\models\LineItem;
     * use craft\commerce\events\AddLineItemEvent;
     * use yii\base\Event;
     *
     * Event::on(
     *     Order::class,
     *     Order::EVENT_BEFORE_ADD_LINE_ITEM,
     *     function(AddLineItemEvent $event) {
     *         // @var LineItem $lineItem
     *         $lineItem = $event->lineItem;
     *         // @var bool $isNew
     *         $isNew = $event->isNew;
     *         // ...
     *     }
     * );
     * ```
     */
    public const EVENT_BEFORE_ADD_LINE_ITEM = 'beforeAddLineItemToOrder';

    /**
     * @event \yii\base\Event The event that is triggered after a line item has been added to an order.
     *
     * ```php
     * use craft\commerce\elements\Order;
     * use craft\commerce\events\LineItemEvent;
     * use craft\commerce\models\LineItem;
     * use yii\base\Event;
     *
     * Event::on(
     *     Order::class,
     *     Order::EVENT_AFTER_APPLY_ADD_LINE_ITEM,
     *     function(LineItemEvent $event) {
     *         // @var LineItem $lineItem
     *         $lineItem = $event->lineItem;
     *         // @var bool $isNew
     *         $isNew = $event->isNew;
     *         // ...
     *     }
     * );
     * ```
     */
    public const EVENT_AFTER_APPLY_ADD_LINE_ITEM = 'afterApplyAddLineItemToOrder';

    /**
     * @event \yii\base\Event The event that is triggered after a line item has been added to an order.
     *
     * ```php
     * use craft\commerce\elements\Order;
     * use craft\commerce\events\LineItemEvent;
     * use craft\commerce\models\LineItem;
     * use yii\base\Event;
     *
     * Event::on(
     *     Order::class,
     *     Order::EVENT_AFTER_ADD_LINE_ITEM,
     *     function(LineItemEvent $event) {
     *         // @var LineItem $lineItem
     *         $lineItem = $event->lineItem;
     *         // @var bool $isNew
     *         $isNew = $event->isNew;
     *         // ...
     *     }
     * );
     * ```
     */
    public const EVENT_AFTER_ADD_LINE_ITEM = 'afterAddLineItemToOrder';

    /**
     * @event \yii\base\Event The event that is triggered after a line item has been removed from an order.
     *
     * ```php
     * use craft\commerce\elements\Order;
     * use craft\commerce\events\LineItemEvent;
     * use craft\commerce\models\LineItem;
     * use yii\base\Event;
     *
     * Event::on(
     *     Order::class,
     *     Order::EVENT_AFTER_REMOVE_LINE_ITEM,
     *     function(LineItemEvent $event) {
     *         // @var LineItem $lineItem
     *         $lineItem = $event->lineItem;
     *         // @var bool $isNew
     *         $isNew = $event->isNew;
     *         // ...
     *     }
     * );
     * ```
     */
    public const EVENT_AFTER_REMOVE_LINE_ITEM = 'afterRemoveLineItemFromOrder';

    /**
     * @event \yii\base\Event The event that is triggered after a line item has been removed from an order.
     *
     * ```php
     * use craft\commerce\elements\Order;
     * use craft\commerce\events\LineItemEvent;
     * use craft\commerce\models\LineItem;
     * use yii\base\Event;
     *
     * Event::on(
     *     Order::class,
     *     Order::EVENT_AFTER_APPLY_REMOVE_LINE_ITEM,
     *     function(LineItemEvent $event) {
     *         // @var LineItem $lineItem
     *         $lineItem = $event->lineItem;
     *         // @var bool $isNew
     *         $isNew = $event->isNew;
     *         // ...
     *     }
     * );
     * ```
     */
    public const EVENT_AFTER_APPLY_REMOVE_LINE_ITEM = 'afterApplyRemoveLineItemFromOrder';

    /**
     * @event \yii\base\Event The event that is triggered before an order is completed.
     *
     * ```php
     * use craft\commerce\elements\Order;
     * use yii\base\Event;
     *
     * Event::on(
     *     Order::class,
     *     Order::EVENT_BEFORE_COMPLETE_ORDER,
     *     function(Event $event) {
     *         // @var Order $order
     *         $order = $event->sender;
     *         // ...
     *     }
     * );
     * ```
     */
    public const EVENT_BEFORE_COMPLETE_ORDER = 'beforeCompleteOrder';

    /**
     * @event \yii\base\Event The event that is triggered after an order is completed.
     *
     * ```php
     * use craft\commerce\elements\Order;
     * use yii\base\Event;
     *
     * Event::on(
     *     Order::class,
     *     Order::EVENT_AFTER_COMPLETE_ORDER,
     *     function(Event $event) {
     *         // @var Order $order
     *         $order = $event->sender;
     *         // ...
     *     }
     * );
     * ```
     */
    public const EVENT_AFTER_COMPLETE_ORDER = 'afterCompleteOrder';

    /**
     * @event \yii\base\Event The event that is triggered after an order is paid and completed.
     *
     * ```php
     * use craft\commerce\elements\Order;
     * use yii\base\Event;
     *
     * Event::on(
     *     Order::class,
     *     Order::EVENT_AFTER_ORDER_PAID,
     *     function(Event $event) {
     *         // @var Order $order
     *         $order = $event->sender;
     *         // ...
     *     }
     * );
     * ```
     */
    public const EVENT_AFTER_ORDER_PAID = 'afterOrderPaid';

    /**
     * @event \yii\base\Event This event is raised after an order is authorized in full and completed
     *
     * Plugins can get notified after an order is authorized in full and completed
     *
     * ```php
     * use craft\commerce\elements\Order;
     * use yii\base\Event;
     *
     * Event::on(Order::class, Order::EVENT_AFTER_ORDER_AUTHORIZED, function(Event $e) {
     *     // @var Order $order
     *     $order = $e->sender;
     *     // ...
     * });
     * ```
     */
    public const EVENT_AFTER_ORDER_AUTHORIZED = 'afterOrderAuthorized';

    /**
     * @event \yii\base\Event The event that is triggered before a notice has been added to the order.
     *
     * ```php
     * use craft\commerce\elements\Order;
     * use craft\commerce\models\OrderNotice;
     * use craft\commerce\events\OrderNoticeEvent;
     * use yii\base\Event;
     *
     * Event::on(
     *     Order::class,
     *     Order::EVENT_BEFORE_APPLY_ADD_NOTICE,
     *     function(OrderNoticeEvent $event) {
     *         // @var OrderNotice $orderNotice
     *         $orderNotice = $event->orderNotice;
     *         // ...
     *     }
     * );
     * ```
     *
     * @since 4.1.0
     */
    public const EVENT_BEFORE_APPLY_ADD_NOTICE = 'beforeApplyAddNoticeToOrder';

    /**
     * @event \yii\base\Event The event that is triggered before line items are refreshed during recalculation of an order.
     *
     * ```php
     * use craft\commerce\elements\Order;
     * use craft\commerce\events\OrderLineItemsRefreshEvent;
     * use yii\base\Event;
     *
     * Event::on(
     *     Order::class,
     *     Order::EVENT_BEFORE_LINE_ITEMS_REFRESHED,
     *     function(OrderLineItemsRefreshEvent $event) {
     *         $event->lineItems = [];
     *         $event->recalculate = true;
     *         // ...
     *     }
     * );
     * ```
     *
     * @since 5.1.0
     */
    public const EVENT_BEFORE_LINE_ITEMS_REFRESHED = 'beforeLineItemsRefreshed';

    /**
     * @event \yii\base\Event The event that is triggered after line items are refreshed during recalculation of an order.
     *
     * ```php
     * use craft\commerce\elements\Order;
     * use craft\commerce\events\OrderLineItemsRefreshEvent;
     * use yii\base\Event;
     *
     * Event::on(
     *     Order::class,
     *     Order::EVENT_AFTER_LINE_ITEMS_REFRESHED,
     *     function(OrderLineItemsRefreshEvent $event) {
     *         $event->lineItems = [];
     *         $event->recalculate = true;
     *         // ...
     *     }
     * );
     * ```
     *
     * @since 5.1.0
     */
    public const EVENT_AFTER_LINE_ITEMS_REFRESHED = 'afterLineItemsRefreshed';

    /**
     * This is the unique number (hash) generated for the order when it was first created.
     *
     * @var string|null Number
     * ---
     * ```php
     * echo $order->number;
     * ```
     * ```twig
     * {{ order.number }}
     * ```
     */
    public ?string $number = null;

    /**
     * This is the reference number generated once the order was completed.
     * While the order is a cart, this is null.
     *
     * @var string|null Reference
     * ---
     * ```php
     * echo $order->reference;
     * ```
     * ```twig
     * {{ order.reference }}
     * ```
     */
    public ?string $reference = null;

    /**
     * This is the currently applied coupon code.
     *
     * @var string|null Coupon Code
     * ---
     * ```php
     * echo $order->couponCode;
     * ```
     * ```twig
     * {{ order.couponCode }}
     * ```
     */
    public ?string $couponCode = null;

    /**
     * Is this order completed (no longer a cart).
     *
     * @var bool Is completed
     * ---
     * ```php
     * echo $order->isCompleted;
     * ```
     * ```twig
     * {{ order.isCompleted }}
     * ```
     */
    public bool $isCompleted = false;

    /**
     * The date and time this order was completed
     *
     * @var DateTime|null Date ordered
     * ---
     * ```php
     * echo $order->dateOrdered;
     * ```
     * ```twig
     * {{ order.dateOrdered }}
     * ```
     */
    public ?DateTime $dateOrdered = null;

    /**
     * The date and time this order was paid in full.
     *
     * @var DateTime|null Date paid
     * ---
     * ```php
     * echo $order->datePaid;
     * ```
     * ```twig
     * {{ order.datePaid }}
     * ```
     */
    public ?DateTime $datePaid = null;

    /**
     * The date and time this order was first paid in full.
     *
     * @var DateTime|null Date first paid
     * ---
     * ```php
     * echo $order->dateFirstPaid;
     * ```
     * ```twig
     * {{ order.dateFirstPaid }}
     * ```
     */
    public ?DateTime $dateFirstPaid = null;

    /**
     * The date and time this order was authorized in full.
     * This may the same date as datePaid if the order was paid immediately.
     *
     * @var DateTime|null Date authorized
     * ---
     * ```php
     * echo $order->dateAuthorized;
     * ```
     * ```twig
     * {{ order.dateAuthorized }}
     * ```
     */
    public ?DateTime $dateAuthorized = null;

    /**
     * The currency of the order (ISO code)
     *
     * @var string|null Currency
     * ---
     * ```php
     * echo $order->currency;
     * ```
     * ```twig
     * {{ order.currency }}
     * ```
     */
    public ?string $currency = null;

    /**
     * The current gateway ID to identify the gateway the order should use when accepting payments.
     * If the `paymentSourceId` is set on this order, this `gatewayId` will be that belonging to the
     * payment source.
     *
     * @var int|null Gateway ID
     * ---
     * ```php
     * echo $order->gatewayId;
     * ```
     * ```twig
     * {{ order.gatewayId }}
     * ```
     */
    public ?int $gatewayId = null;

    /**
     * The last IP address of the user building the order before it was marked as complete.
     *
     * @var string|null Last IP address
     * ---
     * ```php
     * echo $order->lastIp;
     * ```
     * ```twig
     * {{ order.lastIp }}
     * ```
     */
    public ?string $lastIp = null;

    /**
     * The current message set on the order when having it’s order status being changed.
     *
     * @var string|null message
     * ---
     * ```php
     * echo $order->message;
     * ```
     * ```twig
     * {{ order.message }}
     * ```
     */
    public ?string $message = null;

    /**
     * The current URL the order should return to after successful payment.
     * This is stored on the order as we may be redirected off-site for payments.
     *
     * @var string|null Return URL
     * ---
     * ```php
     * echo $order->returnUrl;
     * ```
     * ```twig
     * {{ order.returnUrl }}
     * ```
     */
    public ?string $returnUrl = null;

    /**
     * The current URL the order should return to if the customer cancels payment off-site.
     * This is stored on the order as we may be redirected off-site for payments.
     *
     * @var string|null Cancel URL
     * ---
     * ```php
     * echo $order->cancelUrl;
     * ```
     * ```twig
     * {{ order.cancelUrl }}
     * ```
     */
    public ?string $cancelUrl = null;

    /**
     * The current order status ID. This will be null if the order is not complete
     * and is still a cart.
     *
     * @var int|null Order status ID
     * ---
     * ```php
     * echo $order->orderStatusId;
     * ```
     * ```twig
     * {{ order.orderStatusId }}
     * ```
     */
    public ?int $orderStatusId = null;

    /**
     * The language the cart was created in.
     *
     * @var string|null The language the order was made in.
     * ---
     * ```php
     * echo $order->orderLanguage;
     * ```
     * ```twig
     * {{ order.orderLanguage }}
     * ```
     */
    public ?string $orderLanguage = null;

    /**
     * The store the order was created in.
     *
     * @var int|null Order store ID
     * ---
     * ```php
     * echo $order->storeId;
     * ```
     * ```twig
     * {{ order.storeId }}
     * ```
     */
    public ?int $storeId = null;

    /**
     * The site the order was created in.
     *
     * @var int|null Order site ID
     * ---
     * ```php
     * echo $order->orderSiteId;
     * ```
     * ```twig
     * {{ order.orderSiteId }}
     * ```
     */
    public ?int $orderSiteId = null;


    /**
     * The origin of the order when it was first created.
     * Values can be 'web', 'cp', or 'api'
     *
     * @var string|null Order origin
     * ---
     * ```php
     * echo $order->origin;
     * ```
     * ```twig
     * {{ order.origin }}
     * ```
     */
    public ?string $origin = null;

    /**
     * The email address that was on the cart when the order was completed.
     * This is only stored for historic data.
     *
     * @var string|null The email address when the order was completed
     * @since 4.2.12
     * ---
     * ```php
     * echo $order->orderCompletedEmail;
     * ```
     * ```twig
     * {{ order.orderCompletedEmail }}
     * ```
     */
    public ?string $orderCompletedEmail = null;

    /**
     * The current billing address ID
     *
     * @var int|null Billing address ID
     * ---
     * ```php
     * echo $order->billingAddressId;
     * ```
     * ```twig
     * {{ order.billingAddressId }}
     * ```
     */
    public ?int $billingAddressId = null;

    /**
     * The current shipping address ID
     *
     * @var int|null Shipping address ID
     * ---
     * ```php
     * echo $order->shippingAddressId;
     * ```
     * ```twig
     * {{ order.shippingAddressId }}
     * ```
     */
    public ?int $shippingAddressId = null;


    /**
     * Whether the shipping address should be made the primary address of the
     * order‘s customer. This is persisted while the order is a cart, and is only used during the
     * update cart request or on order completion and new addresses are being saved.
     *
     * @var bool Make this the customer’s primary shipping address
     * @see \craft\commerce\services\Customers::_saveAddressesFromOrder()
     * ---
     * ```php
     * echo $order->makePrimaryShippingAddress;
     * ```
     * ```twig
     * {{ order.makePrimaryShippingAddress }}
     * ```
     */
    public bool $makePrimaryShippingAddress = false;

    /**
     * Whether the billing address should be made the primary address of the
     * order‘s customer. This is persisted while the order is a cart, and is only used during the
     * update cart request or on order completion and new addresses are being saved.
     *
     * @var bool Make this the customer‘s primary billing address
     * @see \craft\commerce\services\Customers::_saveAddressesFromOrder()
     * ---
     * ```php
     * echo $order->makePrimaryBillingAddress;
     * ```
     * ```twig
     * {{ order.makePrimaryBillingAddress }}
     * ```
     */
    public bool $makePrimaryBillingAddress = false;

    /**
     * Whether the shipping address should be the same address as the order’s
     * billing address. This is not persisted on the order, and is only used during the
     * update order request. Can not be set to `true` at the same time as setting
     * `billingSameAsShipping` to true, or an error will be raised.
     *
     * @var bool Make this the shipping address the same as the billing address
     * ---
     * ```php
     * echo $order->shippingSameAsBilling;
     * ```
     * ```twig
     * {{ order.shippingSameAsBilling }}
     * ```
     */
    public bool $shippingSameAsBilling = false;

    /**
     * Whether the billing address should be the same address as the order’s
     * shipping address. This is not persisted on the order, and is only used during the
     * update order request. Can not be set to `true` at the same time as setting
     * `shippingSameAsBilling` to true, or an error will be raised.
     *
     * @var bool Make this the shipping address the same as the billing address
     * ---
     * ```php
     * echo $order->billingSameAsShipping;
     * ```
     * ```twig
     * {{ order.billingSameAsShipping }}
     * ```
     */
    public bool $billingSameAsShipping = false;

    /**
     * @var int|null Estimated Billing address ID
     * @since 2.2
     */
    public ?int $estimatedBillingAddressId = null;

    /**
     * @var int|null Estimated Shipping address ID
     * @since 2.2
     */
    public ?int $estimatedShippingAddressId = null;

    /**
     * @var int|null The billing address ID that was selected from the customer’s address book,
     * which populated the billing address on the order.
     * @since 4.0
     */
    public ?int $sourceBillingAddressId = null;

    /**
     * @var int|null The shipping address ID that was selected from the customer’s address book,
     * which populated the shipping address on the order.
     * @since 4.0
     */
    public ?int $sourceShippingAddressId = null;

    /**
     * @var bool Whether estimated billing address should be set to the same address as estimated shipping
     * @since 2.2
     */
    public bool $estimatedBillingSameAsShipping = false;

    /**
     * @var string|null Shipping Method Handle
     * @todo Change type to just `string` in Commerce 6.0
     */
    public ?string $shippingMethodHandle = '';

    /**
     * @var string|null Shipping Method Name
     * @since 3.2.0
     */
    public ?string $shippingMethodName = null;

    /**
     * @var int|null Customer’s ID
     */
    private ?int $_customerId = null;

    /**
     * @var bool Whether the customer has been deleted
     */
    private bool $_customerDeleted = false;

    /**
     * Whether the email address on the order should be used to register
     * as a user account when the order is complete.
     *
     * @var bool Register user on order complete
     * ---
     * ```php
     * echo $order->registerUserOnOrderComplete;
     * ```
     * ```twig
     * {{ order.registerUserOnOrderComplete }}
     * ```
     */
    public bool $registerUserOnOrderComplete = false;

    /**
     * Whether the billing address on the order should be saved to the customer's
     * address book when the order is complete.
     *
     * @var bool Save the order's billing address to the customer's address book
     * ---
     * ```php
     * echo $order->saveBillingAddressOnOrderComplete;
     * ```
     * ```twig
     * {{ order.saveBillingAddressOnOrderComplete }}
     * ```
     */
    public bool $saveBillingAddressOnOrderComplete = false;

    /**
     * Whether the shipping address on the order should be saved to the customer's
     * address book when the order is complete.
     *
     * @var bool Save the order's shipping address to the customer's address book
     * ---
     * ```php
     * echo $order->saveShippingAddressOnOrderComplete;
     * ```
     * ```twig
     * {{ order.saveShippingAddressOnOrderComplete }}
     * ```
     */
    public bool $saveShippingAddressOnOrderComplete = false;

    /**
     * The current payment source that should be used to make payments on the
     * order. If this is set, the `gatewayId` will also be set to the related
     * gateway.
     *
     * @var int|null Payment source ID
     * ---
     * ```php
     * echo $order->paymentSourceId;
     * ```
     * ```twig
     * {{ order.paymentSourceId }}
     * ```
     */
    public ?int $paymentSourceId = null;


    /**
     * @var float|null The total price as stored in the database from last retrieval
     * ---
     * ```php
     * echo $order->storedTotalPrice;
     * ```
     * ```twig
     * {{ order.storedTotalPrice }}
     * ```
     */
    public ?float $storedTotalPrice = null;

    /**
     * @var float|null The total as stored in the database from last retrieval
     * ---
     * ```php
     * echo $order->storedTotal;
     * ```
     * ```twig
     * {{ order.storedTotal }}
     * ```
     */
    public ?float $storedTotal = null;

    /**
     * @var float|null The total paid as stored in the database from last retrieval
     * ---
     * ```php
     * echo $order->storedTotalPaid;
     * ```
     * ```twig
     * {{ order.storedTotalPaid }}
     * ```
     */
    public ?float $storedTotalPaid = null;

    /**
     * @var float|null The item total as stored in the database from last retrieval
     * ---
     * ```php
     * echo $order->storedItemTotal;
     * ```
     * ```twig
     * {{ order.storedItemTotal }}
     * ```
     */
    public ?float $storedItemTotal = null;

    /**
     * @var float|null The item subtotal as stored in the database from last retrieval
     * @since 3.2.4
     * ---
     * ```php
     * echo $order->storedItemSubtotal;
     * ```
     * ```twig
     * {{ order.storedItemSubtotal }}
     * ```
     */
    public ?float $storedItemSubtotal = null;

    /**
     * @var float|null The total shipping cost adjustments as stored in the database from last retrieval
     * ---
     * ```php
     * echo $order->storedTotalShippingCost;
     * ```
     * ```twig
     * {{ order.storedTotalShippingCost }}
     * ```
     */
    public ?float $storedTotalShippingCost = null;

    /**
     * @var float|null The total of discount adjustments as stored in the database from last retrieval
     * ---
     * ```php
     * echo $order->storedTotalDiscount;
     * ```
     * ```twig
     * {{ order.storedTotalDiscount }}
     * ```
     */
    public ?float $storedTotalDiscount = null;

    /**
     * @var float|null The total tax adjustments as stored in the database from last retrieval
     * ---
     * ```php
     * echo $order->storedTotalTax;
     * ```
     * ```twig
     * {{ order.storedTotalTax }}
     * ```
     */
    public ?float $storedTotalTax = null;

    /**
     * @var float|null The total tax included  adjustments as stored in the database from last retrieval
     * ---
     * ```php
     * echo $order->storedTotalTaxIncluded;
     * ```
     * ```twig
     * {{ order.storedTotalTaxIncluded }}
     * ```
     */
    public ?float $storedTotalTaxIncluded = null;

    /**
     * @var int|null The total quantity as stored in the database from last retrieval
     * ---
     * ```php
     * echo $order->storedTotalQty;
     * ```
     * ```twig
     * {{ order.storedTotalQty }}
     * ```
     */
    public ?int $storedTotalQty = null;

    /**
     * @var string|null
     * @see Order::setRecalculationMode() To set the current recalculation mode
     * @see Order::getRecalculationMode() To get the current recalculation mode
     * ---
     * ```php
     * echo $order->recalculationMode;
     * ```
     * ```twig
     * {{ order.recalculationMode }}
     * ```
     */
    private ?string $_recalculationMode = null;

    /**
     * @var string|null The order number as it was last loaded or saved, to tell when another request has since changed it.
     */
    private ?string $_savedNumber = null;

    /**
     * @var int|null The gateway payment transaction this instance is recording, so a renumbered order can keep the payment
     */
    private ?int $_paymentTransactionId = null;

    /**
     * @var AddressElement|null
     * @see Order::setShippingAddress() To set the current shipping address
     * @see Order::getShippingAddress() To get the current shipping address
     * ---
     * ```php
     * if ($order->shippingAddress) {
     *     echo $order->shippingAddress->firstName;
     * }
     * ```
     * ```twig
     * {% if order.shippingAddress %}
     *   {{ order.shippingAddress.firstName }}
     * {% endif %}
     * ```
     */
    private ?AddressElement $_shippingAddress = null;

    /**
     * @var AddressElement|null
     * @see Order::setBillingAddress() To set the current billing address
     * @see Order::getBillingAddress() To get the current billing address
     * ---
     * ```php
     * if ($order->billingAddress) {
     *     echo $order->billingAddress->firstName;
     * }
     * ```
     * ```twig
     * {% if order.billingAddress %}
     *   {{ order.billingAddress.firstName }}
     * {% endif %}
     * ```
     */
    private ?AddressElement $_billingAddress = null;

    /**
     * @var AddressElement|null
     * @since 2.2
     */
    private ?AddressElement $_estimatedShippingAddress = null;

    /**
     * @var AddressElement|null
     * @since 2.2
     */
    private ?AddressElement $_estimatedBillingAddress = null;

    /**
     * @var LineItem[]
     * @see Order::setLineItems() To set the order line items
     * @see Order::getLineItems() To get the order line items
     * ---
     * ```php
     * foreach ($order->getLineItems() as $lineItem) {
     *     echo $lineItem->description';
     * }
     * ```
     * ```twig
     * {% for lineItem in order.lineItems %}
     *   {{ lineItem.description }}
     * {% endfor %}
     * ```
     */
    private array $_lineItems;
    private array $_deletingLineItems = [];

    /**
     * @var OrderAdjustment[]|null
     * @see Order::setAdjustments() To set the order adjustments
     * @see Order::setAdjustments() To get the order adjustments
     * ---
     * ```php
     * foreach ($order->getAdjustments() as $adjustment) {
     *     echo $adjustment->amount';
     * }
     * ```
     * ```twig
     * {% for adjustment in order.adjustments %}
     *   {{ adjustment.amount }}
     * {% endfor %}
     * ```
     */
    private ?array $_orderAdjustments = null;

    /**
     * @var string|null
     * @see Order::setPaymentCurrency() To set the payment currency
     * @see Order::getPaymentCurrency() To get the payment currency
     * ---
     * ```php
     * echo $order->paymentCurrency;
     * ```
     * ```twig
     * {{ order.paymentCurrency }}
     * ```
     */
    private ?string $_paymentCurrency = null;

    /**
     * @var Transaction[]|null
     * @see Order::getTransactions()
     * ---
     * ```php
     * echo $order->transactions;
     * ```
     * ```twig
     * {{ order.transactions }}
     * ```
     */
    private ?array $_transactions = null;

    /**
     * @var User|null|false
     * @see Order::getCustomer()
     * @see Order::setCustomer()
     * ---
     * ```php
     * echo $order->customer;
     * ```
     * ```twig
     * {{ order.customer }}
     * ```
     */
    private User|null|false $_customer = null;

    /**
     * @var float|null
     * @see Order::setPaymentAmount() To set the order payment amount
     * @see Order::getPaymentAmount() To get the order payment amount
     * ---
     * ```php
     * echo $order->paymentAmount;
     * ```
     * ```twig
     * {{ order.paymentAmount }}
     * ```
     */
    private ?float $_paymentAmount = null;

    /**
     * Ability to cancel email sending to avoid email even being queued.
     *
     * @var bool
     */
    public bool $suppressEmails = false;

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        if ($this->id) {
            $this->_savedNumber = $this->number;
        }

        if ($this->orderLanguage === null) {
            $this->orderLanguage = Craft::$app->language;
        }

        if ($this->storeId === null) {
            $this->storeId = Plugin::getInstance()->getStores()->getCurrentStore()->id;
        }

        if ($this->orderSiteId === null) {
            $storeSites = $this->getStore()->getSites();
            $primarySite = Craft::$app->getSites()->getPrimarySite();
            // Prefer the Craft primary site if it belongs to this store, otherwise use the first available site
            $this->orderSiteId = $storeSites->firstWhere('id', $primarySite->id)?->id ?? $storeSites->first()->id;
        }

        if ($this->currency === null) {
            $this->currency = $this->getStore()->getCurrency();
        }

        // Better default for carts if the base currency changes (usually only happens in development)
        if (!$this->isCompleted && $this->paymentCurrency && !Plugin::getInstance()->getPaymentCurrencies()->getPaymentCurrencyByIso($this->paymentCurrency, $this->getStore()->id)) {
            $this->paymentCurrency = Plugin::getInstance()->getPaymentCurrencies()->getPrimaryPaymentCurrencyIso($this->getStore()->id);
        }

        if ($this->origin === null) {
            $this->origin = static::ORIGIN_WEB;
        }

        if ($this->_recalculationMode === null) {
            if ($this->isCompleted) {
                $this->setRecalculationMode(self::RECALCULATION_MODE_NONE);
            } else {
                $this->setRecalculationMode(self::RECALCULATION_MODE_ALL);
            }
        }

        parent::init();
    }

    public function behaviors(): array
    {
        $behaviors = parent::behaviors();

        $behaviors['currencyAttributes'] = [
            'class' => CurrencyAttributeBehavior::class,
            'currencyAttributes' => $this->currencyAttributes(),
        ];

        return $behaviors;
    }

    /**
     * @return string
     */
    public static function displayName(): string
    {
        return Craft::t('commerce', 'Order');
    }

    /**
     * @inheritdoc
     */
    public static function lowerDisplayName(): string
    {
        return Craft::t('commerce', 'order');
    }

    /**
     * @inheritdoc
     */
    public static function pluralDisplayName(): string
    {
        return Craft::t('commerce', 'Orders');
    }

    /**
     * @inheritdoc
     */
    public static function pluralLowerDisplayName(): string
    {
        return Craft::t('commerce', 'orders');
    }

    /**
     * @inheritdoc
     */
    public function __toString(): string
    {
        return $this->reference ?: $this->getShortNumber();
    }

    /**
     * @inheritdoc
     */
    public function canSave(User $user): bool
    {
        return parent::canSave($user) || $user->can('commerce-editOrders');
    }

    /**
     * @inheritdoc
     */
    public function canView(User $user): bool
    {
        return parent::canView($user) || $user->can('commerce-manageOrders');
    }

    /**
     * @inheritdoc
     */
    public function canDuplicate(User $user): bool
    {
        return false;
    }

    /**
     * @inheritdoc
     */
    public function canDelete(User $user): bool
    {
        return parent::canDelete($user) || $user->can('commerce-deleteOrders');
    }

    /**
     * @inheritdoc
     */
    public function beforeValidate(): bool
    {
        // Set default gateway if none present and no payment source selected
        if (!$this->gatewayId && !$this->paymentSourceId) {
            $gateways = Plugin::getInstance()->getGateways()->getAllCustomerEnabledGateways();
            if ($gateways->isNotEmpty()) {
                $gateway = $gateways->filter(fn(GatewayInterface $g) => $g->availableForUseWithOrder($this))->first();

                if ($gateway) {
                    $this->gatewayId = $gateway->id;
                }
            }
        }

        // If the gateway ID doesn't exist, just drop it.
        if ($this->gatewayId && !$this->getGateway()) {
            $this->gatewayId = null;
        }

        return parent::beforeValidate();
    }

    /**
     * @inheritdoc
     */
    public function attributes(): array
    {
        $names = parent::attributes();
        $names[] = 'adjustmentSubtotal';
        $names[] = 'adjustmentsTotal';
        $names[] = 'customer';
        $names[] = 'customerId';
        $names[] = 'customerDeleted';
        $names[] = 'paymentCurrency';
        $names[] = 'paymentAmount';
        $names[] = 'isPaid';
        $names[] = 'itemSubtotal';
        $names[] = 'itemTotal';
        $names[] = 'lineItems';
        $names[] = 'orderAdjustments';
        $names[] = 'outstandingBalance';
        $names[] = 'paidStatus';
        $names[] = 'recalculationMode';
        $names[] = 'shortNumber';
        $names[] = 'totalPaid';
        $names[] = 'total';
        $names[] = 'totalPrice';
        $names[] = 'totalQty';
        $names[] = 'totalPromotionalAmount';
        $names[] = 'totalWeight';
        return $names;
    }

    /**
     * The attributes on the order that should be made available as formatted currency.
     */
    public function currencyAttributes(): array
    {
        $attributes = [];
        $attributes[] = 'adjustmentSubtotal';
        $attributes[] = 'adjustmentsTotal';
        $attributes[] = 'itemSubtotal';
        $attributes[] = 'itemTotal';
        $attributes[] = 'outstandingBalance';
        $attributes[] = 'paymentAmount';
        $attributes[] = 'totalPaid';
        $attributes[] = 'total';
        $attributes[] = 'totalPrice';
        $attributes[] = 'totalPromotionalAmount';
        $attributes[] = 'totalTax';
        $attributes[] = 'totalTaxIncluded';
        $attributes[] = 'totalShippingCost';
        $attributes[] = 'totalDiscount';
        $attributes[] = 'storedTotal';
        $attributes[] = 'storedTotalPrice';
        $attributes[] = 'storedTotalPaid';
        $attributes[] = 'storedItemTotal';
        $attributes[] = 'storedItemSubtotal';
        $attributes[] = 'storedTotalShippingCost';
        $attributes[] = 'storedTotalDiscount';
        $attributes[] = 'storedTotalTax';
        $attributes[] = 'storedTotalTaxIncluded';

        return $attributes;
    }

    public function fields(): array
    {
        $fields = parent::fields();

        $datetimeAttributes = Component::datetimeAttributes($this);

        // @todo Commerce 6 - remove this and let the parent handle ISO-8601 serialization; update Vue components
        // (OrderMeta.vue, DateOrderedInput.vue) to parse/format dates from ISO-8601 using the JS Intl API instead.
        foreach ($datetimeAttributes as $attribute) {
            $fields[$attribute] = static function($model, $attribute) {
                if (!empty($model->$attribute)) {
                    $formatter = Craft::$app->getFormatter();

                    return [
                        'date' => $formatter->asDate($model->$attribute, Locale::LENGTH_SHORT),
                        'time' => $formatter->asTime($model->$attribute, Locale::LENGTH_SHORT),
                    ];
                }

                return $model->$attribute;
            };
        }

        $fields['email'] = 'email';
        $fields['paidStatusHtml'] = 'paidStatusHtml';
        $fields['customerLinkHtml'] = 'customerLinkHtml';
        $fields['orderStatusHtml'] = 'orderStatusHtml';
        $fields['totalTax'] = 'totalTax';
        $fields['totalTaxIncluded'] = 'totalTaxIncluded';
        $fields['totalShippingCost'] = 'totalShippingCost';
        $fields['totalDiscount'] = 'totalDiscount';

        // @TODO Remove these deprecated `totalSaleAmount` aliases in Commerce 6.0
        $fields['totalSaleAmount'] = 'totalPromotionalAmount';
        $fields['totalSaleAmountAsCurrency'] = 'totalPromotionalAmountAsCurrency';

        return $fields;
    }

    /**
     * Returns the order's raw datetime attribute values, for use as extra `$variables` when rendering an object
     * template against this order (e.g. the order reference format or a PDF file name format).
     *
     * `fields()` re-serializes datetime attributes into `['date' => ..., 'time' => ...]` arrays for the control
     * panel's Vue components, but `craft\web\View::renderObjectTemplate()` populates its template variables from
     * `fields()` before falling back to raw attributes, so a template like `{{ dateOrdered|date('Y-m-d') }}` would
     * otherwise receive that array instead of a `DateTime` object. `renderObjectTemplate()` won't overwrite
     * variables that are already set, so passing this array in preserves the raw values.
     *
     * @see fields()
     * @see https://github.com/craftcms/commerce/issues/4255
     */
    public function getObjectTemplateVariables(): array
    {
        $variables = [];

        foreach (Component::datetimeAttributes($this) as $attribute) {
            $variables[$attribute] = $this->$attribute;
        }

        return $variables;
    }

    /**
     * @inheritdoc
     */
    public function extraFields(): array
    {
        $names = parent::extraFields();
        $names[] = 'adjustments';
        $names[] = 'availableShippingMethodOptions';
        $names[] = 'billingAddress';
        $names[] = 'customer';
        $names[] = 'estimatedBillingAddress';
        $names[] = 'estimatedShippingAddress';
        $names[] = 'gateway';
        $names[] = 'histories';
        $names[] = 'loadCartUrl';
        $names[] = 'nestedTransactions';
        $names[] = 'adminNotices';
        $names[] = 'notices';
        $names[] = 'orderSite';
        $names[] = 'orderStatus';
        $names[] = 'pdfUrl';
        $names[] = 'shippingAddress';
        $names[] = 'shippingMethod';
        $names[] = 'store';
        $names[] = 'totalCommittedStock';
        $names[] = 'transactions';
        return $names;
    }

    /**
     * @return Teller
     * @throws InvalidConfigException
     * @since 5.3.0
     */
    public function getTeller(): Teller
    {
        return Plugin::getInstance()->getCurrencies()->getTeller($this->currency);
    }

    /**
     * @inheritdoc
     */
    protected function defineRules(): array
    {
        return array_merge(parent::defineRules(), [
            // Address models are valid
            [['billingAddress', 'shippingAddress'], 'validateAddress'],
            [['billingAddress', 'shippingAddress'], 'validateAddressCountry'],

            // Are the addresses both being set to each other.
            [
                ['billingAddress', 'shippingAddress'], 'validateAddressReuse',
                'when' => fn($model) => /** @var Order $model */
                !$model->isCompleted,
            ],

            [['shippingAddress'], 'validateOrganizationTaxIdAsVatId', 'when' => fn(Order $order) => !$order->isCompleted && $order->getStore()->getValidateOrganizationTaxIdAsVatId() && !$order->getStore()->getUseBillingAddressForTax()],
            [['billingAddress'], 'validateOrganizationTaxIdAsVatId', 'when' => fn(Order $order) => !$order->isCompleted && $order->getStore()->getValidateOrganizationTaxIdAsVatId() && $order->getStore()->getUseBillingAddressForTax()],

            // Line items are valid?
            [['lineItems'], 'validateLineItems'],

            // Coupon Code valid?
            [['couponCode'], 'validateCouponCode'],

            [['gatewayId'], 'number', 'integerOnly' => true],
            [['gatewayId'], 'validateGatewayId'],
            [['shippingAddressId'], 'number', 'integerOnly' => true],
            [['billingAddressId'], 'number', 'integerOnly' => true],

            [['paymentCurrency'], 'validatePaymentCurrency'],

            [['paymentSourceId'], 'number', 'integerOnly' => true],
            [['paymentSourceId'], 'validatePaymentSourceId'],
            [['number', 'user', 'customer', 'storeId', 'orderSiteId', 'orderCompletedEmail', 'saveBillingAddressOnOrderComplete', 'saveShippingAddressOnOrderComplete', 'origin'], 'safe'],
        ]);
    }

    /**
     * Automatically set addresses on the order if it's a cart and `autoSetNewCartAddresses` is `true`.
     *
     *
     * @return bool returns true if order is mutated
     * @throws Throwable
     * @throws InvalidElementException
     * @throws UnsupportedSiteException
     * @since 3.4.14
     */
    public function autoSetAddresses(): bool
    {
        if ($this->isCompleted || !$this->getStore()->getAutoSetNewCartAddresses()) {
            return false;
        }

        /** @var User|CustomerBehavior|null $user */
        $user = $this->getCustomer();
        if (!$user) {
            return false;
        }

        $autoSetOccurred = false;

        if (!$this->_shippingAddress && !$this->shippingAddressId && $primaryShippingAddress = $user->getPrimaryShippingAddress()) {
            $this->sourceShippingAddressId = $primaryShippingAddress->id;
            $shippingAddress = Craft::$app->getElements()->duplicateElement($primaryShippingAddress, [
                'owner' => $this,
                'primaryOwner' => $this,
            ]);
            $this->setShippingAddress($shippingAddress);
            $autoSetOccurred = true;
        }

        if (!$this->_billingAddress && !$this->billingAddressId && $primaryBillingAddress = $user->getPrimaryBillingAddress()) {
            $this->sourceBillingAddressId = $primaryBillingAddress->id;
            $billingAddress = Craft::$app->getElements()->duplicateElement($primaryBillingAddress, [
                'owner' => $this,
                'primaryOwner' => $this,
            ]);
            $this->setBillingAddress($billingAddress);
            $autoSetOccurred = true;
        }

        return $autoSetOccurred;
    }

    /**
     * @return bool
     * @throws InvalidConfigException
     * @since 4.2
     */
    public function autoSetPaymentSource(): bool
    {
        if ($this->isCompleted || !$this->getStore()->getAutoSetPaymentSource() || $this->paymentSourceId || $this->gatewayId) {
            return false;
        }

        /** @var User|CustomerBehavior|null $customer */
        $customer = $this->getCustomer();

        // Only set the payment source if there is a customer set and that is it the current user
        if (!$customer || $customer->id !== Craft::$app->getUser()->getIdentity()?->id) {
            return false;
        }

        $paymentSource = $customer->getPrimaryPaymentSource();
        if (!$paymentSource) {
            return false;
        }

        $this->setPaymentSource($paymentSource);
        return true;
    }

    /**
     * Auto set shipping method based on config settings and available options
     *
     * @return bool returns true if order is mutated
     * @since 4.1
     */
    public function autoSetShippingMethod(): bool
    {
        if ($this->shippingMethodHandle || $this->isCompleted || !$this->getStore()->getAutoSetCartShippingMethodOption()) {
            return false;
        }

        $availableMethodOptions = $this->getAvailableShippingMethodOptions();
        if (empty($availableMethodOptions)) {
            return false;
        }

        $this->shippingMethodHandle = ArrayHelper::firstKey($availableMethodOptions);

        return true;
    }

    /**
     * Records a gateway payment transaction that was just saved for the order: updates its paid information for a
     * successful payment, or marks it as complete for a processing one.
     *
     * While it does, a copy of the order whose number another request changed, such as a cart restored at login,
     * keeps the payment and takes the new number, since the payment has already been taken.
     *
     * @param Transaction $transaction
     * @return void
     * @internal
     */
    public function recordPaymentTransaction(Transaction $transaction): void
    {
        $this->_paymentTransactionId = $transaction->id;
        try {
            if ($transaction->status === TransactionRecord::STATUS_SUCCESS) {
                $this->updateOrderPaidInformation();
            } elseif ($transaction->status === TransactionRecord::STATUS_PROCESSING) {
                $this->markAsComplete();
            }
        } finally {
            $this->_paymentTransactionId = null;
        }
    }

    /**
     * Updates the paid status and paid date of the order, and marks as complete if the order is paid or authorized.
     */
    public function updateOrderPaidInformation(): void
    {
        $this->_transactions = null; // clear order's transaction cache

        $paidInFull = !$this->hasOutstandingBalance();
        $authorizedInFull = $this->getTotalAuthorized() >= $this->getTotalPrice();

        $justPaid = $paidInFull && $this->datePaid == null;
        $justAuthorized = $authorizedInFull && $this->dateAuthorized == null;

        $completeTotal = $this->getTeller()->add($this->getTotalAuthorized(), $this->getTotalPaid());
        $canComplete = $this->getTeller()->greaterThan($completeTotal, 0);

        // If it is no longer paid in full, set datePaid to null
        if (!$paidInFull) {
            $this->datePaid = null;
        }

        // If it is no longer authorized in full, set dateAuthorized to null
        if (!$authorizedInFull) {
            $this->dateAuthorized = null;
        }

        // If it was just paid set the date paid to now.
        if ($justPaid) {
            $this->datePaid = new DateTime();
        }

        // If it was just paid and this is the first time, set the date first paid to now.
        if ($justPaid && $this->dateFirstPaid === null) {
            $this->dateFirstPaid = new DateTime();
        }

        // If it was just authorized set the date authorized to now.
        if ($justAuthorized) {
            $this->dateAuthorized = new DateTime();
        }

        // Lock for recalculation
        $originalRecalculationMode = $this->getRecalculationMode();
        $this->setRecalculationMode(self::RECALCULATION_MODE_NONE);

        // Saving the order will update the datePaid as set above and also update the paidStatus.
        Craft::$app->getElements()->saveElement($this, false);

        // If the order is now paid or authorized in full, lets mark it as complete if it has not already been.
        if (!$this->isCompleted) {
            $totalAuthorized = $this->getTotalAuthorized();
            if ($totalAuthorized >= $this->getTotalPrice() || $paidInFull || $canComplete) {
                // We need to remove the payment source from the order now that it's paid
                // This means the order needs new payment details for future payments: https://github.com/craftcms/commerce/issues/891
                // Payment information is still stored in the transactions.
                $this->paymentSourceId = null;

                $this->markAsComplete();
            }
        }

        if ($justPaid && $this->hasEventHandlers(self::EVENT_AFTER_ORDER_PAID)) {
            $this->trigger(self::EVENT_AFTER_ORDER_PAID);
        }

        if ($justAuthorized && $this->hasEventHandlers(self::EVENT_AFTER_ORDER_AUTHORIZED)) {
            $this->trigger(self::EVENT_AFTER_ORDER_AUTHORIZED);
        }

        // Restore the original recalculation mode, unless this call completed the order
        // a completed order must stay locked at `RECALCULATION_MODE_NONE` rather than reverting to its cart mode.
        if (!$this->isCompleted) {
            $this->setRecalculationMode($originalRecalculationMode);
        }
    }

    /**
     * Marks the order as complete and sets the default order status, then saves the order.
     *
     * @throws OrderStatusException
     * @throws Exception
     * @throws Throwable
     * @throws ElementNotFoundException
     */
    public function markAsComplete(): bool
    {
        // Use a mutex to make sure we check the order is not already complete due to a race condition.
        $lockName = 'orderComplete:' . $this->id;
        $mutex = Craft::$app->getMutex();
        if (!$mutex->acquire($lockName, 5)) {
            throw new Exception('Unable to acquire a lock for completion of Order: ' . $this->id);
        }

        // Now that we have a lock, make sure this order is not already completed.
        if ($this->isCompleted) {
            $mutex->release($lockName);
            return true;
        }

        // Try to catch where the order could be marked as completed twice at the same time, and thus cause a race condition.
        $completedInDb = (new Query())
            ->select('id')
            ->from([Table::ORDERS])
            ->where(['isCompleted' => true])
            ->andWhere(['id' => $this->id])
            ->exists();

        if ($completedInDb) {
            $mutex->release($lockName);
            return true;
        }

        $this->isCompleted = true;
        $this->dateOrdered = new DateTime();

        // Reset estimated address relations
        $this->estimatedShippingAddressId = null;
        $this->estimatedBillingAddressId = null;
        $this->orderCompletedEmail = $this->getEmail();

        $orderStatus = Plugin::getInstance()->getOrderStatuses()->getDefaultOrderStatusForOrder($this);

        // If the order status returned was overridden by a plugin, use the configured default order status if they give us a bogus one with no ID.
        if ($orderStatus && $orderStatus->id) {
            $this->orderStatusId = $orderStatus->id;
        } else {
            $mutex->release($lockName);
            throw new OrderStatusException('Could not find a valid default order status.');
        }

        if ($this->reference == null) {
            $referenceTemplate = $this->getStore()->getOrderReferenceFormat();

            try {
                $baseReference = Craft::$app->getView()->renderSandboxedObjectTemplate($referenceTemplate, $this, $this->getObjectTemplateVariables());

                // Check if this reference already exists and append suffix if needed
                $suffix = 0;
                $testReference = $baseReference;

                while (true) {
                    $existingReference = (new Query())
                        ->select('id')
                        ->from([Table::ORDERS])
                        ->where(['reference' => $testReference])
                        ->exists();

                    if (!$existingReference) {
                        // Reference is unique, use it
                        $this->reference = $testReference;
                        break;
                    }

                    // Reference exists, increment suffix and try again
                    $suffix++;
                    $testReference = $baseReference . '-' . $suffix;
                }
            } catch (Throwable $exception) {
                $mutex->release($lockName);
                Craft::error('Unable to generate order completion reference for order ID: ' . $this->id . ', with format: ' . $referenceTemplate . ', error: ' . $exception->getMessage());
                throw $exception;
            }
        }

        // Raising the 'beforeCompleteOrder' event
        if ($this->hasEventHandlers(self::EVENT_BEFORE_COMPLETE_ORDER)) {
            $this->trigger(self::EVENT_BEFORE_COMPLETE_ORDER);
        }

        // Completed orders should no longer recalculate anything by default
        $this->setRecalculationMode(static::RECALCULATION_MODE_NONE);

        $this->clearNotices(); // Customer notices are assessed as being delivered once the customer decides to complete the order.
        $success = Craft::$app->getElements()->saveElement($this, false);

        if (!$success) {
            Craft::error(Craft::t('commerce', 'Could not mark order {number} as complete. Order save failed during order completion with errors: {order}',
                ['number' => $this->number, 'order' => json_encode($this->errors)]), __METHOD__);

            $mutex->release($lockName);
            return false;
        }

        $mutex->release($lockName);

        $this->afterOrderComplete();

        return true;
    }

    /**
     * Called after the order successfully completes
     */
    public function afterOrderComplete(): void
    {
        // Run order complete handlers directly.
        Plugin::getInstance()->getDiscounts()->orderCompleteHandler($this);
        Plugin::getInstance()->getCustomers()->orderCompleteHandler($this);
        Plugin::getInstance()->getInventory()->orderCompleteHandler($this);

        foreach ($this->getLineItems() as $lineItem) {
            Plugin::getInstance()->getLineItems()->orderCompleteHandler($lineItem, $this);
        }

        // Persist any admin notices added by the handlers above.
        $this->_saveNotices();

        // Raising the 'afterCompleteOrder' event
        if ($this->hasEventHandlers(self::EVENT_AFTER_COMPLETE_ORDER)) {
            $this->trigger(self::EVENT_AFTER_COMPLETE_ORDER);
        }
    }

    /**
     * Removes a specific line item from the order.
     */
    public function removeLineItem(LineItem $lineItem): void
    {
        $lineItems = $this->getLineItems();
        foreach ($lineItems as $key => $item) {
            if (($item->id !== null && $lineItem->id == $item->id) || $lineItem === $item) {
                unset($lineItems[$key]);
                $this->setLineItems($lineItems);
            }
        }

        if ($this->hasEventHandlers(self::EVENT_AFTER_REMOVE_LINE_ITEM)) {
            $this->trigger(self::EVENT_AFTER_REMOVE_LINE_ITEM, new LineItemEvent([
                'lineItem' => $lineItem,
            ]));
        }
    }

    /**
     * Adds a line item to the order. Updates the line item if the ID of that line item is already in the cart.
     */
    public function addLineItem(LineItem $lineItem): void
    {
        $lineItems = $this->getLineItems();
        $isNew = ($lineItem->id === null);

        if ($isNew && $this->hasEventHandlers(self::EVENT_BEFORE_ADD_LINE_ITEM)) {
            $lineItemEvent = new AddLineItemEvent(compact('lineItem', 'isNew'));
            $this->trigger(self::EVENT_BEFORE_ADD_LINE_ITEM, $lineItemEvent);

            if (!$lineItemEvent->isValid) {
                return;
            }
        }

        $replaced = false;
        foreach ($lineItems as $key => $item) {
            if ($lineItem->id && $item->id == $lineItem->id) {
                $lineItems[$key] = $lineItem;
                $replaced = true;
            }
        }

        if (!$replaced) {
            array_unshift($lineItems, $lineItem);
        }

        $this->setLineItems($lineItems);

        // Raising the 'afterAddLineItemToOrder' event
        if ($this->hasEventHandlers(self::EVENT_AFTER_ADD_LINE_ITEM)) {
            $this->trigger(self::EVENT_AFTER_ADD_LINE_ITEM, new LineItemEvent([
                'lineItem' => $lineItem,
                'isNew' => !$replaced,
            ]));
        }
    }

    /**
     * Returns any line item with that purchasable
     *
     * @param Purchasable $purchasable
     * @return Collection
     */
    public function lineItemsByPurchasable(Purchasable $purchasable): Collection
    {
        return collect($this->getLineItems())
            ->filter(fn(LineItem $lineItem) => $lineItem->purchasableId == $purchasable->getId());
    }

    /**
     * Gets the recalculation mode of the order
     */
    public function getRecalculationMode(): string
    {
        return $this->_recalculationMode;
    }

    /**
     * Sets the recalculation mode of the order
     */
    public function setRecalculationMode(string $value): void
    {
        $this->_recalculationMode = $value;
    }

    /**
     * Regenerates all adjusters and updates line items, depending on the current recalculationMode
     *
     * @throws Exception
     */
    public function recalculate(): void
    {
        if (!$this->id) {
            throw new InvalidCallException('Do not recalculate an order that has not been saved');
        }

        // create a new before relcalculate event


        if ($this->hasErrors()) {
            Craft::getLogger()->log(Craft::t('commerce', 'Do not call recalculate on the order (Number: {orderNumber}) if errors are present.', ['orderNumber' => $this->number]), Logger::LEVEL_INFO);
            return;
        }

        if ($this->getRecalculationMode() == self::RECALCULATION_MODE_NONE) {
            return;
        }

        if ($this->getRecalculationMode() == self::RECALCULATION_MODE_ALL) {

            // Make sure we set a default shipping method option
            if (!$this->isCompleted && $this->getStore()->getAutoSetCartShippingMethodOption()) {
                $availableMethodOptions = $this->getAvailableShippingMethodOptions();
                if (!$this->shippingMethodHandle || !isset($availableMethodOptions[$this->shippingMethodHandle])) {
                    $this->shippingMethodHandle = ArrayHelper::firstKey($availableMethodOptions);
                }
            }

            if (!$this->shippingMethodHandle) {
                $this->shippingMethodName = null;
            } else {
                $shippingMethod = ArrayHelper::firstWhere($this->getAvailableShippingMethodOptions(), 'handle', $this->shippingMethodHandle);
                if ($shippingMethod) {
                    $this->shippingMethodName = $shippingMethod->getName();
                }
            }

            $recalculateOrder = false;
            if ($this->hasEventHandlers(self::EVENT_BEFORE_LINE_ITEMS_REFRESHED)) {
                $event = new OrderLineItemsRefreshEvent([
                    'lineItems' => $this->getLineItems(),
                    'recalculate' => $recalculateOrder,
                ]);
                $this->trigger(self::EVENT_BEFORE_LINE_ITEMS_REFRESHED, $event);

                $this->setLineItems($event->lineItems);
                $recalculateOrder = $event->recalculate;
            }

            foreach ($this->getLineItems() as $item) {
                $originalSalePrice = $item->getSalePrice();
                $originalSalePriceAsCurrency = $item->salePriceAsCurrency;

                if ($item->refresh()) {
                    if ($originalSalePrice > $item->salePrice) {
                        $message = Craft::t('commerce', 'The price of {description} was reduced from {originalSalePriceAsCurrency} to {newSalePriceAsCurrency}', ['originalSalePriceAsCurrency' => $originalSalePriceAsCurrency, 'newSalePriceAsCurrency' => $item->salePriceAsCurrency, 'description' => $item->getDescription()]);
                        /** @var OrderNotice $notice */
                        $notice = Craft::createObject([
                            'class' => OrderNotice::class,
                            'attributes' => [
                                'type' => 'lineItemSalePriceChanged',
                                'attribute' => "lineItems.$item->id.salePrice",
                                'message' => $message,
                            ],
                        ]);
                        $this->addNotice($notice);
                    }

                    if ($originalSalePrice < $item->salePrice) {
                        $message = Craft::t('commerce', 'The price of {description} increased from {originalSalePriceAsCurrency} to {newSalePriceAsCurrency}', ['originalSalePriceAsCurrency' => $originalSalePriceAsCurrency, 'newSalePriceAsCurrency' => $item->salePriceAsCurrency, 'description' => $item->getDescription()]);
                        /** @var OrderNotice $notice */
                        $notice = Craft::createObject([
                            'class' => OrderNotice::class,
                            'attributes' => [
                                'type' => 'lineItemSalePriceChanged',
                                'attribute' => "lineItems.$item->id.salePrice",
                                'message' => $message,
                            ],
                        ]);
                        $this->addNotice($notice);
                    }
                } else {
                    $message = Craft::t('commerce', '{description} is no longer available.', ['description' => $item->getDescription()]);
                    /** @var OrderNotice $notice */
                    $notice = Craft::createObject([
                        'class' => OrderNotice::class,
                        'attributes' => [
                            'message' => $message,
                            'type' => 'lineItemRemoved',
                            'attribute' => 'lineItems',
                        ],
                    ]);
                    $this->addNotice($notice);
                    $this->removeLineItem($item);
                    $recalculateOrder = true;
                }
            }

            // This is run in a validation, but need to run again incase the options
            // data was changed on population of the line item by a plugin.
            if (OrderHelper::mergeDuplicateLineItems($this)) {
                $recalculateOrder = true;
            }

            if ($this->hasEventHandlers(self::EVENT_AFTER_LINE_ITEMS_REFRESHED)) {
                $event = new OrderLineItemsRefreshEvent([
                    'lineItems' => $this->getLineItems(),
                    'recalculate' => $recalculateOrder,
                ]);
                $this->trigger(self::EVENT_AFTER_LINE_ITEMS_REFRESHED, $event);

                $this->setLineItems($event->lineItems);
                $recalculateOrder = $event->recalculate;
            }

            if ($recalculateOrder) {
                $this->recalculate();
                return;
            }
        }

        if ($this->getRecalculationMode() == self::RECALCULATION_MODE_ALL || $this->getRecalculationMode() == self::RECALCULATION_MODE_ADJUSTMENTS_ONLY) {
            //clear adjustments
            $this->setAdjustments([]);

            foreach (Plugin::getInstance()->getOrderAdjustments()->getAdjusters() as $adjuster) {
                /** @var string|AdjusterInterface $adjuster */
                $adjuster = Craft::createObject($adjuster);
                $adjustments = $adjuster->adjust($this);
                $this->setAdjustments(array_merge($this->getAdjustments(), $adjustments));
            }
        }

        if ($this->getRecalculationMode() == self::RECALCULATION_MODE_ALL) {
            // Since shipping adjusters run on the original price, pre discount, let's recalculate
            // if the currently selected shipping method is now not available after adjustments have run.
            $availableMethodOptions = $this->getAvailableShippingMethodOptions();
            if ($this->shippingMethodHandle && !isset($availableMethodOptions[$this->shippingMethodHandle])) {
                $this->shippingMethodHandle = ArrayHelper::firstKey($availableMethodOptions);
                $message = Craft::t('commerce', 'The previously-selected shipping method is no longer available.');
                $orderNotice = Craft::createObject([
                    'class' => OrderNotice::class,
                    'attributes' => [
                        'type' => 'shippingMethodChanged',
                        'attribute' => 'shippingMethodHandle',
                        'message' => $message,
                    ],
                ]);

                $this->addNotice($orderNotice);
                $this->recalculate();
            }
        }
    }

    /**
     * @return ShippingMethodOption[]
     *
     * @since 3.1
     */
    public function getAvailableShippingMethodOptions(): array
    {
        // Matching will contain the core shipping methods and any plugin dynamically returned shipping methods.
        $methods = Plugin::getInstance()->getShippingMethods()->getMatchingShippingMethods($this);
        $matchingMethodHandles = ArrayHelper::getColumn($methods, fn(ShippingMethodInterface $sm) => $sm->getHandle());

        // Get all regular methods and add them to the list, for use only when the order is complete.
        if ($this->isCompleted) {
            $allShippingMethods = Plugin::getInstance()->getShippingMethods()->getAllShippingMethods($this->storeId)
                ->keyBy(fn(ShippingMethodInterface $sm) => $sm->getHandle())
                ->filter(fn(ShippingMethodInterface $sm) => $sm->getIsEnabled())
                ->all();

            $methods = ArrayHelper::merge($allShippingMethods, $methods);
        }

        $availableShippingMethodOptions = [];

        foreach ($methods as $method) {
            $option = new ShippingMethodOption();

            $storeId = $this->storeId;

            if ($method instanceof ShippingMethod) {
                // @TODO Remove this dateCreated/dateUpdated copy in Commerce 6.0 once ShippingMethodOption no longer exposes those attributes
                foreach (['dateCreated', 'dateUpdated'] as $attribute) {
                    $option->$attribute = $method->$attribute;
                }

                if ($method->storeId !== $storeId) {
                    continue;
                }
            }

            $matchesOrder = ArrayHelper::isIn($method->getHandle(), $matchingMethodHandles);
            $option->setOrder($this);
            $option->enabled = $method->getIsEnabled();
            $option->id = $method->getId();
            $option->name = $method->getName();
            $option->handle = $method->getHandle();
            $option->matchesOrder = $matchesOrder;
            $option->price = $matchesOrder ? $method->getPriceForOrder($this) : 0;
            $option->shippingMethod = $method;
            $option->storeId = $storeId;

            // Add all methods if completed, and only the matching methods when it is not completed.
            if ($this->isCompleted || $option->matchesOrder) {
                $availableShippingMethodOptions[$option->handle] = $option;
            }
        }

        return $availableShippingMethodOptions;
    }

    /**
     * @return Collection
     * @throws DeprecationException
     * @throws InvalidConfigException
     * @since 5.5
     */
    public function getAvailableGateways(): Collection
    {
        return Plugin::getInstance()->getGateways()->getAllCustomerEnabledGatewaysAndAvailableForUseWithOrder($this);
    }

    /**
     * @inheritdoc
     */
    public function beforeSave(bool $isNew): bool
    {
        // An order can never be un-completed. If this instance is stale (loaded as a cart before another request
        // completed the order), saving it would overwrite `isCompleted`, `orderStatusId` and `paidStatus`
        // and wipe the completed state. See: https://github.com/craftcms/commerce/issues/4398
        if (!$isNew && $this->id && !$this->isCompleted) {
            $completedInDb = (new Query())
                ->from([Table::ORDERS])
                ->where(['id' => $this->id, 'isCompleted' => true])
                ->exists();

            if ($completedInDb) {
                Craft::warning("Refusing to save a stale, incomplete copy of order $this->number that is already completed.", __METHOD__);
                return false;
            }
        }

        return parent::beforeSave($isNew);
    }

    /**
     * Whether this instance is an incomplete copy of an order that is completed in the database.
     *
     * When called inside the save transaction this must be a locking read: a plain read would use the transaction's
     * snapshot, which can predate the commit of the request that completed the order.
     */
    private function _isStaleIncompleteCopy(): bool
    {
        if ($this->isCompleted || !$this->id) {
            return false;
        }

        $db = Craft::$app->getDb();
        $sql = $db->getQueryBuilder()->build(
            (new Query())->select(['isCompleted'])->from([Table::ORDERS])->where(['id' => $this->id]),
        );
        $forUpdate = $db->getTransaction() !== null ? ' FOR UPDATE' : '';

        return (bool)$db->createCommand($sql[0] . $forUpdate, $sql[1])->queryScalar();
    }

    /**
     * Returns the order’s number in the database if another request has changed it since this instance was loaded,
     * such as when a customer logging in restores the cart.
     *
     * Like `_isStaleIncompleteCopy()`, this must be a locking read inside the save transaction.
     */
    private function _numberChangedByAnotherRequest(): ?string
    {
        if (!$this->id || $this->number !== $this->_savedNumber) {
            return null;
        }

        $db = Craft::$app->getDb();
        $sql = $db->getQueryBuilder()->build(
            (new Query())->select(['number'])->from([Table::ORDERS])->where(['id' => $this->id]),
        );
        $forUpdate = $db->getTransaction() !== null ? ' FOR UPDATE' : '';
        $number = $db->createCommand($sql[0] . $forUpdate, $sql[1])->queryScalar();

        return is_string($number) && $number !== $this->number ? $number : null;
    }

    /**
     * Whether this instance is recording a purchase, authorization, or capture of the order that succeeded or is processing.
     */
    private function _isRecordingPaymentTransaction(): bool
    {
        if ($this->_paymentTransactionId === null) {
            return false;
        }

        return (new Query())
            ->from([Table::TRANSACTIONS])
            ->where([
                'id' => $this->_paymentTransactionId,
                'orderId' => $this->id,
                'type' => [TransactionRecord::TYPE_PURCHASE, TransactionRecord::TYPE_AUTHORIZE, TransactionRecord::TYPE_CAPTURE],
                'status' => [TransactionRecord::STATUS_SUCCESS, TransactionRecord::STATUS_PROCESSING],
            ])
            ->exists();
    }

    /**
     * Whether a different order already has this order’s number.
     *
     * Must be a locking read when called inside the save transaction: a plain read would use the transaction’s snapshot,
     * which can predate the commit of the request that saved the other order.
     */
    private function _isOrderNumberTakenByAnotherOrder(): bool
    {
        $db = Craft::$app->getDb();
        $sql = $db->getQueryBuilder()->build(
            (new Query())->select(['id'])->from([Table::ORDERS])->where(['and', ['number' => $this->number], ['not', ['id' => $this->id]]]),
        );
        $forUpdate = $db->getTransaction() !== null ? ' FOR UPDATE' : '';

        return $db->createCommand($sql[0] . $forUpdate, $sql[1])->queryScalar() !== false;
    }

    /**
     * @inheritdoc
     */
    public function afterSave(bool $isNew): void
    {
        $lockKey = "order-after-save:$this->number";
        $mutex = Craft::$app->getMutex();
        if (!$mutex->acquire($lockKey, 15)) {
            throw new MutexException($lockKey, 'Could not acquire a lock to save the order.');
        }

        try {
            // `beforeSave()` runs before the save transaction and without a lock, so the order may have been completed
            // by another request since it was checked. Recheck using a row lock held until the transaction commits.
            // See: https://github.com/craftcms/commerce/issues/4450
            if (!$isNew && $this->_isStaleIncompleteCopy()) {
                Craft::warning("Refusing to save a stale, incomplete copy of order $this->number that was completed during the save.", __METHOD__);
                throw new OrderCompletedException("Order $this->number was completed by another request.");
            }

            // Saving a copy that still has the old number would put it back, and with it the access of whoever knew it
            if (!$isNew && ($currentNumber = $this->_numberChangedByAnotherRequest()) !== null) {
                // Only the instance recording a payment a gateway took or is processing keeps the order. Free orders,
                // checkout without payment, and other requests' saves have nothing to keep, so they're rejected
                // rather than learning the new number.
                if (!$this->_isRecordingPaymentTransaction()) {
                    Craft::warning("Refusing to save a stale copy of order $this->number that was renumbered during the save.", __METHOD__);
                    throw new OrderCompletedException("Order $this->number was renumbered by another request.");
                }

                // The payment has already been taken or is processing, so keep it with the new number
                $this->number = $currentNumber;
            }

            // Another request may have saved a new order with this number while this one waited for the lock.
            // The unique index would reject the insert, but fail early with an exception callers can handle.
            // An order without a number can't conflict: the unique index allows multiple NULLs.
            if ($isNew && $this->number !== null && $this->_isOrderNumberTakenByAnotherOrder()) {
                throw new OrderNumberConflictException($this->number);
            }

            // Make sure addresses are set before recalculation so that on the next page load
            // the correct adjustments and totals are shown
            if ($this->shippingSameAsBilling) {
                $this->setShippingAddress($this->getBillingAddress());
            }

            if ($this->billingSameAsShipping) {
                $this->setBillingAddress($this->getShippingAddress());
            }

            // @TODO Move recalculate() out of afterSave(); saving should not implicitly recalculate, and the always-recalc-on-save-when-incomplete behavior should be opt-in #COM-40
            $this->recalculate();

            if (!$isNew) {
                $orderRecord = OrderRecord::findOne($this->id);

                if (!$orderRecord) {
                    throw new Exception('Invalid order ID: ' . $this->id);
                }
            } else {
                $orderRecord = new OrderRecord();
                $orderRecord->id = $this->id;
            }

            $oldStatusId = $orderRecord->orderStatusId;
            $wasCompleted = (bool)$orderRecord->isCompleted;

            $orderRecord->storeId = $this->storeId ?? Plugin::getInstance()->getStores()->getCurrentStore()->id;
            $orderRecord->number = $this->number;
            $orderRecord->reference = $this->reference;
            $orderRecord->itemTotal = $this->getItemTotal();
            $orderRecord->itemSubtotal = $this->getItemSubtotal();
            $orderRecord->email = $this->getEmail() ?: '';
            $orderRecord->orderCompletedEmail = $this->orderCompletedEmail;
            $orderRecord->isCompleted = $this->isCompleted;

            $dateOrdered = $this->dateOrdered;
            if (!$dateOrdered && $orderRecord->isCompleted) {
                $dateOrdered = Db::prepareDateForDb(new DateTime());
            }
            $orderRecord->dateOrdered = $dateOrdered;

            $orderRecord->datePaid = $this->datePaid ?: null;
            $orderRecord->dateFirstPaid = $this->dateFirstPaid ?: null;
            $orderRecord->dateAuthorized = $this->dateAuthorized ?: null;
            $orderRecord->shippingMethodHandle = $this->shippingMethodHandle ?? '';
            $orderRecord->shippingMethodName = $this->shippingMethodName ?? '';
            $orderRecord->paymentSourceId = $this->getPaymentSource() ? $this->getPaymentSource()->id : null;
            $orderRecord->gatewayId = $this->gatewayId;
            $orderRecord->orderStatusId = $this->orderStatusId;
            $orderRecord->couponCode = $this->couponCode;
            $orderRecord->total = $this->getTotal();
            $orderRecord->totalPrice = $this->getTotalPrice();
            $orderRecord->totalPaid = $this->getTotalPaid();
            $orderRecord->totalDiscount = $this->getTotalDiscount();
            $orderRecord->totalShippingCost = $this->getTotalShippingCost();
            $orderRecord->totalTax = $this->getTotalTax();
            $orderRecord->totalTaxIncluded = $this->getTotalTaxIncluded();
            $orderRecord->totalQty = $this->getTotalQty();
            $orderRecord->totalWeight = $this->getTotalWeight();
            $orderRecord->currency = $this->currency;
            $orderRecord->lastIp = $this->lastIp;
            $orderRecord->orderLanguage = $this->orderLanguage;
            $orderRecord->orderSiteId = $this->orderSiteId;
            $orderRecord->origin = $this->origin;
            $orderRecord->paymentCurrency = $this->paymentCurrency;
            $orderRecord->customerId = $this->getCustomerId();
            $orderRecord->customerDeleted = $this->getCustomerDeleted();
            $orderRecord->registerUserOnOrderComplete = $this->registerUserOnOrderComplete;
            $orderRecord->saveBillingAddressOnOrderComplete = $this->saveBillingAddressOnOrderComplete;
            $orderRecord->saveShippingAddressOnOrderComplete = $this->saveShippingAddressOnOrderComplete;
            $orderRecord->returnUrl = $this->returnUrl;
            $orderRecord->cancelUrl = $this->cancelUrl;
            $orderRecord->message = $this->message;
            $orderRecord->paidStatus = $this->getPaidStatus();
            $orderRecord->recalculationMode = $this->getRecalculationMode();
            $orderRecord->sourceShippingAddressId = $this->sourceShippingAddressId;
            $orderRecord->sourceBillingAddressId = $this->sourceBillingAddressId;
            $orderRecord->makePrimaryShippingAddress = $this->makePrimaryShippingAddress;
            $orderRecord->makePrimaryBillingAddress = $this->makePrimaryBillingAddress;

            // We want to always have the same date as the element table, based on the logic for updating these in the element service i.e resaving
            $orderRecord->dateUpdated = $this->dateUpdated;
            $orderRecord->dateCreated = $this->dateCreated;

            $currentUser = Craft::$app->getUser()->getIdentity();
            $currentUserIsCustomer = ($currentUser && $this->getCustomer() && $currentUser->id == $this->getCustomer()->id);

            if ($shippingAddress = $this->getShippingAddress()) {
                // If we only set the owner ID an element query will be triggered. If this is a brand-new order we will encounter an error
                // This is because the order record has not been saved.
                // We can avoid this by simply fully setting the owner on the address element. This is also a performance optimisation to avoid an extra query.
                $shippingAddress->setPrimaryOwner($this); // Always ensure the address is owned by the order
                $shippingAddress->title = Craft::t('commerce', 'Shipping Address'); // Ensure the address is labelled correctly
                Craft::$app->getElements()->saveElement($shippingAddress, false);
                $orderRecord->shippingAddressId = $shippingAddress->id;
                $this->setShippingAddress($shippingAddress);
                // Set primary shipping if asked
                if ($this->makePrimaryShippingAddress && $currentUserIsCustomer && $this->sourceShippingAddressId) {
                    Plugin::getInstance()->getCustomers()->savePrimaryShippingAddressId($this->getCustomer(), $this->sourceShippingAddressId);
                }
            } else {
                $orderRecord->shippingAddressId = null;
                $this->setShippingAddress(null);
            }

            if ($billingAddress = $this->getBillingAddress()) {
                // If these were set to the same address element, we don't want the same address IDs
                if ($shippingAddress && $billingAddress->id == $shippingAddress->id) {
                    $billingAddress = Craft::$app->getElements()->duplicateElement($billingAddress,
                        ['owner' => $this, 'title' => Craft::t('commerce', 'Billing Address')]);
                } else {
                    // If we only set the owner ID an element query will be triggered. If this is a brand-new order we will encounter an error
                    // This is because the order record has not been saved.
                    // We can avoid this by simply fully setting the owner on the address element. This is also a performance optimisation to avoid an extra query.
                    $billingAddress->setOwner($this); // Always ensure the address is owned by the order
                    $billingAddress->title = Craft::t('commerce', 'Billing Address'); // Ensure the address is labelled correctly
                    Craft::$app->getElements()->saveElement($billingAddress, false);
                }

                $orderRecord->billingAddressId = $billingAddress->id;
                $this->setBillingAddress($billingAddress);
                // Set primary billing if asked
                if ($this->makePrimaryBillingAddress && $currentUserIsCustomer && $this->sourceBillingAddressId) {
                    Plugin::getInstance()->getCustomers()->savePrimaryBillingAddressId($this->getCustomer(), $this->sourceBillingAddressId);
                }
            } else {
                $orderRecord->billingAddressId = null;
                $this->setBillingAddress(null);
            }

            if ($estimatedShippingAddress = $this->getEstimatedShippingAddress()) {
                // If we only set the owner ID an element query will be triggered. If this is a brand-new order we will encounter an error
                // This is because the order record has not been saved.
                // We can avoid this by simply fully setting the owner on the address element. This is also a performance optimisation to avoid an extra query.
                $estimatedShippingAddress->setPrimaryOwner($this); // Always ensure the address is owned by the order
                Craft::$app->getElements()->saveElement($estimatedShippingAddress, false);
                $orderRecord->estimatedShippingAddressId = $estimatedShippingAddress->id;
                $this->setEstimatedShippingAddress($estimatedShippingAddress);

                // If estimate billing same as shipping set it here
                if ($this->estimatedBillingSameAsShipping) {
                    $orderRecord->estimatedBillingAddressId = $estimatedShippingAddress->id;
                    $this->setEstimatedBillingAddress($estimatedShippingAddress);
                }
            }

            if (!$this->estimatedBillingSameAsShipping && $estimatedBillingAddress = $this->getEstimatedBillingAddress()) {
                // If we only set the owner ID an element query will be triggered. If this is a brand-new order we will encounter an error
                // This is because the order record has not been saved.
                // We can avoid this by simply fully setting the owner on the address element. This is also a performance optimisation to avoid an extra query.
                $estimatedBillingAddress->setOwner($this); // Always ensure the address is owned by the order
                Craft::$app->getElements()->saveElement($estimatedBillingAddress, false);
                $orderRecord->estimatedBillingAddressId = $estimatedBillingAddress->id;
                $this->setEstimatedBillingAddress($estimatedBillingAddress);
            }

            $orderRecord->save(false);

            if (
                $orderRecord->isCompleted &&
                (!$wasCompleted || $oldStatusId != $orderRecord->orderStatusId)
            ) {
                Plugin::getInstance()->getOrderStatuses()->invalidateOrderCountByStatus($orderRecord->storeId);
            }

            $this->_saveAdjustments();
            $this->_saveLineItems();
            $this->_saveNotices();
            $this->_deleteOrphanedOrderAddresses();
            $this->_savedNumber = $this->number;
        } catch (Exception $exception) {
            $mutex->release($lockKey);
            throw $exception;
        }

        $mutex->release($lockKey);

        // We can do this after the lock
        $this->_saveOrderHistory($oldStatusId, $orderRecord->orderStatusId);

        parent::afterSave($isNew);
    }

    public function getShortNumber(): string
    {
        return substr($this->number, 0, 7);
    }

    /**
     * @inheritdoc
     */
    public function getLink(?string $title = null, array $options = []): ?Markup
    {
        if ($title) {
            $options['title'] = $title;
        }

        $title = $title ?: ($this->reference ?: $this->getShortNumber());
        $link = Html::a($title, $this->getCpEditUrl(), $options);

        return Template::raw($link);
    }

    /**
     * @inheritdoc
     */
    public function getCpEditUrl(): ?string
    {
        return UrlHelper::cpUrl('commerce/orders/' . $this->id);
    }

    /**
     * Returns the URL to the order's PDF invoice.
     *
     * @param string|null $option The option that should be available to the PDF template (e.g. "receipt")
     * @param string|null $pdfHandle The handle of the PDF to use. If none is passed the default PDF is used.
     * @param bool $inline Whether the PDF should be displayed inline in the browser (default: false)
     * @return string The URL to the order's PDF invoice with a secure token
     */
    public function getPdfUrl(string $option = null, string $pdfHandle = null, bool $inline = false): string
    {
        return Plugin::getInstance()->getPdfs()->getPdfUrl($this, $option, $pdfHandle, $inline);
    }

    /**
     * Returns the URL to the cart's load action url with a secure token.
     *
     * @return string|null The URL to the order's load cart URL, or null if the cart is an order
     * @noinspection PhpUnused
     */
    public function getLoadCartUrl(): ?string
    {
        if ($this->isCompleted) {
            return null;
        }

        return Plugin::getInstance()->getCarts()->getLoadCartUrl($this);
    }

    /**
     * Returns the order customer ID.
     *
     * @return int|null
     * @since 4.0.0
     */
    public function getCustomerId(): ?int
    {
        return $this->_customerId;
    }

    /**
     * Sets the order customer ID.
     *
     * @param int|int[]|null $customerId
     * @since 4.0.0
     */
    public function setCustomerId(mixed $customerId): void
    {
        if (is_array($customerId)) {
            $this->_customerId = reset($customerId) ?: null;
        } else {
            $this->_customerId = $customerId;
        }

        $this->_customer = null;
    }

    /**
     * @return bool
     * @since 5.7.0
     */
    public function getCustomerDeleted(): bool
    {
        return $this->_customerDeleted && !$this->getCustomerId();
    }

    /**
     * @param bool $customerDeleted
     * @return void
     * @since 5.7.0
     */
    public function setCustomerDeleted(bool $customerDeleted): void
    {
        $this->_customerDeleted = $customerDeleted;
    }

    /**
     * Returns the order's customer.
     *
     * ---
     * ```php
     * $customer = $order->customer;
     * ```
     * ```twig
     * <p>By {{ order.customer.name }}</p>
     * ```
     *
     * @return User|null
     */
    public function getCustomer(): ?User
    {
        if (!isset($this->_customer)) {
            if (!$this->getCustomerId()) {
                return null;
            }

            if (($this->_customer = Craft::$app->getUsers()->getUserById($this->getCustomerId())) === null) {
                $this->_customer = false;
            }
        }

        return $this->_customer ?: null;
    }

    /**
     * Sets the order's customer.
     *
     * @param User|null $customer
     */
    public function setCustomer(?User $customer = null): void
    {
        $this->_customer = $customer;
        if ($this->_customer) {
            $this->_customerId = $this->_customer->id;
        } else {
            $this->_customerId = null;
        }
    }

    /**
     * @deprecated in 4.0.0. Use [[getCustomer()]] instead.
     */
    public function getUser(): ?User
    {
        Craft::$app->getDeprecator()->log('Order::getUser()', 'The `Order::getUser()` is deprecated, use `Order::getCustomer()` instead.');
        return $this->getCustomer();
    }

    /**
     * Sets the orders user based on the email address provided.
     *
     * @param string|null $email
     * @throws Exception
     * @deprecated in 4.3.0. Use [[setCustomer()]] instead.
     */
    public function setEmail(?string $email): void
    {
        Craft::$app->getDeprecator()->log(__METHOD__, '`Order::setEmail()` has been deprecated use `Order::setCustomer()` instead.');
        if (!$email) {
            $this->_customer = null;
            $this->_customerId = null;
            return;
        }

        if ($this->_customer && $this->_customer->email === $email) {
            return;
        }

        $user = Craft::$app->getUsers()->ensureUserByEmail($email);
        $this->setCustomer($user);
    }

    /**
     * Returns the email for this order. Will always be the customer's email if they exist.
     * @return string|null
     */
    public function getEmail(): ?string
    {
        return $this->getCustomer()?->email ?? $this->email ?? null;
    }

    /**
     * Returns a masked version of the email for this order.
     *
     * @param $length
     * @return string
     */
    public function getMaskedEmail(): string
    {
        if ($email = $this->getEmail()) {
            return $this->_maskEmail($email);
        }

        return '';
    }

    private function _maskEmail($email, $minLength = 3, $maxLength = 10, $mask = "***")
    {
        $atPos = strrpos($email, "@");
        $name = substr($email, 0, $atPos);
        $len = strlen($name);
        $domain = substr($email, $atPos);

        if (($len / 2) < $maxLength) {
            $maxLength = ($len / 2);
        }

        $shortenedEmail = (($len > $minLength) ? substr($name, 0, $maxLength) : "");
        return "{$shortenedEmail}{$mask}{$domain}";
    }

    /**
     * @return bool
     */
    public function getIsPaid(): bool
    {
        return !$this->hasOutstandingBalance() && $this->isCompleted;
    }

    /**
     * @noinspection PhpUnused
     */
    public function getIsUnpaid(): bool
    {
        return $this->hasOutstandingBalance();
    }

    /**
     * Returns the paymentAmount for this order.
     *
     * @throws CurrencyException
     */
    public function getPaymentAmount(): float
    {
        $paymentAmount = $this->getOutstandingBalance();

        // Only convert if we have differing currencies
        if ($this->currency !== $this->getPaymentCurrency()) {
            $teller = $this->getTeller();
            $tellerTo = Plugin::getInstance()->getCurrencies()->getTeller($this->getPaymentCurrency());
            $outstandingBalanceAmount = $teller->convertToMoney($this->getOutstandingBalance());
            $outstandingBalanceInPaymentCurrency = Plugin::getInstance()->getPaymentCurrencies()->convertAmount($outstandingBalanceAmount, $this->getPaymentCurrency(), $this->getStore()->id);

            $paymentAmount = (float)$tellerTo->convertToString($outstandingBalanceInPaymentCurrency);
        }

        if (isset($this->_paymentAmount) && $this->_paymentAmount >= 0 && $this->_paymentAmount <= $paymentAmount) {
            return $this->_paymentAmount;
        }

        return $paymentAmount;
    }

    /**
     * Sets the order's payment amount in the order's currency. This amount is not persisted.
     * This will remain null if set to zero or a negative number.
     *
     * @throws CurrencyException
     * @throws InvalidConfigException
     */
    public function setPaymentAmount(float $amount): void
    {
        $paymentCurrency = Plugin::getInstance()->getPaymentCurrencies()->getPaymentCurrencyByIso($this->getPaymentCurrency(), $this->getStore()->id);
        $amount = Currency::round($amount, $paymentCurrency);

        if ($amount > 0) {
            $this->_paymentAmount = $amount;
        }
    }

    /**
     * Returns whether the payment amount currently set is a partial amount of the order's outstanding balance.
     *
     * @throws CurrencyException
     * @throws InvalidConfigException
     * @since 3.4.10
     */
    public function isPaymentAmountPartial(): bool
    {
        $paymentAmountInPrimaryCurrency = $this->getPaymentAmount();

        // Only convert if we have differing currencies
        if ($this->currency !== $this->getPaymentCurrency()) {
            $tellerFrom = Plugin::getInstance()->getCurrencies()->getTeller($this->getPaymentCurrency());
            $paymentAmount = $tellerFrom->convertToMoney($paymentAmountInPrimaryCurrency);
            $paymentAmountInOrderCurrency = Plugin::getInstance()->getPaymentCurrencies()->convertAmount($paymentAmount, $this->currency, $this->getStore()->id);

            $paymentAmountInPrimaryCurrency = (float)$this->getTeller()->convertToString($paymentAmountInOrderCurrency);
        }

        return $paymentAmountInPrimaryCurrency < $this->getOutstandingBalance();
    }

    /**
     * What is the status of the orders payment
     */
    public function getPaidStatus(): string
    {
        if ($this->getIsPaid() &&
            $this->getTeller()->greaterThan($this->getTotalPrice(), 0) &&
            $this->getTeller()->greaterThan($this->getTotalPaid(), $this->getTotalPrice())
        ) {
            return self::PAID_STATUS_OVERPAID;
        }

        if ($this->getIsPaid()) {
            return self::PAID_STATUS_PAID;
        }

        if ($this->getTeller()->greaterThan($this->getTotalPaid(), 0)) {
            return self::PAID_STATUS_PARTIAL;
        }

        return self::PAID_STATUS_UNPAID;
    }

    /**
     * Customer represented as HTML
     * Customer User link represented as HTML
     *
     * @return string
     * @since 3.0
     */
    public function getCustomerLinkHtml(): string
    {
        $html = '';
        if ($user = $this->getCustomer()) {
            $email = Html::encode($user->email);
            $html = Html::tag('a', $email, ['href' => $user->getCpEditUrl()]);
        }

        return $html;
    }

    /**
     * @return string
     * @throws InvalidConfigException
     */
    public function getOrderStatusHtml(): string
    {
        if ($status = $this->getOrderStatus()) {
            return $status->getLabelHtml();
        }

        return '';
    }

    /**
     * Paid status represented as HTML
     */
    public function getPaidStatusHtml(): string
    {
        return match ($this->getPaidStatus()) {
            self::PAID_STATUS_OVERPAID => Cp::statusLabelHtml(['color' => 'blue', 'label' => Craft::t('commerce', 'Overpaid')]),
            self::PAID_STATUS_PAID => Cp::statusLabelHtml(['color' => 'green', 'label' => Craft::t('commerce', 'Paid')]),
            self::PAID_STATUS_PARTIAL => Cp::statusLabelHtml(['color' => 'orange', 'label' => Craft::t('commerce', 'Partial')]),
            self::PAID_STATUS_UNPAID => Cp::statusLabelHtml(['color' => 'red', 'label' => Craft::t('commerce', 'Unpaid')]),
            default => '',
        };
    }

    /**
     * Returns the raw total of the order, which is the total of all line items and adjustments. This number can be negative, so it is not the price of the order.
     *
     * @see Order::getTotalPrice() The actual total price of the order.
     *
     */
    public function getTotal(): float
    {
        $itemSubtotal = $this->getItemSubtotal();
        $adjustmentsTotal = $this->getAdjustmentsTotal();
        return (float)$this->getTeller()->add($itemSubtotal, $adjustmentsTotal);
    }

    /**
     * Get the total price of the order, whose minimum value is enforced by the configured {@link Store::getMinimumTotalPriceStrategy() strategy set for minimum total price}.
     */
    public function getTotalPrice(): float
    {
        $total = (float)$this->getTeller()->add($this->getItemSubtotal(), $this->getAdjustmentsTotal());
        // Don't get the pre-rounded total.
        $strategy = $this->getStore()->getMinimumTotalPriceStrategy();

        if ($strategy === Store::MINIMUM_TOTAL_PRICE_STRATEGY_ZERO) {
            return (float)$this->getTeller()->max(0, $total);
        }

        if ($strategy === Store::MINIMUM_TOTAL_PRICE_STRATEGY_SHIPPING) {
            return (float)$this->getTeller()->max($this->getTotalShippingCost(), $total);
        }

        return $total;
    }

    public function getItemTotal(): float
    {
        $total = 0;
        $teller = $this->getTeller();
        foreach ($this->getLineItems() as $lineItem) {
            $total = (float)$teller->add($total, $lineItem->getTotal());
        }

        return $total;
    }

    /**
     * @since 3.4
     */
    public function hasShippableItems(): bool
    {
        foreach ($this->getLineItems() as $item) {
            if ($item->getIsShippable()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the difference between the order amount and amount paid.
     *
     * @return float The outstanding balance.
     */
    public function getOutstandingBalance(): float
    {
        return (float)$this->getTeller()->subtract($this->getTotalPrice(), $this->getTotalPaid());
    }

    /**
     * @return bool Whether the order has an outstanding balance.
     */
    public function hasOutstandingBalance(): bool
    {
        return $this->getTeller()->greaterThan($this->getOutstandingBalance(), 0);
    }

    /**
     * Returns the total `purchase` and `captured` transactions belonging to this order.
     *
     * @return float The total amount paid.
     */
    public function getTotalPaid(): float
    {
        if ($this->id === null) {
            return 0;
        }

        if ($this->_transactions === null) {
            $this->_transactions = Plugin::getInstance()->getTransactions()->getAllTransactionsByOrderId($this->id);
        }

        $transactions = collect($this->_transactions);

        $paid = $transactions->filter(fn($transaction) => $transaction->status == TransactionRecord::STATUS_SUCCESS
            && in_array($transaction->type, [TransactionRecord::TYPE_PURCHASE, TransactionRecord::TYPE_CAPTURE]))->sum('amount');

        $refunded = $transactions->filter(fn($transaction) => $transaction->status == TransactionRecord::STATUS_SUCCESS
            && $transaction->type == TransactionRecord::TYPE_REFUND)->sum('amount');

        return (float)$this->getTeller()->subtract($paid, $refunded);
    }

    /**
     * @return float
     */
    public function getTotalAuthorized(): float
    {
        if (!$this->id) {
            return 0;
        }

        $authorized = 0;
        $captured = 0;

        if ($this->_transactions === null) {
            $this->_transactions = Plugin::getInstance()->getTransactions()->getAllTransactionsByOrderId($this->id);
        }

        foreach ($this->_transactions as $transaction) {
            $isSuccess = ($transaction->status == TransactionRecord::STATUS_SUCCESS);
            $isAuth = ($transaction->type == TransactionRecord::TYPE_AUTHORIZE);
            $isCapture = ($transaction->type == TransactionRecord::TYPE_CAPTURE);

            if (!$isSuccess) {
                continue;
            }

            if ($isAuth) {
                $authorized += $transaction->amount;
                continue;
            }

            if ($isCapture) {
                $captured += $transaction->amount;
            }
        }

        return (float)$this->getTeller()->subtract($authorized, $captured);
    }

    /**
     * Returns whether this order is the user's current active cart.
     *
     * @throws ElementNotFoundException
     * @throws Exception
     * @throws Throwable
     */
    public function getIsActiveCart(): bool
    {
        $cart = Plugin::getInstance()->getCarts()->getCart();

        return $cart->id == $this->id;
    }

    /**
     * Returns whether the order has any items in it.
     */
    public function getIsEmpty(): bool
    {
        return $this->getTotalQty() == 0;
    }

    /**
     * @noinspection PhpUnused
     */
    public function hasLineItems(): bool
    {
        return (bool)$this->getLineItems();
    }

    /**
     * Returns whether the order contains the given purchasable IDs.
     *
     * @param mixed $purchasableIds One or more purchasable IDs or purchasable models to check for.
     * @param ContainsPurchasablesMatch $match The match mode.
     * @return bool
     */
    public function hasPurchasables(mixed $purchasableIds, ContainsPurchasablesMatch $match = ContainsPurchasablesMatch::Any): bool
    {
        if (!is_array($purchasableIds)) {
            $purchasableIds = [$purchasableIds];
        }

        $orderPurchasableIds = collect($this->getLineItems())
            ->pluck('purchasableId')
            ->filter(fn($id) => $id !== null);

        $requestedIds = collect($purchasableIds)
            ->map(fn($id) => $id instanceof PurchasableInterface ? $id->getId() : $id)
            ->filter(fn($id) => $id !== null);

        if ($match === ContainsPurchasablesMatch::Any) {
            return $orderPurchasableIds->intersect($requestedIds)->isNotEmpty();
        }

        if ($match === ContainsPurchasablesMatch::Only) {
            // If there are custom line items (null purchasableId), the order
            // has purchasables beyond what was specified, so it can't be only.
            $hasCustomLineItems = collect($this->getLineItems())
                ->pluck('purchasableId')
                ->contains(null);

            if ($hasCustomLineItems) {
                return false;
            }

            return $orderPurchasableIds->diff($requestedIds)->isEmpty()
                && $requestedIds->diff($orderPurchasableIds)->isEmpty();
        }

        // ContainsPurchasablesMatch::All — every requested purchasable must exist in the order
        return $requestedIds->every(fn($id) => $orderPurchasableIds->contains($id));
    }


    /**
     * @return int
     * @throws InvalidConfigException
     * @throws DeprecationException
     * @since 5.0.0
     */
    public function getTotalCommittedStock(): int
    {
        return Plugin::getInstance()->getInventory()->getInventoryFulfillmentLevels($this)->sum('committedQuantity') ?? 0;
    }

    /**
     * Returns total number of items.
     */
    public function getTotalQty(): int
    {
        $qty = 0;
        foreach ($this->getLineItems() as $item) {
            $qty += $item->qty;
        }

        return $qty;
    }

    /**
     * @return LineItem[]
     */
    public function getLineItems(): array
    {
        if (!isset($this->_lineItems)) {
            $lineItems = $this->id ? Plugin::getInstance()->getLineItems()->getAllLineItemsByOrderId($this->id) : [];
            foreach ($lineItems as $lineItem) {
                $lineItem->setOrder($this);
            }
            $this->_lineItems = $lineItems;
        }

        return array_filter($this->_lineItems);
    }

    /**
     * @param LineItem[] $lineItems
     */
    public function setLineItems(array $lineItems): void
    {
        $this->_lineItems = [];

        foreach ($lineItems as $lineItem) {
            $lineItem->setOrder($this);
        }

        $this->_lineItems = $lineItems;
    }

    public function _getAdjustmentsTotalByType(array|string $types, bool $included = false): float|int
    {
        $amount = 0;
        $teller = $this->getTeller();

        if (is_string($types)) {
            $types = StringHelper::split($types);
        }

        foreach ($this->getAdjustments() as $adjustment) {
            if ($adjustment->included == $included && in_array($adjustment->type, $types, false)) {
                $amount = (float)$teller->add($amount, $adjustment->amount);
            }
        }

        return $amount;
    }

    /**
     * The total amount of tax adjustments that are additive taxes that affect total price.
     *
     * @return float
     */
    public function getTotalTax(): float
    {
        return $this->_getAdjustmentsTotalByType('tax');
    }

    /**
     * The total amount of tax adjustments on the order that are included in the price, and do not affect total price.
     *
     * @return float
     */
    public function getTotalTaxIncluded(): float
    {
        return $this->_getAdjustmentsTotalByType('tax', true);
    }

    /**
     * The total amount of discount adjustments.
     *
     * @return float
     */
    public function getTotalDiscount(): float
    {
        return $this->_getAdjustmentsTotalByType('discount');
    }

    /**
     * The total amount of shipping adjustments.
     *
     * @return float
     */
    public function getTotalShippingCost(): float
    {
        return $this->_getAdjustmentsTotalByType('shipping');
    }

    /**
     * @noinspection PhpUnused
     */
    public function getTotalWeight(): float
    {
        $weight = 0;
        foreach ($this->getLineItems() as $item) {
            $weight += ($item->qty * $item->weight);
        }

        return $weight;
    }

    /**
     * Returns the total promotional amount.
     * @since 5.0.0
     */
    public function getTotalPromotionalAmount(): float
    {
        $value = 0;
        $teller = $this->getTeller();
        foreach ($this->getLineItems() as $item) {
            $value = (float)$teller->add(
                $value,
                $teller->multiply($item->qty, $item->getPromotionalAmount()),
            );
        }

        return $value;
    }

    /**
     * Returns the total sale amount.
     * @deprecated in 5.0.0. Use [[getTotalPromotionalAmount()]] instead.
     */
    public function getTotalSaleAmount(): float
    {
        Craft::$app->getDeprecator()->log(__METHOD__, '`getTotalSaleAmount()` method has been deprecated. Use `getTotalPromotionalAmount()` instead.');
        return $this->getTotalPromotionalAmount();
    }

    /**
     * Returns the total of all line item's subtotals.
     */
    public function getItemSubtotal(): float
    {
        $value = 0;
        $teller = $this->getTeller();
        foreach ($this->getLineItems() as $item) {
            $value = (float)$teller->add($value, $item->getSubtotal());
        }

        return $value;
    }

    /**
     * Returns the total of adjustments made to order.
     *
     * @return float
     * @throws InvalidConfigException
     * @noinspection PhpUnused
     */
    public function getAdjustmentSubtotal(): float
    {
        $value = 0;
        $teller = $this->getTeller();
        foreach ($this->getAdjustments() as $adjustment) {
            if (!$adjustment->included) {
                $value = (float)$teller->add($value, $adjustment->amount);
            }
        }

        return (float)$value;
    }

    /**
     * @return OrderAdjustment[]|null
     * @throws InvalidConfigException
     */
    public function getAdjustments(): ?array
    {
        if (isset($this->_orderAdjustments)) {
            return $this->_orderAdjustments;
        }

        if ($this->id) {
            $this->setAdjustments(Plugin::getInstance()->getOrderAdjustments()->getAllOrderAdjustmentsByOrderId($this->id, $this));
        }

        return $this->_orderAdjustments ?? [];
    }

    /**
     * @since 3.0
     */
    public function getAdjustmentsByType(string $type): array
    {
        $adjustments = [];

        foreach ($this->getAdjustments() as $adjustment) {
            if ($adjustment->type === $type) {
                $adjustments[] = $adjustment;
            }
        }

        return $adjustments;
    }

    public function getOrderAdjustments(): array
    {
        $adjustments = $this->getAdjustments();
        $orderAdjustments = [];

        foreach ($adjustments as $adjustment) {
            if (!$adjustment->getLineItem() && $adjustment->orderId == $this->id) {
                $orderAdjustments[] = $adjustment;
            }
        }

        return $orderAdjustments;
    }

    /**
     * @param OrderAdjustment[] $adjustments
     */
    public function setAdjustments(array $adjustments): void
    {
        $this->_orderAdjustments = [];

        foreach ($adjustments as $adjustment) {
            $adjustment->setOrder($this);
        }

        $this->_orderAdjustments = $adjustments;
    }

    public function getAdjustmentsTotal(): float
    {
        $amount = 0;
        $teller = $this->getTeller();
        foreach ($this->getAdjustments() as $adjustment) {
            if (!$adjustment->included) {
                $amount = (float)$teller->add($amount, $adjustment->amount);
            }
        }

        return $amount;
    }

    /**
     * * Get the shipping address on the order.
     */
    public function getShippingAddress(): ?AddressElement
    {
        if (!isset($this->_shippingAddress) && $this->shippingAddressId) {
            /** @var AddressElement|null $address */
            $address = AddressElement::find()
                ->owner($this)
                ->id($this->shippingAddressId)
                ->one();

            $this->_shippingAddress = $address;
        }

        return $this->_shippingAddress;
    }

    /**
     * Set the shipping address on the order.
     *
     * @param AddressElement|array|null $address
     */
    public function setShippingAddress(AddressElement|array|null $address): void
    {
        if ($address === null) {
            $this->shippingAddressId = null;
            $this->_shippingAddress = null;
            return;
        }

        if (is_array($address)) {
            unset($address['id']);
            $addressElement = $this->_shippingAddress ?: new AddressElement();
            $addressElement->setAttributes($address);
            if (!empty($address['fields']) && is_array($address['fields'])) {
                $addressElement->setFieldValues($address['fields']);
            }
            $this->_populateAddressNameAttributes($addressElement, $address);
            $addressElement->setPrimaryOwner($this);
            $address = $addressElement;
        }

        if (!$address instanceof AddressElement) {
            throw new InvalidArgumentException('Shipping address supplied is not an Address Element');
        }

        // Ensure that address can only belong to this order
        if ($address->getPrimaryOwnerId() != $this->id) {
            throw new InvalidArgumentException('Can not set a shipping address on the order that is not owned by the order.');
        }

        $this->shippingAddressId = $address->id;
        $address->title = Craft::t('commerce', 'Shipping Address');
        $this->_shippingAddress = $address;
    }

    /**
     * @since 3.1
     */
    public function removeShippingAddress(): void
    {
        $this->shippingAddressId = null;
        $this->_shippingAddress = null;
    }

    /**
     * @since 2.2
     */
    public function getEstimatedShippingAddress(): ?AddressElement
    {
        if (!isset($this->_estimatedShippingAddress) && $this->estimatedShippingAddressId) {
            /** @var AddressElement|null $address */
            $address = AddressElement::find()->owner($this)->id($this->estimatedShippingAddressId)->one();
            $this->_estimatedShippingAddress = $address;
        }

        return $this->_estimatedShippingAddress;
    }

    /**
     * @since 2.2
     */
    public function setEstimatedShippingAddress(AddressElement|array|null $address): void
    {
        if ($address === null) {
            $this->estimatedShippingAddressId = null;
            $this->_estimatedShippingAddress = null;
            return;
        }

        if (!$address instanceof AddressElement) {
            $addressElement = new AddressElement();
            $addressElement->setAttributes($address);
            if (!empty($address['fields']) && is_array($address['fields'])) {
                $addressElement->setFieldValues($address['fields']);
            }
            $address = $addressElement;
        }

        $this->estimatedShippingAddressId = $address->id;
        $this->_estimatedShippingAddress = $address;
    }

    /**
     * Get the billing address on the order.
     */
    public function getBillingAddress(): ?AddressElement
    {
        if (!isset($this->_billingAddress) && $this->billingAddressId) {
            /** @var AddressElement|null $address */
            $address = AddressElement::find()
                ->owner($this)
                ->id($this->billingAddressId)
                ->one();

            $this->_billingAddress = $address;
        }

        return $this->_billingAddress;
    }

    /**
     * Set the billing address on the order.
     *
     * @param AddressElement|array|null $address
     */
    public function setBillingAddress(AddressElement|array|null $address): void
    {
        if ($address === null) {
            $this->billingAddressId = null;
            $this->_billingAddress = null;
            return;
        }

        if (is_array($address)) {
            unset($address['id']); // only ever allow setting of the address data
            $addressElement = $this->_billingAddress ?: new AddressElement();
            $addressElement->setAttributes($address);
            if (!empty($address['fields']) && is_array($address['fields'])) {
                $addressElement->setFieldValues($address['fields']);
            }
            $this->_populateAddressNameAttributes($addressElement, $address);
            $addressElement->setPrimaryOwner($this);
            $address = $addressElement;
        }

        if (!$address instanceof AddressElement) {
            throw new InvalidArgumentException('Billing address supplied is not an Address Element');
        }

        // Ensure that address can only belong to this order
        if ($address->getPrimaryOwnerId() !== $this->id) {
            throw new InvalidArgumentException('Can not set a billing address on the order that is not owned by the order.');
        }

        $address->ownerId = $this->id;
        $this->billingAddressId = $address->id;
        $address->title = Craft::t('commerce', 'Billing Address');
        $this->_billingAddress = $address;
    }

    /**
     * @since 3.1
     */
    public function removeBillingAddress(): void
    {
        $this->billingAddressId = null;
        $this->_billingAddress = null;
    }

    /**
     * Returns whether the billing and shipping addresses' data matches
     *
     * @param string[]|null $attributes array of attributes names on which to match the addresses
     * @return bool
     * @since 4.1.0
     */
    public function hasMatchingAddresses(?array $attributes = null): bool
    {
        $addressAttributes = (new ReflectionClass(AddressInterface::class))->getMethods();
        $addressAttributes = array_map(static fn(ReflectionMethod $method) => // Remove `get` and lower case first character
        lcfirst(substr($method->name, 3)), $addressAttributes);

        $relationCustomFieldHandles = [];
        $customFieldHandles = array_map(static function(FieldInterface $field) use (&$relationCustomFieldHandles) {
            if ($field instanceof BaseRelationField) {
                $relationCustomFieldHandles[] = $field->handle;
            }

            return $field->handle;
        }, (new AddressElement())->getFieldLayout()->getCustomFields());

        $nameTraitProperties = array_map(static fn(ReflectionProperty $property) => $property->name, (new ReflectionClass(NameTrait::class))->getProperties());

        $toArrayHandles = [...$nameTraitProperties, ...$addressAttributes, ...$customFieldHandles];

        if (!empty($attributes)) {
            $toArrayHandles = array_intersect($toArrayHandles, $attributes);
        }

        // Figure out if we need to do any extra work for custom fields
        $toArrayRelationFields = !empty($relationCustomFieldHandles) ? array_intersect($toArrayHandles, $relationCustomFieldHandles) : [];

        $matchingShippingAddress = [];
        if ($this->getShippingAddress() instanceof AddressElement) {
            $matchingShippingAddress = $this->getShippingAddress()->toArray(array_diff($toArrayHandles, $toArrayRelationFields));
        }

        $matchingBillingAddress = [];
        if ($this->getBillingAddress() instanceof AddressElement) {
            $matchingBillingAddress = $this->getBillingAddress()->toArray(array_diff($toArrayHandles, $toArrayRelationFields));
        }

        // Add any relational custom fields to the matching arrays
        if (!empty($toArrayRelationFields)) {
            foreach ($toArrayRelationFields as $handle) {
                if ($this->getShippingAddress() instanceof AddressElement) {
                    $matchingShippingAddress[$handle] = $this->getShippingAddress()->getFieldValue($handle)?->ids();
                }

                if ($this->getBillingAddress() instanceof AddressElement) {
                    $matchingBillingAddress[$handle] = $this->getBillingAddress()->getFieldValue($handle)?->ids();
                }
            }
        }

        return $matchingBillingAddress == $matchingShippingAddress;
    }

    /**
     * @since 2.2
     */
    public function getEstimatedBillingAddress(): ?AddressElement
    {
        if (!isset($this->_estimatedBillingAddress) && $this->estimatedBillingAddressId) {
            /** @var AddressElement|null $address */
            $address = AddressElement::find()->owner($this)->id($this->estimatedBillingAddressId)->one();
            $this->_estimatedBillingAddress = $address;
        }

        return $this->_estimatedBillingAddress;
    }

    /**
     * @since 2.2
     */
    public function setEstimatedBillingAddress(AddressElement|array|null $address): void
    {
        if ($address === null) {
            $this->estimatedBillingAddressId = null;
            $this->_estimatedBillingAddress = null;
            return;
        }

        if (!$address instanceof AddressElement) {
            $addressElement = new AddressElement();
            $addressElement->setAttributes($address);
            if (!empty($address['fields']) && is_array($address['fields'])) {
                $addressElement->setFieldValues($address['fields']);
            }
            $address = $addressElement;
        }

        $this->estimatedBillingAddressId = $address->id;
        $this->_estimatedBillingAddress = $address;
    }

    /**
     * @return ShippingMethod|null
     * @throws InvalidConfigException
     * @deprecated in 3.4.18. Use `$shippingMethodHandle` or `$shippingMethodName` instead.
     */
    public function getShippingMethod(): ?ShippingMethod
    {
        return Plugin::getInstance()->getShippingMethods()->getShippingMethodByHandle((string)$this->shippingMethodHandle, $this->storeId);
    }

    /**
     * @return GatewayInterface|null
     * @throws InvalidArgumentException
     */
    public function getGateway(): ?GatewayInterface
    {
        if ($this->gatewayId === null && $this->paymentSourceId === null) {
            return null;
        }

        $gateway = null;

        // sources before gateways
        if ($this->paymentSourceId) {
            if ($paymentSource = Plugin::getInstance()->getPaymentSources()->getPaymentSourceById($this->paymentSourceId)) {
                $gateway = Plugin::getInstance()->getGateways()->getGatewayById($paymentSource->gatewayId);
            }
        } else {
            if ($this->gatewayId) {
                $gateway = Plugin::getInstance()->getGateways()->getGatewayById((int)$this->gatewayId);
            }
        }

        return $gateway;
    }

    /**
     * Returns the current payment currency, and defaults to the primary currency if not set.
     */
    public function getPaymentCurrency(): string
    {
        if ($this->_paymentCurrency === null) {
            $this->_paymentCurrency = $this->getStore()->getCurrency();
        }

        return $this->_paymentCurrency;
    }

    /**
     * @param string $value the payment currency code
     */
    public function setPaymentCurrency(string $value): void
    {
        $this->_paymentCurrency = $value;
    }

    /**
     * Returns the order's selected payment source if any.
     *
     * @throws InvalidConfigException if the payment source is being set by a guest customer.
     * @throws InvalidArgumentException if the order is set to an invalid payment source.
     */
    public function getPaymentSource(): ?PaymentSource
    {
        if ($this->paymentSourceId === null) {
            return null;
        }

        if (($user = $this->getCustomer()) === null) {
            throw new InvalidConfigException('Guest customers can not set a payment source.');
        }

        if (($paymentSource = Plugin::getInstance()->getPaymentSources()->getPaymentSourceByIdAndUserId($this->paymentSourceId, $user->id)) === null) {
            throw new InvalidArgumentException("Invalid payment source ID: $this->paymentSourceId");
        }

        return $paymentSource;
    }

    /**
     * Sets the order's selected payment source
     */
    public function setPaymentSource(?PaymentSource $paymentSource): void
    {
        // Setting the payment source to null clears it
        if ($paymentSource === null) {
            $this->paymentSourceId = null;
            return;
        }

        // We are now dealing with a PaymentSource
        $customer = $this->getCustomer();
        if ($customer?->id && $paymentSource->getCustomer()?->id !== $customer->id) {
            throw new InvalidArgumentException('PaymentSource is not owned by the user of the order.');
        }

        $this->paymentSourceId = $paymentSource->id;
        $this->gatewayId = null;
    }

    /**
     * Sets the order's selected gateway id.
     */
    public function setGatewayId(int $gatewayId): void
    {
        $this->gatewayId = $gatewayId;
        $this->paymentSourceId = null;
    }

    /**
     * @return OrderHistory[]
     */
    public function getHistories(): array
    {
        if ($this->id === null) {
            return [];
        }

        $histories = Plugin::getInstance()->getOrderHistories()->getAllOrderHistoriesByOrderId($this->id);

        foreach ($histories as $history) {
            $history->setOrder($this);
        }

        return $histories;
    }

    /**
     * Set transactions on the order. Set to null to clear cache and force next getTransactions() call to get the latest transactions.
     *
     * @param Transaction[]|null $transactions
     * @since 3.2.0
     */
    public function setTransactions(?array $transactions): void
    {
        $this->_transactions = $transactions;
    }

    /**
     * @return Transaction[]
     */
    public function getTransactions(): array
    {
        if ($this->id === null) {
            $this->_transactions = [];
        }

        if ($this->_transactions === null) {
            $transactions = Plugin::getInstance()->getTransactions()->getAllTransactionsByOrderId($this->id);

            foreach ($transactions as $transaction) {
                $transaction->setOrder($this);
            }

            $this->_transactions = $transactions;
        }

        return $this->_transactions;
    }

    /**
     * @noinspection PhpUnused
     */
    public function getLastTransaction(): ?Transaction
    {
        $transactions = $this->getTransactions();
        return count($transactions) ? array_pop($transactions) : null;
    }

    /**
     * Returns an array of transactions for the order that have child transactions set on them.
     *
     * @return Transaction[]
     */
    public function getNestedTransactions(): array
    {
        // Transactions come in sorted by `id ASC`.
        // Given that transactions cannot be modified, it means that parents will always come first.
        // So we can just store a reference to them and build our tree in one pass.
        $transactions = $this->getTransactions();

        /** @var Transaction[] $referenceStore */
        $referenceStore = [];
        $nestedTransactions = [];

        foreach ($transactions as $transaction) {
            // We'll be adding all of the children in this loop, anyway, so we set the children list to an empty array.
            // This way no db queries are triggered when transactions are queried for children.
            $transaction->setChildTransactions([]);
            if ($transaction->parentId && isset($referenceStore[$transaction->parentId])) {
                $referenceStore[$transaction->parentId]->addChildTransaction($transaction);
            } else {
                $nestedTransactions[] = $transaction;
            }

            $referenceStore[$transaction->id] = $transaction;
        }

        return $nestedTransactions;
    }

    /**
     * @throws InvalidConfigException
     */
    public function getOrderStatus(): ?OrderStatus
    {
        return $this->orderStatusId !== null ? Plugin::getInstance()->getOrderStatuses()->getOrderStatusById($this->orderStatusId, $this->storeId) : null;
    }

    /**
     * Get the site for the order.
     *
     * @since 3.2.9
     */
    public function getOrderSite(): ?Site
    {
        if (!$this->orderSiteId) {
            return null;
        }

        return Craft::$app->getSites()->getSiteById($this->orderSiteId);
    }

    /**
     * @inheritdoc
     */
    public function getMetadata(): array
    {
        $metadata = [];

        if ($this->isCompleted) {
            $metadata[Craft::t('commerce', 'Reference')] = Html::encode($this->reference);
            $metadata[Craft::t('commerce', 'Date Ordered')] = Craft::$app->getFormatter()->asDatetime($this->dateOrdered, 'short');
        }

        $metadata[Craft::t('commerce', 'Coupon Code')] = Html::encode($this->couponCode);

        $orderSite = $this->getOrderSite();
        $metadata[Craft::t('commerce', 'Order Site')] = Html::encode($orderSite?->getName() ?? '');

        $metadata[Craft::t('commerce', 'Shipping Method')] = Html::encode($this->shippingMethodName ?? '');

        $metadata[Craft::t('app', 'ID')] = $this->id;
        $metadata[Craft::t('commerce', 'Short Number')] = $this->getShortNumber();
        $metadata[Craft::t('commerce', 'Paid Status')] = $this->getPaidStatusHtml();
        $metadata[Craft::t('commerce', 'Total Price')] = $this->totalPriceAsCurrency;
        $metadata[Craft::t('commerce', 'Paid Amount')] = $this->totalPaidAsCurrency;
        $metadata[Craft::t('commerce', 'Origin')] = Html::encode($this->origin);

        return array_merge($metadata, parent::getMetadata());
    }

    /**
     * @inheritdoc
     */
    public function beforeDelete(): bool
    {
        if (!parent::beforeDelete()) {
            return false;
        }

        // Capture line items before the cascade delete fires so afterDelete() can refresh stock caches
        if ($this->isCompleted) {
            $this->_deletingLineItems = $this->getLineItems();
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function afterDelete(): void
    {
        parent::afterDelete();

        if ($this->isCompleted) {
            Plugin::getInstance()->getOrderStatuses()->invalidateOrderCountByStatus($this->storeId);
            foreach ($this->_deletingLineItems as $lineItem) {
                if ($lineItem->type === LineItemType::Custom) {
                    continue;
                }

                $purchasable = $lineItem->getPurchasable();
                if ($purchasable instanceof Purchasable && $purchasable::hasInventory() && $purchasable->inventoryTracked) {
                    Plugin::getInstance()->getPurchasables()->updateStoreStockCache($purchasable, true);
                }
            }
        }
    }

    /**
     * @inheritdoc
     */
    public function afterRestore(): void
    {
        parent::afterRestore();

        if ($this->isCompleted) {
            Plugin::getInstance()->getOrderStatuses()->invalidateOrderCountByStatus($this->storeId);
        }
    }

    /**
     * Updates the adjustments, including deleting the old ones.
     *
     * @throws Exception
     * @throws Throwable
     * @throws StaleObjectException
     */
    private function _saveAdjustments(): void
    {
        $adjustments = $this->getAdjustments();

        // Adjustments whose row no longer exists were replaced by another request since this instance was loaded.
        // This save is serialized by the `order-after-save` lock, so this instance is authoritative for the totals
        // it writes: save those adjustments as new rows and clean up the rest, so the rows always match the totals.
        // See: https://github.com/craftcms/commerce/issues/4450
        $ids = array_filter(array_map(fn(OrderAdjustment $adjustment) => $adjustment->id, $adjustments));
        if ($ids) {
            $existingIds = (new Query())
                ->select(['id'])
                ->from([Table::ORDERADJUSTMENTS])
                ->where(['id' => $ids])
                ->column();

            foreach ($adjustments as $adjustment) {
                if ($adjustment->id && !in_array($adjustment->id, $existingIds)) {
                    $adjustment->id = null;
                }
            }
        }

        $newAdjustmentIds = [];

        foreach ($adjustments as $adjustment) {
            // Don't run validation as validation of the adjustment should happen before saving the order
            Plugin::getInstance()->getOrderAdjustments()->saveOrderAdjustment($adjustment, false);
            $newAdjustmentIds[] = $adjustment->id;
            $adjustment->orderId = $this->id;
        }

        // Make sure all other adjustments have been cleaned up.
        Db::delete(
            Table::ORDERADJUSTMENTS,
            ['and', ['orderId' => $this->id], ['not', ['id' => $newAdjustmentIds]]]
        );
    }


    /**
     * @throws StaleObjectException
     * @throws Throwable
     */
    private function _saveNotices(): void
    {
        $previousNoticeIds = (new Query())
            ->select(['id'])
            ->from([Table::ORDERNOTICES])
            ->where(['orderId' => $this->id])
            ->column();

        $currentNoticeIds = [];

        // We are never updating a notice, just adding it or keeping it.
        foreach (array_merge($this->getNotices(), $this->getAdminNotices()) as $notice) {
            if ($notice->id === null) {
                $orderNoticeEvent = new OrderNoticeEvent([
                    'orderNotice' => $notice,
                ]);

                // Raising the 'beforeAddNoticeToOrder' event
                if ($this->hasEventHandlers(self::EVENT_BEFORE_APPLY_ADD_NOTICE)) {
                    $this->trigger(self::EVENT_BEFORE_APPLY_ADD_NOTICE, $orderNoticeEvent);

                    if ($orderNoticeEvent->isValid === false) {
                        continue;
                    }
                }
                $noticeRecord = new OrderNoticeRecord();
                $noticeRecord->orderId = $notice->orderId;
                $noticeRecord->type = $notice->type;
                $noticeRecord->attribute = $notice->attribute;
                $noticeRecord->message = $notice->message;
                $noticeRecord->noticeType = $notice->noticeType->value;
                if ($noticeRecord->save(false)) {
                    $notice->id = $noticeRecord->id;
                }
            }

            $currentNoticeIds[] = $notice->id;
        }

        // Delete any notices that are no longer on the order
        if ($deletableNoticeIds = array_diff($previousNoticeIds, $currentNoticeIds)) {
            OrderNoticeRecord::deleteAll(['id' => $deletableNoticeIds]);
        }
    }

    /**
     * Updates the line items, including deleting the old ones.
     *
     * @throws Throwable
     */
    private function _saveLineItems(): void
    {
        // Line items that are currently in the DB
        /** @var null|array|LineItemRecord[] $previousLineItems */
        $previousLineItems = LineItemRecord::find()
            ->where(['orderId' => $this->id])
            ->all();

        $currentLineItemIds = [];

        // Determine the line items that will be saved
        foreach ($this->getLineItems() as $lineItem) {
            // If the ID is null that's ok, it's a new line item and will be saved anyway
            $currentLineItemIds[] = $lineItem->id;
        }

        // Delete any line items that no longer will be saved on this order.
        foreach ($previousLineItems as $previousLineItem) {
            if (!in_array($previousLineItem->id, $currentLineItemIds, false)) {
                $lineItem = Plugin::getInstance()->getLineItems()->getLineItemById($previousLineItem->id);

                $previousLineItem->delete();

                if ($this->hasEventHandlers(self::EVENT_AFTER_APPLY_REMOVE_LINE_ITEM)) {
                    $this->trigger(self::EVENT_AFTER_APPLY_REMOVE_LINE_ITEM, new LineItemEvent([
                        'lineItem' => $lineItem,
                    ]));
                }
            }
        }

        // Save the line items last, as we know that any possible duplicates are already removed.
        // We also need to re-save any adjustments that didn't have a line item ID for a line item if it's new.
        foreach ($this->getLineItems() as $lineItem) {
            $originalId = $lineItem->id;
            $lineItem->setOrder($this); // just in case.

            try {
                // Don't run validation as validation of the line item should happen before saving the order
                Plugin::getInstance()->getLineItems()->saveLineItem($lineItem, false);
            } catch (LineItemNotFoundException) {
                // If the line item was not found, it means it may have previously existed but was already deleted (race condition).
                // See: https://github.com/craftcms/commerce/issues/3283
                continue;
            }

            // Is this a new line item?
            if ($originalId === null) {
                // Raising the 'afterAddLineItemToOrder' event
                if ($this->hasEventHandlers(self::EVENT_AFTER_APPLY_ADD_LINE_ITEM)) {
                    $this->trigger(self::EVENT_AFTER_APPLY_ADD_LINE_ITEM, new LineItemEvent([
                        'lineItem' => $lineItem,
                        'isNew' => true,
                    ]));
                }
            }

            // Update any adjustments to this line item with the new line item ID.
            foreach ($this->getAdjustments() as $adjustment) {
                // Was the adjustment for this line item, but the line item ID didn't exist when the adjustment was made?
                if ($adjustment->getLineItem() === $lineItem && !$adjustment->lineItemId) {
                    // Re-save the adjustment with the new line item ID, since it exists now.
                    $adjustment->lineItemId = $lineItem->id;
                    // Validation not needed as the adjustments are validated before the order is saved
                    try {
                        Plugin::getInstance()->getOrderAdjustments()->saveOrderAdjustment($adjustment, false);
                    } catch (OrderAdjustmentNotFoundException) {
                        // This can happen if the adjustment was removed during a race condition recalculation.
                        continue;
                    }
                }
            }
        }
    }

    /**
     * Delete all addresses that are owned by the order but are not in use.
     *
     * @return void
     * @throws Throwable
     */
    private function _deleteOrphanedOrderAddresses(): void
    {
        if (!$this->id) {
            return;
        }

        $safeIds = array_filter([
            $this->getBillingAddress()?->id,
            $this->getShippingAddress()?->id,
            $this->getEstimatedBillingAddress()?->id,
            $this->getEstimatedShippingAddress()?->id,
        ]);

        $orphanedAddresses = AddressElement::find()
            ->ownerId($this->id);

        if (!empty($safeIds)) {
            ArrayHelper::prependOrAppend($safeIds, 'not', true);
            $orphanedAddresses->id($safeIds);
        }

        ($orphanedAddresses->collect())->each(function(AddressElement $address) {
            Craft::$app->getElements()->deleteElement($address, true);
        });
    }

    /**
     * @param ?int $oldStatusId
     * @param ?int $currentOrderStatId
     * @return void
     */
    private function _saveOrderHistory(?int $oldStatusId, ?int $currentOrderStatId): void
    {
        $hasNewStatus = ($oldStatusId !== $currentOrderStatId);
        if ($this->isCompleted && $hasNewStatus) {
            if (!Plugin::getInstance()->getOrderHistories()->createOrderHistoryFromOrder($this, $oldStatusId)) {
                Craft::error('Error saving order history after order save.', __METHOD__);
            }
        }
    }

    /**
     * Sets the first and last name attributes on the address model if no full name is set.
     *
     * @param AddressElement $addressElement
     * @param array $address
     * @return void
     */
    private function _populateAddressNameAttributes(AddressElement $addressElement, array $address): void
    {
        if (!isset($address['fullName']) || !$address['fullName']) {
            $firstName = $address['firstName'] ?? null;
            $lastName = $address['lastName'] ?? null;

            if ($firstName !== null || $lastName !== null) {
                $addressElement->fullName = null;
                $addressElement->firstName = $firstName ?? $addressElement->firstName;
                $addressElement->lastName = $lastName ?? $addressElement->lastName;
            }
        }
    }
}

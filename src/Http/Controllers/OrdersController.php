<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Http\Controllers;

use craft\commerce\web\assets\commerceui\CommerceOrderAsset;
use craft\helpers\AdminTable;
use craft\helpers\Localization;
use craft\web\assets\inputmask\InputmaskAsset;
use craft\web\assets\money\MoneyAsset;
use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Cms\Cp\SiteSwitcher;
use CraftCms\Cms\Database\Table as CraftTable;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Field\Field;
use CraftCms\Cms\FieldLayout\FieldLayoutCompiler;
use CraftCms\Cms\Http\Controllers\Concerns\RedirectsToShownSource;
use CraftCms\Cms\Http\Requests\ElementIndexRequest;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpModalResponse;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\HtmlStack;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Money;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\View\Enums\Position;
use CraftCms\Cms\View\TemplateMode;
use CraftCms\Commerce\Database\Table;
use CraftCms\Commerce\Email\Emails;
use CraftCms\Commerce\Helpers\Currency;
use CraftCms\Commerce\Helpers\LineItem as LineItemHelper;
use CraftCms\Commerce\Helpers\Locale;
use CraftCms\Commerce\Helpers\PaymentForm;
use CraftCms\Commerce\Helpers\Purchasable;
use CraftCms\Commerce\Http\ViewModels\OrderIndexViewModel;
use CraftCms\Commerce\Inventory\Collections\InventoryMovementCollection;
use CraftCms\Commerce\Inventory\Data\InventoryFulfillmentLevel;
use CraftCms\Commerce\Inventory\Data\InventoryFulfillMovement;
use CraftCms\Commerce\Inventory\Enums\InventoryTransactionType;
use CraftCms\Commerce\Inventory\Inventory;
use CraftCms\Commerce\Inventory\InventoryLocations;
use CraftCms\Commerce\Order\Carts;
use CraftCms\Commerce\Order\Data\LineItemStatus;
use CraftCms\Commerce\Order\Data\OrderAdjustment;
use CraftCms\Commerce\Order\Data\OrderNotice;
use CraftCms\Commerce\Order\Data\OrderStatus;
use CraftCms\Commerce\Order\Elements\Order;
use CraftCms\Commerce\Order\Enums\OrderNoticeType;
use CraftCms\Commerce\Order\LineItem\Enums\LineItemType;
use CraftCms\Commerce\Order\LineItem\LineItems;
use CraftCms\Commerce\Order\LineItemStatuses;
use CraftCms\Commerce\Order\OrderAdjustments;
use CraftCms\Commerce\Order\Orders;
use CraftCms\Commerce\Order\OrderStatuses;
use CraftCms\Commerce\Payment\Currencies;
use CraftCms\Commerce\Payment\Exceptions\RefundException;
use CraftCms\Commerce\Payment\Gateway\Gateway;
use CraftCms\Commerce\Payment\Gateway\Gateways;
use CraftCms\Commerce\Payment\Gateway\Types\MissingGateway;
use CraftCms\Commerce\Payment\Models\Transaction as TransactionRecord;
use CraftCms\Commerce\Payment\PaymentCurrencies;
use CraftCms\Commerce\Payment\Payments;
use CraftCms\Commerce\Payment\Transactions;
use CraftCms\Commerce\Pdf\Data\Pdf;
use CraftCms\Commerce\Pdf\Pdfs;
use CraftCms\Commerce\Product\Variant\Elements\Variant;
use CraftCms\Commerce\Purchasable\Contracts\PurchasableInterface;
use CraftCms\Commerce\Purchasable\Events\ModifyPurchasablesTableQueryEvent;
use CraftCms\Commerce\Purchasable\Purchasables;
use CraftCms\Commerce\Purchasable\Queries\PurchasableQuery;
use CraftCms\Commerce\Shipping\ShippingCategories;
use CraftCms\Commerce\Shipping\ShippingMethods;
use CraftCms\Commerce\Store\Stores;
use CraftCms\Commerce\Support\Expressions\Substr;
use CraftCms\Commerce\Tax\TaxCategories;
use DateTime;
use DateTimeZone;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;
use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\pageTemplate;
use function CraftCms\Cms\t;
use function CraftCms\Cms\template;

class OrdersController
{
    use RedirectsToShownSource;
    use RespondsWithFlash;

    public function index(ElementIndexRequest $request, ?string $orderStatusHandle = null): InertiaResponse|RedirectResponse
    {
        $viewModel = new OrderIndexViewModel($request, $orderStatusHandle);

        if ($viewModel->showSiteMenu()) {
            app(SiteSwitcher::class)->scopeToSite();
        }

        return $this->shownSourceRedirect($request, $viewModel, $orderStatusHandle !== null && $orderStatusHandle !== '')
            ?? Inertia::render('commerce::orders/Index', [$viewModel]);
    }

    public function create(Request $request, string $storeHandle): Response
    {
        $store = app(Stores::class)->getStoreByHandle($storeHandle);
        abort_unless($store !== null, 400, "Invalid store handle: $storeHandle");

        $userId = $request->input('customerId');
        $user = $userId ? Users::getUserById((int)$userId) : null;
        abort_if($userId && !$user, 400, "Invalid user ID: $userId");

        $attributes = [
            'number' => app(Carts::class)->generateCartNumber(),
            'origin' => Order::ORIGIN_CP,
            'storeId' => $store->id,
        ];
        if ($user) {
            $attributes['customer'] = $user;
        }

        $order = new Order();
        $order->setAttributes($attributes);

        if ($user) {
            // Try to set defaults
            $order->autoSetAddresses();
            $order->autoSetShippingMethod();
        }

        abort_unless(Elements::saveElement($order, false), 500, t('Can not create a new order', category: 'commerce'));

        return redirect('commerce/orders/' . $order->id);
    }

    public function edit(int $orderId): string
    {
        $order = app(Orders::class)->getOrderById($orderId);
        abort_if(!$order, 404, t('Can not find order.', category: 'commerce'));

        $this->enforceManageOrderPermissions($order);

        $variables = [
            'order' => $order,
            'paymentForm' => null,
            'orderId' => $order->id,
        ];

        $transactions = $order->getTransactions();
        $variables['orderTransactions'] = $this->getTransactionsWithLevelsTableArray($transactions);

        $this->updateTemplateVariables($variables);
        $this->registerJavascript($variables);

        return pageTemplate('commerce/orders/_edit', $variables, TemplateMode::Cp);
    }

    public function fulfill(Request $request): Response
    {
        $fulfillments = $request->input('fulfillment');
        abort_unless(is_array($fulfillments), 400, 'Invalid fulfillment.');

        // Serialize fulfillments of the same order, so concurrent requests can't each pass the line item limits below
        // before either writes. The fulfillment levels are read while holding the locks, after the other request's
        // ledger writes. Locks are taken in order ID order, so two requests can't each wait on the other's.
        $lineItemIds = collect($fulfillments)
            ->filter(fn($fulfillment) => is_array($fulfillment) && (int)($fulfillment['quantity'] ?? 0) !== 0)
            ->map(fn(array $fulfillment) => (int)($fulfillment['lineItemId'] ?? 0))
            ->all();
        $orderIds = DB::table(Table::LINEITEMS)->whereIn('id', $lineItemIds)->distinct()->orderBy('orderId')->pluck('orderId');

        $locks = [];

        try {
            foreach ($orderIds as $orderId) {
                $lock = Cache::lock("commerceOrderFulfillment:$orderId", 60);
                $lock->block(15);
                $locks[] = $lock;
            }

            return $this->fulfillWithLock($fulfillments);
        } catch (LockTimeoutException) {
            return $this->asFailure(t('Invalid inventory movements.', category: 'commerce'));
        } finally {
            foreach ($locks as $lock) {
                $lock->release();
            }
        }
    }

    private function fulfillWithLock(array $fulfillments): Response
    {
        $movements = [];
        $fulfillmentLevelsByOrderId = [];
        $seenLevelKeys = [];
        foreach ($fulfillments as $fulfillment) {
            abort_unless(is_array($fulfillment), 400, 'Invalid fulfillment.');

            $qty = (int)($fulfillment['quantity'] ?? 0);
            if ($qty != 0) {
                $lineItem = app(LineItems::class)->getLineItemById((int)($fulfillment['lineItemId'] ?? 0));
                $order = $lineItem?->getOrder();
                abort_if($order === null, 400, 'Invalid line item ID.');

                $this->enforceEditOrderPermissions($order);

                // Only allow the order's own fulfillment levels, don't fulfill more than is committed, and don't unfulfill more than has been fulfilled
                $fulfillmentLevelsByOrderId[$order->id] ??= app(Inventory::class)->getInventoryFulfillmentLevels($order);
                $fulfillmentLevel = $fulfillmentLevelsByOrderId[$order->id]->first(fn(InventoryFulfillmentLevel $level) =>
                    $level->lineItemId === $lineItem->id &&
                    $level->inventoryItemId === (int)($fulfillment['inventoryItemId'] ?? 0) &&
                    $level->inventoryLocationId === (int)($fulfillment['inventoryLocationId'] ?? 0)
                );

                // Each fulfillment level may only appear once, so the limit above can't be applied twice
                $levelKey = $fulfillmentLevel ? "$fulfillmentLevel->lineItemId-$fulfillmentLevel->inventoryItemId-$fulfillmentLevel->inventoryLocationId" : null;
                abort_if(!$fulfillmentLevel || $qty < -$fulfillmentLevel->fulfilledQuantity || $qty > $fulfillmentLevel->getMaxFulfillQuantity() || isset($seenLevelKeys[$levelKey]), 400, 'Invalid fulfillment.');
                $seenLevelKeys[$levelKey] = true;

                $inventoryLocation = app(InventoryLocations::class)->getInventoryLocationById($fulfillmentLevel->inventoryLocationId);

                $movement = new InventoryFulfillMovement();
                $movement->fromInventoryLocation = $inventoryLocation;
                $movement->inventoryItemId = $fulfillmentLevel->inventoryItemId;
                $movement->toInventoryLocation = $inventoryLocation;
                $movement->fromInventoryTransactionType = InventoryTransactionType::COMMITTED;
                $movement->toInventoryTransactionType = InventoryTransactionType::FULFILLED;
                $movement->lineItemId = $lineItem->id;
                $movement->quantity = $qty;
                $movement->userId = currentUser()?->getCraftUserId();
                $movements[] = $movement;
            }
        }

        // Validate each movement against the stock the other movements for the same item and location will also use
        $pendingQuantities = [];
        foreach ($movements as $movement) {
            $key = $movement->inventoryItemId . '-' . $movement->fromInventoryLocation->id;
            $movement->otherPendingQuantity = $pendingQuantities[$key] ?? 0;
            $pendingQuantities[$key] = $movement->otherPendingQuantity + max($movement->quantity, 0);
        }

        foreach ($movements as $movement) {
            if (!$movement->isValid()) {
                $errorMessage = collect($movement->getErrors())->flatten()->first() ?? t('Invalid inventory movements.', category: 'commerce');

                return $this->asFailure($errorMessage, [
                    'errors' => ['fulfillment' => $movement->getErrors()],
                ]);
            }
        }

        /** @var InventoryMovementCollection $movements */
        $movements = InventoryMovementCollection::make($movements);

        if (!app(Inventory::class)->executeInventoryMovements($movements)) {
            return $this->asFailure(t('Invalid inventory movements.', category: 'commerce'));
        }

        return $this->asSuccess(t('Updated committed stock successfully.', category: 'commerce'));
    }

    public function fulfillmentModal(Request $request): CpModalResponse
    {
        abort_unless($request->expectsJson(), 400);

        $orderId = $request->input('orderId');
        abort_if(!$orderId, 400, 'Missing order id');

        $order = app(Orders::class)->getOrderById((int)$orderId);
        $inventoryFulfillmentLevels = app(Inventory::class)->getInventoryFulfillmentLevels($order)
            ->each(fn(InventoryFulfillmentLevel $fulfillmentLevel) => $fulfillmentLevel->setOrder($order))
            ->groupBy('inventoryLocationId');

        return new CpModalResponse()
            ->action('commerce/orders/fulfill')
            ->submitButtonLabel(t('Update'))
            ->contentTemplate('commerce/orders/modals/_fulfillmentModal', [
                'inventoryFulfillmentLevels' => $inventoryFulfillmentLevels,
                'order' => $order,
            ])->prepareModal(function() {
                HtmlStack::jsWithVars(fn() => <<<JS
document.querySelectorAll('input.fulfillment-quantity').forEach(input => input.addEventListener('input', e=>{
  const el = e.target
  if(el.type == "number" && el.max && el.min ){
    let value = parseInt(el.value)
    el.value = value // for 000 like input cleanup to 0
    let max = parseInt(el.max)
    let min = parseInt(el.min)
    if ( value > max ) el.value = el.max
    if ( value < min ) el.value = el.min
  }
}));
JS, []);
            });
    }

    public function store(Request $request): ?Response
    {
        $data = $request->input('orderData');
        $orderRequestData = \CraftCms\Cms\Support\Json::decodeIfJson($data);

        $order = app(Orders::class)->getOrderById((int)$orderRequestData['order']['id']);
        abort_if(!$order, 400, t('Invalid Order ID', category: 'commerce'));

        $this->enforceEditOrderPermissions($order);

        $alreadyCompleted = $order->isCompleted;
        // Set data from request to the order
        $this->updateOrder($order, $orderRequestData, false);
        $markAsComplete = !$alreadyCompleted && $order->isCompleted;

        // Set custom field values, after the order's attributes have been updated so that
        // any field layout visibility conditions based on those attributes are evaluated correctly
        $order->setFieldValuesFromRequest('fields');

        // We don't want to save it as completed yet since we will markAsComplete() after saving the cart
        if ($markAsComplete) {
            $order->isCompleted = false;
            $order->dateOrdered = null;
            $order->orderStatusId = null;
        }

        $order->ruleset->useScenario(ElementRules::SCENARIO_LIVE);
        $valid = $order->validate(null, false);

        if (!$valid || !Elements::saveElement($order, false)) {
            // Recalculation mode should always return to none, unless it is still a cart
            $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
            if (!$order->isCompleted) {
                $order->setRecalculationMode(Order::RECALCULATION_MODE_ALL);
            }

            return $this->asFailure(t('Couldn’t save order.', category: 'commerce'));
        }

        // This request is marking the order as complete
        if ($markAsComplete) {
            $order->markAsComplete();
        }

        return $this->redirectToPostedUrl();
    }

    public function destroy(Request $request): ?Response
    {
        $orderId = (int)$request->input('orderId');
        $order = app(Orders::class)->getOrderById($orderId);
        abort_if(!$order, 404, t('Can not find order.', category: 'commerce'));

        abort_unless(($user = currentUserElement()) && $order->canDelete($user), 403, 'User not authorized to view this address.');

        if (!Elements::deleteElementById($order->id)) {
            return $this->asFailure();
        }

        return $this->asSuccess(t('Order deleted.', category: 'commerce'));
    }

    public function refresh(Request $request): Response
    {
        $data = $request->getContent();
        $orderRequestData = \CraftCms\Cms\Support\Json::decodeIfJson($data);

        $order = app(Orders::class)->getOrderById((int)$orderRequestData['order']['id']);

        if (!$order) {
            return $this->asFailure(t('Invalid Order ID', category: 'commerce'));
        }

        $this->enforceManageOrderPermissions($order);

        $this->updateOrder($order, $orderRequestData);

        if ($order->validate(null, false) && $order->getRecalculationMode() == Order::RECALCULATION_MODE_ALL) {
            $order->recalculate(); // dont save, just recalculate
        }

        // Recalculation mode should always return to none, unless it is still a cart
        $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
        if (!$order->isCompleted) {
            $order->setRecalculationMode(Order::RECALCULATION_MODE_ALL);
        }

        if ($order->hasErrors()) {
            return $this->asModelFailure(
                $order,
                t('The order is not valid.', category: 'commerce'),
                'order',
                [
                    'order' => $this->orderToArray($order),
                ]
            );
        }

        return $this->asSuccess(data: [
            'order' => $this->orderToArray($order),
        ]);
    }

    public function shippingMethodOptions(Request $request): Response
    {
        abort_unless($request->expectsJson(), 400);

        $data = $request->getContent();
        $orderRequestData = \CraftCms\Cms\Support\Json::decodeIfJson($data);

        $order = app(Orders::class)->getOrderById((int)$orderRequestData['order']['id']);

        if (!$order) {
            return $this->asFailure(t('Invalid Order ID', category: 'commerce'));
        }

        $this->enforceManageOrderPermissions($order);

        $this->updateOrder($order, $orderRequestData);

        if ($order->validate(null, false) && $order->getRecalculationMode() == Order::RECALCULATION_MODE_ALL) {
            $order->recalculate();
        }

        return $this->asSuccess(data: [
            'shippingMethodOptions' => $order->toArray([], ['availableShippingMethodOptions'])['availableShippingMethodOptions'],
        ]);
    }

    public function userOrdersTable(Request $request): Response
    {
        abort_unless($request->expectsJson(), 400);

        $page = (int)$request->input('page', 1);
        $sort = $request->input('sort');
        $limit = (int)$request->input('per_page', 10);
        $search = $request->input('search');
        $offset = ($page - 1) * $limit;

        $customerId = $request->query('customerId');

        if (!$customerId) {
            return $this->asFailure(t('Customer ID is required.', category: 'commerce'));
        }

        $customer = Users::getUserById((int)$customerId);

        if (!$customer) {
            return $this->asFailure(t('Unable to retrieve customer.', category: 'commerce'));
        }

        $orderQuery = Order::find()
            ->customer($customer)
            ->withAll() // eager-load all related data
            ->isCompleted();

        if ($search) {
            $orderQuery->search($search);
        }

        $orderQuery->orderBy('dateOrdered DESC');
        if ($sort) {
            if (is_array($sort)) {
                $field = $sort[0]['sortField'];
                $direction = $sort[0]['direction'];
            } else {
                [$field, $direction] = explode('|', (string)$sort);
            }

            // Validate sorting
            if (
                in_array($direction, ['asc', 'desc'], true) &&
                in_array($field, [
                    'reference',
                    'dateOrdered',
                    'totalPrice',
                ], true)
            ) {
                $orderQuery->orderBy($field . ' ' . $direction);
            }
        }

        $total = $orderQuery->count();

        $orderQuery->offset($offset);
        $orderQuery->limit($limit);
        $orders = $orderQuery->all();

        $rows = [];
        foreach ($orders as $order) {
            $rows[] = [
                'id' => $order->id,
                'title' => $order->reference,
                'url' => $order->getCpEditUrl(),
                'date' => $order->dateOrdered->format('D jS M Y'),
                'total' => $order->totalAsCurrency,
                'orderStatus' => $order->getOrderStatusHtml(),
            ];
        }

        return $this->asSuccess(data: [
            'pagination' => AdminTable::paginationLinks($page, (int)$total, $limit),
            'data' => $rows,
        ]);
    }

    public function purchasablesTable(Request $request): Response
    {
        abort_unless($request->expectsJson(), 400);

        $page = (int)$request->input('page', 1);
        $sort = $request->input('sort');
        $limit = (int)$request->input('per_page', 10);
        $search = $request->input('search');
        $siteId = $request->query('siteId');
        $customerId = $request->query('customerId', false);
        $customerId = $customerId !== false ? (int)$customerId : false;

        abort_unless($siteId !== null, 400, 'siteId is required');
        $siteId = (int)$siteId;

        $store = app(Stores::class)->getStoreBySiteId($siteId);
        abort_unless($store !== null, 400, 'Store not found');

        $offset = ($page - 1) * $limit;

        // Prepare purchasables query
        $sqlQuery = DB::table(Table::PURCHASABLES . ' as purchasables')
            ->select(['purchasables.id', 'pstores.basePrice', 'purchasables.description', 'purchasables.sku', 'elements.type'])
            ->leftJoin(CraftTable::ELEMENTS . ' as elements', 'elements.id', '=', 'purchasables.id')
            // Make sure this purchasable is enabled for the site
            ->join(CraftTable::ELEMENTS_SITES . ' as es', function(JoinClause $join) use ($siteId) {
                $join->on('es.elementId', '=', 'purchasables.id')
                    ->where('es.siteId', $siteId);
            })
            ->join(Table::PURCHASABLES_STORES . ' as pstores', 'purchasables.id', '=', 'pstores.purchasableId')
            ->where('elements.enabled', true)
            ->where('pstores.storeId', $store->id)
            ->whereNull('elements.revisionId')
            ->whereNull('elements.draftId');

        // Are they searching for a SKU or purchasable description?
        if ($search) {
            $sqlQuery->where(fn(Builder $query) => $query
                // Spaces in the search act as wildcards in the description
                ->whereLike('purchasables.description', '%' . str_replace(' ', '%', $search) . '%')
                ->orWhereLike('purchasables.sku', '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%'));
        }

        // Do not return any purchasables with temp SKUs
        $sqlQuery->where(new Substr('purchasables.sku', 1, strlen(Purchasable::TEMPORARY_SKU_PREFIX)), '!=', Purchasable::TEMPORARY_SKU_PREFIX);

        // Do not return soft deleted purchasables
        $sqlQuery->whereNull('elements.dateDeleted');

        // Apply sorting if required
        if ($sort && strpos((string)$sort, '|')) {
            [$column, $direction] = explode('|', (string)$sort);

            if (!in_array($column, [
                'description',
                'sku',
                'price',
            ])) {
                $column = null;
            }

            if ($column && in_array($direction, ['asc', 'desc'], true)) {
                $sqlQuery->orderBy($column, $direction);
            }
        } else {
            $sqlQuery->orderBy('purchasables.id');
        }

        // Trigger event before working out the total and limiting the results for pagination
        $event = new ModifyPurchasablesTableQueryEvent(
            query: $sqlQuery,
            search: $search,
        );
        event($event);
        $sqlQuery = $event->query;

        $total = $sqlQuery->count();

        $result = $sqlQuery
            ->limit($limit)
            ->offset($offset)
            ->get()
            ->map(fn(object $row) => (array) $row)
            ->all();

        return $this->asSuccess(data: [
            'pagination' => AdminTable::paginationLinks($page, (int)$total, $limit),
            'data' => $this->addLivePurchasableInfo($result, $siteId, $customerId),
        ]);
    }

    public function customerSearch(Request $request): Response
    {
        abort_unless($request->expectsJson(), 400);

        $query = $request->query('query');

        $limit = 30;

        if ($query === null) {
            return response()->json([]);
        }

        $userQuery = User::find()->status(null)->limit($limit);

        if ($query) {
            $userQuery->search(urldecode((string)$query));
        }

        $customers = $userQuery->collect()->map(fn(User $user) => $this->customerToArray($user));

        return $this->asSuccess(data: compact('customers'));
    }

    public function customerAddresses(Request $request): Response
    {
        abort_unless($request->expectsJson(), 400);

        $id = $request->input('id');
        abort_if(!$id, 400, 'Missing user id');

        $page = (int)$request->input('page', 1);
        $limit = (int)$request->input('per_page', 10);
        $offset = ($page - 1) * $limit;

        $user = Users::getUserById((int)$id);

        if (!$user) {
            return $this->asFailure(t('User not found.', category: 'commerce'));
        }

        $addressElements = Address::find()
            ->ownerId($user->id)
            ->limit($limit)
            ->offset($offset)
            ->collect();

        $total = $addressElements->count();

        $addresses = $addressElements->map(fn(Address $address) => $address->toArray() + [
            'html' => \craft\helpers\Cp::elementCardHtml($address),
        ]);

        return $this->asSuccess(data: compact('addresses', 'total'));
    }

    public function orderAddress(Request $request): Response
    {
        abort_unless($request->expectsJson(), 400);

        $orderId = $request->input('orderId');
        $addressId = $request->input('addressId');
        abort_if(!$orderId || !$addressId, 400, 'Missing orderId or addressId');

        $order = app(Orders::class)->getOrderById((int)$orderId);

        if (!$order) {
            return $this->asFailure(t('Order not found.', category: 'commerce'));
        }

        /** @var Address|null $address */
        $address = Address::find()
            ->ownerId($order->id)
            ->id($addressId)
            ->one();

        if (!$address) {
            return $this->asFailure(t('Address not found.', category: 'commerce'));
        }

        return $this->asSuccess(data: [
            'address' => $address->toArray() + [
                'html' => \craft\helpers\Cp::elementCardHtml($address),
            ],
        ]);
    }

    public function validateAddress(Request $request): Response
    {
        abort_unless($request->expectsJson(), 400);

        $attributes = $request->input('address');
        abort_if(!$attributes, 400, 'Missing address');

        $address = new Address();
        $address->setAttributes($attributes);

        if (!$address->validate()) {
            return $this->asModelFailure(model: $address, message: t('Unable to validate address.', category: 'commerce'), modelName: 'address');
        }

        return $this->asSuccess();
    }

    public function createCustomer(Request $request): Response
    {
        abort_unless($request->expectsJson(), 400);

        $email = $request->input('email');
        abort_if(!$email, 400, 'Missing email');

        try {
            $user = Users::ensureUserByEmail($email);
            $user = $this->customerToArray($user);
        } catch (\Exception $e) {
            return $this->asFailure(message: $e->getMessage());
        }

        return $this->asSuccess(data: compact('user'));
    }

    public function loadCartUrl(Request $request): Response
    {
        abort_unless($request->expectsJson(), 400);
        abort_unless(currentUser()?->can('commerce-manageOrders'), 403);

        $number = $request->input('number');
        $id = $request->input('id');
        abort_if(!$number && !$id, 400, 'Missing number or id');

        $query = Order::find()->isCompleted(false);
        $cart = ($number ? $query->number($number) : $query->id((int)$id))->one();

        if (!$cart) {
            abort(404, 'Cart not found.');
        }

        return $this->asSuccess(data: [
            'url' => app(Carts::class)->getLoadCartUrl($cart),
        ]);
    }

    public function sendEmail(Request $request): Response
    {
        abort_unless($request->expectsJson(), 400);

        $id = $request->input('id');
        $orderId = $request->input('orderId');

        if ($id === null || $orderId === null) {
            return $this->asFailure(t('Bad Request', category: 'commerce'));
        }

        $order = Order::find()->id($orderId)->one();
        if ($order === null) {
            return $this->asFailure(t('Can not find order', category: 'commerce'));
        }

        $email = app(Emails::class)->getEmailById((int)$id, $order->storeId);
        if ($email === null || !$email->enabled) {
            return $this->asFailure(t('Can not find enabled email.', category: 'commerce'));
        }

        $originalLanguage = \Craft::$app->language;
        $originalFormattingLocale = \Craft::$app->formattingLocale;

        // Set language by email's set locale
        $language = $email->getRenderLanguage($order);
        Locale::switchAppLanguage($language);

        $orderData = $order->toArray();

        $success = true;
        $error = '';
        try {
            if (!app(Emails::class)->sendEmail($email, $order, null, $orderData, $error)) {
                $success = false;
            }
        } catch (\Exception) {
            $success = false;
        }

        // Set previous language back
        Locale::switchAppLanguage($originalLanguage, $originalFormattingLocale->id);

        if (!$success) {
            $error = $error ?: t('Could not send email', category: 'commerce');
            return $this->asFailure($error);
        }

        return $this->asSuccess();
    }

    public function updateOrderAddress(Request $request): Response
    {
        abort_unless($request->expectsJson(), 400);

        $orderId = $request->input('orderId');
        $addressId = $request->input('addressId');
        $type = $request->input('addressType');

        // Validate Address Type
        if (!in_array($type, ['shippingAddress', 'billingAddress'], true)) {
            return $this->asFailure(t('Not a valid address type', category: 'commerce'));
        }

        $order = app(Orders::class)->getOrderById((int)$orderId);
        if (!$order) {
            return $this->asFailure(t('Bad order ID.', category: 'commerce'));
        }

        $this->enforceEditOrderPermissions($order);

        // Return early if the address is already set.
        if ($order->{$type . 'Id'} == $addressId) {
            return $this->asSuccess();
        }

        // Validate Address Id
        $address = $addressId ? Address::find()->id($addressId)->one() : null;
        if (!$address) {
            return $this->asFailure(t('Bad address ID.', category: 'commerce'));
        }

        $order->{$type . 'Id'} = $address->id;

        if (!Elements::saveElement($order)) {
            return $this->asFailure(t('Could not update orders address.', category: 'commerce'));
        }

        return $this->asSuccess();
    }

    public function copyAddressToUser(Request $request): Response
    {
        abort_unless($request->expectsJson(), 400);

        $addressId = $request->input('addressId');
        $userId = $request->input('userId');
        abort_if(!$addressId || !$userId, 400, 'Missing addressId or userId');

        $address = Address::find()->id($addressId)->one();

        if (!$address) {
            return $this->asFailure(t('Address not found.', category: 'commerce'));
        }

        $user = Users::getUserById((int)$userId);

        if (!$user || !$user->getIsCredentialed()) {
            return $this->asFailure(t('Invalid user.', category: 'commerce'));
        }

        try {
            // Clone the address
            $newAddress = Elements::duplicateElement($address, [
                'owner' => $user,
                'primaryOwner' => $user,
            ]);
        } catch (\Exception $exception) {
            return $this->asFailure($exception->getMessage());
        }

        return $this->asSuccess(data: [
            'address' => $newAddress->toArray(),
        ]);
    }

    public function indexSourcesBadgeCounts(Request $request): Response
    {
        abort_unless($request->expectsJson(), 400);

        $site = \craft\helpers\Cp::requestedSite();
        $storeId = $site?->getStore()?->id;

        $counts = app(OrderStatuses::class)->getOrderCountByStatus($storeId);

        $total = array_reduce($counts, static fn($sum, $thing) => $sum + (int)$thing['orderCount'], 0);

        return $this->asSuccess(data: compact('counts', 'total'));
    }

    public function paymentModal(Request $request): Response
    {
        abort_unless($request->expectsJson(), 400);

        $orderId = $request->input('orderId');
        $paymentFormData = $request->input('paymentForm');

        $order = app(Orders::class)->getOrderById((int)$orderId);
        abort_unless($order !== null, 404, 'Order not found');
        $gateways = app(Gateways::class)->getAllGateways();

        if ($paymentAmount = $request->input('paymentAmount')) {
            $order->setPaymentAmount($paymentAmount);
        }
        if ($paymentCurrency = $request->input('paymentCurrency')) {
            $order->setPaymentCurrency($paymentCurrency);
        }

        $formHtml = '';
        /** @var Gateway $gateway */
        foreach ($gateways as $key => $gateway) {
            // If gateway adapter does no support backend cp payments.
            if ($gateway->availableForUseWithOrder($order) === false || !$gateway->cpPaymentsEnabled() || $gateway instanceof MissingGateway) {
                unset($gateways[$key]);
                continue;
            }

            // Add the errors and data back to the current form model.
            if ($gateway->id == $order->gatewayId) {
                $paymentFormModel = $gateway->getPaymentFormModel();

                if ($paymentFormData) {
                    // Re-add submitted data to payment form model
                    if (isset($paymentFormData['attributes'])) {
                        $paymentFormModel->setAttributes($paymentFormData['attributes']);
                    }

                    // Re-add errors to payment form model
                    if (isset($paymentFormData['errors'])) {
                        $paymentFormModel->addErrors($paymentFormData['errors']);
                    }
                }
            } else {
                $paymentFormModel = $gateway->getPaymentFormModel();
            }

            $paymentFormHtml = $gateway->getPaymentFormHtml([
                'paymentForm' => $paymentFormModel,
                'order' => $order,
            ]);

            $paymentFormHtml = Html::namespaceInputs($paymentFormHtml, PaymentForm::getPaymentFormNamespace($gateway->handle));

            $paymentFormHtml = template('commerce/_components/gateways/_modalWrapper', [
                'formHtml' => $paymentFormHtml,
                'gateway' => $gateway,
                'paymentForm' => $paymentFormModel,
                'order' => $order,
            ], TemplateMode::Cp);

            $formHtml .= $paymentFormHtml;
        }

        \Craft::$app->getView()->registerAssetBundle(InputmaskAsset::class);

        $modalHtml = template('commerce/orders/_paymentmodal', [
            'gateways' => $gateways,
            'order' => $order,
            'paymentForms' => $formHtml,
        ], TemplateMode::Cp);

        return $this->asSuccess(data: [
            'modalHtml' => $modalHtml,
            'headHtml' => HtmlStack::headHtml(),
            'footHtml' => HtmlStack::bodyHtml(),
        ]);
    }

    public function transactionCapture(Request $request): Response
    {
        $id = $request->input('id');
        $transaction = app(Transactions::class)->getTransactionById((int)$id);

        if ($transaction->canCapture()) {
            // capture transaction and display result
            $child = app(Payments::class)->captureTransaction($transaction);

            $message = $child->message ? ' (' . $child->message . ')' : '';

            if ($child->status == TransactionRecord::STATUS_SUCCESS) {
                $child->order?->updateOrderPaidInformation();
                return $this->asSuccess(t('Transaction captured successfully: {message}', ['message' => $message], category: 'commerce'));
            }

            return $this->asFailure(t('Couldn’t capture transaction: {message}', ['message' => $message], category: 'commerce'));
        }

        return $this->asFailure(t('Couldn’t capture transaction.', category: 'commerce'));
    }

    public function transactionRefund(Request $request): Response
    {
        $id = $request->input('id');

        $transaction = app(Transactions::class)->getTransactionById((int)$id);

        if (!$transaction) {
            return $this->asFailure(t('Can not find the transaction to refund', category: 'commerce'));
        }

        $amount = $request->input('amount');
        $amount = Money::toMoney(array_merge($amount, ['currency' => $transaction->paymentCurrency]));
        $amount = Money::toDecimal($amount);

        $note = $request->input('note');
        abort_if($note === null, 400, 'Missing note');

        if (!$amount || $amount <= 0) {
            $amount = $transaction->getRefundableAmount();
        }

        if ($amount <= 0 || $amount > $transaction->getRefundableAmount()) {
            $error = t('Can not refund amount greater than the remaining amount', category: 'commerce');
            return $this->asFailure($error);
        }

        if ($transaction->canRefund()) {
            try {
                // refund transaction and display result
                $child = app(Payments::class)->refundTransaction($transaction, $amount, $note);

                $message = $child->message ? ' (' . $child->message . ')' : '';

                if ($child->status == TransactionRecord::STATUS_SUCCESS || $child->status == TransactionRecord::STATUS_PROCESSING) {
                    $child->order?->updateOrderPaidInformation();
                    return $this->asSuccess(t('Transaction refunded successfully: {message}', ['message' => $message], category: 'commerce'));
                }

                return $this->asFailure(t('Couldn’t refund transaction: {message}', ['message' => $message], category: 'commerce'));
            } catch (RefundException $exception) {
                return $this->asFailure($exception->getMessage());
            }
        }

        return $this->asFailure(t('Couldn’t refund transaction.', category: 'commerce'));
    }

    public function paymentAmountData(Request $request): Response
    {
        abort_unless($request->expectsJson(), 400);

        $paymentCurrencies = app(PaymentCurrencies::class);
        $paymentCurrency = $request->input('paymentCurrency');
        $paymentAmount = $request->input('paymentAmount');
        $locale = $request->input('locale');
        $orderId = $request->input('orderId');
        abort_if(!$paymentCurrency || !$paymentAmount || !$locale || !$orderId, 400, 'Missing required param');

        /** @var Order $order */
        $order = Order::find()->id($orderId)->one();
        $baseCurrency = $order->currency;

        $paymentAmount = Money::toMoney(['value' => $paymentAmount, 'currency' => $baseCurrency, 'locale' => $locale]);
        $paymentAmount = Money::toDecimal($paymentAmount);

        $baseCurrencyPaymentAmount = (float)$paymentAmount;

        // Only convert if we have differing currencies
        if ($paymentCurrency !== $baseCurrency) {
            $baseCurrencyMoney = $paymentCurrencies->convertAmount(app(Currencies::class)->getTeller($paymentCurrency)->convertToMoney($paymentAmount), $baseCurrency, $order->getStore()->id);
            $baseCurrencyPaymentAmount = (float)$order->getTeller()->convertToString($baseCurrencyMoney);
        }
        $baseCurrencyPaymentAmountAsCurrency = t('Pay {amount} of {currency} on the order.', ['amount' => Currency::formatAsCurrency($baseCurrencyPaymentAmount, $baseCurrency), 'currency' => $baseCurrency], category: 'commerce');

        $outstandingBalance = $order->outstandingBalance;
        $outstandingBalanceAsCurrency = $order->outstandingBalanceAsCurrency;

        $message = '';
        if (Currency::round($baseCurrencyPaymentAmount, $baseCurrency) > Currency::round($outstandingBalance, $baseCurrency)) {
            $baseCurrencyPaymentAmount = $outstandingBalance;
            $baseCurrencyPaymentAmountAsCurrency = t('Pay {amount} of {currency} on the order.', ['amount' => $outstandingBalanceAsCurrency, 'currency' => $baseCurrency], category: 'commerce');
            $message = t('Order payment balance is {outstandingBalanceAsCurrency}. This is the maximum value that will be charged.', ['outstandingBalanceAsCurrency' => $outstandingBalanceAsCurrency], category: 'commerce');
        }

        return $this->asSuccess($message, data: [
            'paymentCurrency' => $paymentCurrency,
            'paymentAmount' => $paymentAmount,
            'outstandingBalance' => $outstandingBalance,
            'outstandingBalanceAsCurrency' => $outstandingBalanceAsCurrency,
            'baseCurrencyPaymentAmountAsCurrency' => $baseCurrencyPaymentAmountAsCurrency,
            'baseCurrencyPaymentAmount' => $baseCurrencyPaymentAmount,
        ]);
    }

    public function reassignModal(Request $request): CpModalResponse
    {
        abort_unless($request->expectsJson(), 400);

        $oldUserIds = $request->input('oldUserIds');
        abort_if(!$oldUserIds, 400, 'Missing oldUserIds');

        return new CpModalResponse()
            ->action('commerce/orders/reassign')
            ->contentHtml(fn() => \craft\helpers\Cp::elementSelectFieldHtml([
                'label' => t('Choose a new customer', category: 'commerce'),
                'name' => 'newUserId',
                'elementType' => User::class,
                'criteria' => [
                    'id' => array_map(fn($id) => "not $id", $oldUserIds),
                ],
                'single' => true,
            ]) .
                implode('', array_map(fn($id) => Html::hiddenInput('oldUserIds[]', $id), $oldUserIds)))
            ->submitButtonLabel(t('Reassign'));
    }

    public function reassign(Request $request): Response
    {
        abort_unless($request->expectsJson(), 400);

        $oldUserIds = array_map(fn($id) => (int)$id, $request->input('oldUserIds'));
        $newUserId = (int)$request->input('newUserId');

        if (!$newUserId) {
            return $this->asFailure(t('No new customer selected.', category: 'commerce'));
        }

        try {
            $count = app(Orders::class)->reassignOrders($oldUserIds, $newUserId);
        } catch (\Exception) {
            return $this->asFailure(t('Unable to reassign orders.', category: 'commerce'));
        }

        return $this->asSuccess(t('{type} reassigned.', [
            'type' => $count === 1 ? Order::displayName() : Order::pluralDisplayName(),
        ]));
    }

    public function removeCustomerDataModal(Request $request): CpModalResponse
    {
        abort_unless($request->expectsJson(), 400);

        $orderIds = array_map(fn($id) => (int)$id, $request->input('orderIds'));

        return new CpModalResponse()
            ->action('commerce/orders/remove-customer-data')
            ->contentHtml(fn() => Html::tag('p', t('Remove customer association and email from the {numOrders, plural, =1{order} other{orders}}. Optionally select additional customer data to remove below', [
                'numOrders' => count($orderIds),
            ], category: 'commerce')) .
                Html::beginTag('div') .
                \craft\helpers\Cp::checkboxSelectFieldHtml([
                    'label' => t('Customer data', category: 'commerce'),
                    'name' => 'customerData',
                    'options' => [
                        'billingAddressId' => t('Billing Address', category: 'commerce'),
                        'shippingAddressId' => t('Shipping Address', category: 'commerce'),
                        'orderCompletedEmail' => t('Completed Email', category: 'commerce'),
                    ],
                    'values' => null,
                    'showAllOption' => true,
                ]) .
                Html::endTag('div') .
                implode('', array_map(fn($id) => Html::hiddenInput('orderIds[]', (string)$id), $orderIds)))
            ->submitButtonLabel(t('Remove customer data', category: 'commerce'));
    }

    public function removeCustomerData(Request $request): Response
    {
        abort_unless($request->expectsJson(), 400);

        $orderIds = array_map(fn($id) => (int)$id, $request->input('orderIds'));
        $customerData = $request->input('customerData', []);
        $customerData = $customerData === '' ? [] : $customerData;

        $customerData = $customerData === '*' ? ['billingAddressId', 'shippingAddressId', 'orderCompletedEmail'] : $customerData;

        $dataToRemove = array_merge(['customerId', 'email'], $customerData);

        try {
            app(Orders::class)->removeCustomerData($orderIds, $dataToRemove);
        } catch (\Exception) {
            return $this->asFailure(t('Unable to remove order data.', category: 'commerce'));
        }

        return $this->asSuccess(t('Order customer data removed.', category: 'commerce'));
    }

    private function orderToArray(Order $order): array
    {
        // Remove custom fields
        $orderFields = array_keys($order->fields());

        sort($orderFields);

        // Remove unneeded fields
        $removeProps = [
            'hasDescendants',
            'makePrimaryShippingAddress',
            'shippingSameAsBilling',
            'billingSameAsShipping',
            'tempId',
            'resaving',
            'duplicateOf',
            'totalDescendants',
            'fieldLayoutId',
            'contentId',
            'trashed',
            'structureId',
            'url',
            'ref',
            'title',
            'slug',
        ];
        foreach ($removeProps as $removeProp) {
            $orderFields = array_filter($orderFields, fn($value) => $value !== $removeProp);
        }

        foreach ($order->getFieldLayout()->getCustomFields() as $field) {
            /** @var Field $field */
            $orderFields = array_filter($orderFields, fn($value) => $value !== $field->handle);
        }

        $extraFields = [
            'lineItems.snapshot',
            'billingAddress',
            'shippingAddress',
            'orderSite',
            'notices',
            'adminNotices',
            'loadCartUrl',
            'store',
            'totalCommittedStock',
            'lineItems.fulfilledTotalQuantity',
        ];

        $lineItems = $order->getLineItems();
        $purchasableCpEditUrlByPurchasableId = [];
        foreach ($lineItems as $lineItem) {
            if ($lineItem->type === LineItemType::Custom) {
                continue;
            }

            /** @var Purchasable|\CraftCms\Commerce\Purchasable\Elements\Purchasable|null $purchasable */
            $purchasable = $lineItem->getPurchasable();
            if (!$purchasable || isset($purchasableCpEditUrlByPurchasableId[$purchasable->id])) {
                continue;
            }

            if ($purchasable instanceof Variant) {
                $product = $purchasable->getOwner();
                $purchasableCpEditUrlByPurchasableId[$purchasable->id] = $product?->getCpEditUrl() ?? null;
            } else {
                $purchasableCpEditUrlByPurchasableId[$purchasable->id] = $purchasable->getCpEditUrl();
            }
        }

        $purchasableCpEditUrlByPurchasableId = array_filter($purchasableCpEditUrlByPurchasableId);

        $billingAddress = $order->getBillingAddress();
        $shippingAddress = $order->getShippingAddress();

        $subUnit = app(Currencies::class)->getSubunitFor($order->currency);

        $orderArray = $order->toArray($orderFields, $extraFields);

        if ($orderArray['customer'] && $orderArray['customer']['id'] && $customer = Users::getUserById($orderArray['customer']['id'])) {
            $orderArray['customer'] = $this->customerToArray($customer);
        }

        if ($billingAddress) {
            $orderArray['billingAddressHtml'] = \craft\helpers\Cp::elementCardHtml($billingAddress, [
                'showEditButton' => false,
            ]);
        }

        if ($shippingAddress) {
            $orderArray['shippingAddressHtml'] = \craft\helpers\Cp::elementCardHtml($shippingAddress, [
                'showEditButton' => false,
            ]);
        }

        if (!empty($orderArray['lineItems'])) {
            foreach ($orderArray['lineItems'] as &$lineItem) {
                $lineItem['price'] = $lineItem['price'] !== null ? I18N::getFormatter()->asDecimal($lineItem['price'], $subUnit) : null;
                $lineItem['promotionalPrice'] = $lineItem['promotionalPrice'] !== null ? I18N::getFormatter()->asDecimal($lineItem['promotionalPrice'], $subUnit) : null;

                $options = $lineItem['options'];
                $isAssociativeOptions = is_array($options) && !empty($options) && count(array_filter(array_keys($options), 'is_string')) === count($options);
                $lineItem['showForm'] = $isAssociativeOptions || (is_array($options) && empty($options));
                $lineItem['purchasableCpEditUrl'] = $purchasableCpEditUrlByPurchasableId[$lineItem['purchasableId']] ?? null;
            }
            unset($lineItem);
        }

        return $orderArray;
    }

    private function updateTemplateVariables(array &$variables): void
    {
        /** @var Order $order */
        $order = $variables['order'];

        $variables['ordersBodyClass'] = ' commerceorders-post-57';

        $variables['title'] = t('Order {reference}', ['reference' => $order->reference], category: 'commerce');

        if (!$order->isCompleted && $order->origin == Order::ORIGIN_CP) {
            $variables['title'] = t('New Order', category: 'commerce');
        }

        if (!$order->isCompleted && $order->origin == Order::ORIGIN_WEB) {
            $variables['title'] = t('Cart {number}', ['number' => $order->getShortNumber()], category: 'commerce');
        }

        $fieldLayout = $order->getFieldLayout();
        // The legacy FieldLayout::createForm()/FieldLayoutForm API is gone — form building now
        // goes through FieldLayoutCompiler (produces an immutable UiPayload) + UiHtmlRenderer
        // (renders that payload to HTML/tab data), matching cms-6's own EditElementController::
        // prepareEditor(). There's no more tabIdPrefix (namespace alone drives both input names
        // and DOM ids) — the static (read-only) form gets its own namespace so its tab ids never
        // collide with the dynamic form's; the dynamic (editable) form is left unnamespaced so its
        // submitted field names still match what setFieldValuesFromRequest('fields') expects.
        $renderer = app(UiHtmlRenderer::class);

        $staticPayload = app(FieldLayoutCompiler::class)->compile(
            $fieldLayout,
            $order,
            new UiContext(
                namespace: 'static_fields',
                mode: ControlMode::ReadOnly,
            ),
        );
        $dynamicPayload = app(FieldLayoutCompiler::class)->compile(
            $fieldLayout,
            $order,
            new UiContext(
                errors: $order->errors()->getMessages(),
                mode: ControlMode::Editable,
                refreshable: true,
            ),
        );

        $variables['staticFieldsHtml'] = $renderer->render($staticPayload);
        $variables['dynamicFieldsHtml'] = $renderer->render($dynamicPayload);

        $variables['tabs'] = [];

        $variables['tabs']['order-details'] = [
            'label' => t('Order Details', category: 'commerce'),
            'url' => '#orderDetailsTab',
            'class' => null,
        ];

        foreach ($renderer->tabMenu($staticPayload) as $tabId => $tab) {
            $tab['class'] .= ' custom-tab static';
            $variables['tabs'][$tabId] = $tab;
        }

        foreach ($renderer->tabMenu($dynamicPayload) as $tabId => $tab) {
            $tab['class'] .= ' custom-tab';
            $variables['tabs'][$tabId] = $tab;
        }

        $variables['tabs']['order-transactions'] = [
            'label' => t('Transactions', category: 'commerce'),
            'url' => '#transactionsTab',
            'class' => null,
        ];

        $variables['tabs']['order-history'] = [
            'label' => t('Status History', category: 'commerce'),
            'url' => '#orderHistoryTab',
            'class' => null,
        ];

        $variables['fullPageForm'] = true;

        $variables['paymentMethodsAvailable'] = false;

        if (empty($variables['paymentForm'])) {
            $gateway = $order->getGateway();

            if ($gateway && !$gateway instanceof MissingGateway) {
                $variables['paymentForm'] = $gateway->getPaymentFormModel();
            } else {
                $gateway = app(Gateways::class)->getAllGateways()->first();

                if ($gateway && !$gateway instanceof MissingGateway) {
                    $variables['paymentForm'] = $gateway->getPaymentFormModel();
                }
            }

            if ($gateway instanceof MissingGateway) {
                $variables['paymentMethodsAvailable'] = false;
            }
        }
    }

    private function registerJavascript(array $variables): void
    {
        /** @var Order $order */
        $order = $variables['order'];
        \Craft::$app->getView()->registerAssetBundle(CommerceOrderAsset::class);
        // Include the input mask asset for use in pricing fields
        \Craft::$app->getView()->registerAssetBundle(MoneyAsset::class);

        HtmlStack::js('window.orderEdit = {};', Position::BodyBegin);

        HtmlStack::js('window.orderEdit.autoSetNewCartAddresses = ' . \CraftCms\Cms\Support\Json::encode($order->getStore()->getAutoSetNewCartAddresses()) . ';', Position::BodyBegin);

        HtmlStack::js('window.orderEdit.orderId = ' . $order->id . ';', Position::BodyBegin);

        $orderStatuses = app(OrderStatuses::class)->getAllOrderStatuses($order->storeId)
            ->map(fn(OrderStatus $orderStatus) => $orderStatus->toArray(expand: ['uiLabel']))
            ->all();
        HtmlStack::js('window.orderEdit.orderStatuses = ' . \CraftCms\Cms\Support\Json::encode($orderStatuses) . ';', Position::BodyBegin);

        $orderSites = $order->getStore()->getSites()->all();
        HtmlStack::js('window.orderEdit.orderSites = ' . \CraftCms\Cms\Support\Json::encode(array_values($orderSites)) . ';', Position::BodyBegin);

        $lineItemStatuses = app(LineItemStatuses::class)->getAllLineItemStatuses($order->storeId)
            ->map(fn(LineItemStatus $lineItemStatus) => $lineItemStatus->toArray(expand: ['uiLabel']))
            ->all();

        HtmlStack::js('window.orderEdit.lineItemStatuses = ' . \CraftCms\Cms\Support\Json::encode($lineItemStatuses) . ';', Position::BodyBegin);

        $lineItemTypes = LineItemType::types();

        HtmlStack::js('window.orderEdit.lineItemTypes = ' . \CraftCms\Cms\Support\Json::encode($lineItemTypes) . ';', Position::BodyBegin);

        $taxCategories = app(TaxCategories::class)->getAllTaxCategoriesAsList();
        HtmlStack::js('window.orderEdit.taxCategories = ' . \CraftCms\Cms\Support\Json::encode(Arr::toArray($taxCategories)) . ';', Position::BodyBegin);

        $defaultTaxCategoryId = app(TaxCategories::class)->getDefaultTaxCategory()->id;
        HtmlStack::js('window.orderEdit.defaultTaxCategoryId = ' . \CraftCms\Cms\Support\Json::encode($defaultTaxCategoryId) . ';', Position::BodyBegin);

        $shippingCategories = app(ShippingCategories::class)->getAllShippingCategoriesAsList($order->storeId);
        HtmlStack::js('window.orderEdit.shippingCategories = ' . \CraftCms\Cms\Support\Json::encode(Arr::toArray($shippingCategories)) . ';', Position::BodyBegin);

        $defaultShippingCategoryId = app(ShippingCategories::class)->getDefaultShippingCategory($order->storeId)->id;
        HtmlStack::js('window.orderEdit.defaultShippingCategoryId = ' . \CraftCms\Cms\Support\Json::encode($defaultShippingCategoryId) . ';', Position::BodyBegin);

        $currentUser = currentUserElement();

        $permissions = Arr::mapWithKeys([
            'editUsers',
            'commerce-manageOrders',
            'commerce-editOrders',
            'commerce-deleteOrders',
        ], fn($permission) => [$permission => (bool)$currentUser?->can($permission)]);

        HtmlStack::js('window.orderEdit.currentUserPermissions = ' . \CraftCms\Cms\Support\Json::encode($permissions) . ';', Position::BodyBegin);
        HtmlStack::js('window.orderEdit.currentUserId = ' . \CraftCms\Cms\Support\Json::encode($currentUser?->id) . ';', Position::BodyBegin);

        HtmlStack::js('window.orderEdit.ordersIndexUrl = "' . Url::cpUrl('commerce/orders') . '"', Position::BodyBegin);
        HtmlStack::js('window.orderEdit.ordersIndexUrlHashed = "' . Crypt::encrypt('commerce/orders') . '"', Position::BodyBegin);
        HtmlStack::js('window.orderEdit.continueEditingUrl = "' . $order->cpEditUrl . '"', Position::BodyBegin);
        HtmlStack::js('window.orderEdit.userPhotoFallback = "' . \Craft::$app->getAssetManager()->getPublishedUrl('@app/web/assets/cp/dist', true, 'images/user.svg') . '"', Position::BodyBegin);

        // Pad the decimal mask with `#` to match the number of decimal places in the currency
        $subUnit = app(Currencies::class)->getSubunitFor($order->currency);
        $formattingLocale = I18N::getFormattingLocale();

        $currencyConfig = [
            'currency' => $order->currency,
            'decimals' => $subUnit,
            'decimalSeparator' => $formattingLocale->getNumberSymbol($formattingLocale::SYMBOL_DECIMAL_SEPARATOR),
            'groupSeparator' => $formattingLocale->getNumberSymbol($formattingLocale::SYMBOL_GROUPING_SEPARATOR),
        ];

        HtmlStack::js('window.orderEdit.currencyConfig = ' . \CraftCms\Cms\Support\Json::encode($currencyConfig), Position::BodyBegin);

        $customer = $order->customerId ? $order->getCustomer() : null;
        if ($customer) {
            $customer = $this->customerToArray($customer);
        }

        HtmlStack::js('window.orderEdit.originalCustomer = ' . \CraftCms\Cms\Support\Json::encode($customer, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT), Position::BodyBegin);

        $pdfUrls = app(Pdfs::class)->getAllEnabledPdfs($order->storeId)->map(fn(Pdf $pdf) => [
            'name' => $pdf->name,
            'url' => $order->getPdfUrl(null, $pdf->handle),
        ])->all();

        HtmlStack::js('window.orderEdit.pdfUrls = ' . \CraftCms\Cms\Support\Json::encode($pdfUrls) . ';', Position::BodyBegin);

        $emails = app(Emails::class)->getAllEnabledEmails($order->storeId);
        // Reset keys in case any have been removed, so the JS doesn't think it is an object
        $emails = array_values($emails->all());
        HtmlStack::js('window.orderEdit.emailTemplates = ' . \CraftCms\Cms\Support\Json::encode(Arr::toArray($emails)) . ';', Position::BodyBegin);

        $response = [];
        $response['order'] = $this->orderToArray($order);

        if ($order->hasErrors()) {
            $response['order']['errors'] = $order->getErrors();
            $response['errors'] = $order->getErrors();
            $response['error'] = t('The order is not valid.', category: 'commerce');
        }

        HtmlStack::js('window.orderEdit.data = ' . \CraftCms\Cms\Support\Json::encode($response, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT) . ';', Position::BodyBegin);

        $forceEdit = ($order->hasErrors() || !$order->isCompleted);

        HtmlStack::js('window.orderEdit.forceEdit = ' . \CraftCms\Cms\Support\Json::encode($forceEdit) . ';', Position::BodyBegin);

        $store = $order->getStore();
        HtmlStack::js('window.orderEdit.store = ' . \CraftCms\Cms\Support\Json::encode($store->toArray([], ['settings.locationAddress'])) . ';', Position::BodyBegin);
    }

    private function updateOrder(Order $order, $orderRequestData, bool $tryAutoSet = true): void
    {
        $order->setRecalculationMode($orderRequestData['order']['recalculationMode']);
        $order->reference = $orderRequestData['order']['reference'];

        $hasSetCustomer = false;
        $customerId = $orderRequestData['order']['customerId'] ?? null;
        if ($customerId && $customer = Users::getUserById((int)$customerId)) {
            $hasSetCustomer = true;
            $order->setCustomer($customer);
        } else {
            $order->setCustomer();
        }
        $order->couponCode = $orderRequestData['order']['couponCode'];
        $order->isCompleted = $orderRequestData['order']['isCompleted'];
        $order->orderStatusId = $orderRequestData['order']['orderStatusId'];
        $order->orderSiteId = $orderRequestData['order']['orderSiteId'];

        // Set the order language based on the `orderSiteId`
        if ($site = Sites::getSiteById($order->orderSiteId)) {
            $order->orderLanguage = $site->language;
        }

        $order->message = $orderRequestData['order']['message'];
        $order->shippingMethodHandle = $orderRequestData['order']['shippingMethodHandle'];
        $order->suppressEmails = $orderRequestData['order']['suppressEmails'] ?? false;

        $submittedBillingAddress = $orderRequestData['order']['billingAddress'] ?? null;
        $submittedShippingAddress = $orderRequestData['order']['shippingAddress'] ?? null;

        if ($tryAutoSet && $hasSetCustomer && $submittedShippingAddress === null && $submittedBillingAddress === null) {
            // Try and auto set addresses if the customer has changed and no address data is submitted
            // Remove any lingering addresses from previous saves
            if (!$order->isCompleted) {
                $order->setBillingAddress(null);
                $order->setShippingAddress(null);
            }

            $order->autoSetAddresses();
        } else {
            $getAddress = static function($address, Order $order, $title) {
                if ($address && ($address['id'] && ($address['ownerId'] != $order->id || isset($address['_copy'])))) {
                    if (isset($address['_copy'])) {
                        unset($address['_copy']);
                    }
                    $address = Elements::getElementById($address['id'], Address::class);
                    $address = Elements::duplicateElement($address, [
                        'owner' => $order,
                        'primaryOwner' => $order,
                        'title' => $title,
                    ]);
                } elseif ($address && ($address['id'] && $address['ownerId'] == $order->id)) {
                    /** @var Address|null $address */
                    $address = Address::find()->ownerId($address['ownerId'])->id($address['id'])->one();
                }

                return $address;
            };
            $billingAddress = $getAddress($submittedBillingAddress, $order, t('Billing Address', category: 'commerce'));
            $order->setBillingAddress($billingAddress);

            $shippingAddress = $getAddress($submittedShippingAddress, $order, t('Shipping Address', category: 'commerce'));
            $order->setShippingAddress($shippingAddress);

            if (array_key_exists('sourceBillingAddressId', $orderRequestData['order'])) {
                $order->sourceBillingAddressId = $orderRequestData['order']['sourceBillingAddressId'];
            }

            if (array_key_exists('sourceShippingAddressId', $orderRequestData['order'])) {
                $order->sourceShippingAddressId = $orderRequestData['order']['sourceShippingAddressId'];
            }
        }

        if (!$order->shippingMethodHandle) {
            // If no shipping method or it is being removed nullify the name
            $order->shippingMethodName = null;
        } elseif (!empty($orderRequestData['order']['shippingMethodName'])) {
            // If the shipping method name is being submitted, use it.
            // This is particularly useful for custom shipping methods as they can't be retrieved from the DB via their handle
            $order->shippingMethodName = $orderRequestData['order']['shippingMethodName'];
        } else {
            // Fallback to attempting to retrieve the shipping method
            $shippingMethod = app(ShippingMethods::class)->getShippingMethodByHandle($order->shippingMethodHandle, $order->storeId);
            if ($shippingMethod) {
                $order->shippingMethodName = $shippingMethod->name ?? null;
            }
        }

        // CP save has full control over all notices including admin ones
        $order->clearNotices(noticeTypes: [OrderNoticeType::Customer, OrderNoticeType::Admin]);

        // Create Notices on Order
        $notices = [];
        foreach ($orderRequestData['order']['notices'] ?? [] as $notice) {
            $orderNotice = new OrderNotice();
            $orderNotice->setAttributes(array_merge($notice, ['noticeType' => OrderNoticeType::Customer]));
            $notices[] = $orderNotice;
        }
        foreach ($orderRequestData['order']['adminNotices'] ?? [] as $notice) {
            $orderNotice = new OrderNotice();
            $orderNotice->setAttributes(array_merge($notice, ['noticeType' => OrderNoticeType::Admin]));
            $notices[] = $orderNotice;
        }
        $order->addNotices($notices);

        $dateOrdered = $orderRequestData['order']['dateOrdered'];
        if ($dateOrdered !== null) {
            if ($orderRequestData['order']['dateOrdered']['time'] == '') {
                $dateTime = new DateTime('now', new DateTimeZone($dateOrdered['timezone']));
                $dateOrdered['time'] = $dateTime->format('H:i');
            }

            if ($orderRequestData['order']['dateOrdered']['date'] == '' && $orderRequestData['order']['dateOrdered']['time'] == '') {
                $order->dateOrdered = null;
            } else {
                $newDateOrdered = DateTimeHelper::toDateTime($dateOrdered) ?: null;
                $order->dateOrdered = match (true) {
                    $newDateOrdered === null, $newDateOrdered instanceof DateTime => $newDateOrdered,
                    default => DateTime::createFromInterface($newDateOrdered),
                };
            }
        }

        if ($dateOrdered === null && $order->isCompleted) {
            $order->dateOrdered = null;
        }

        // If the customer was changed, the payment source or gateway may not be valid on the order for the new customer and we should unset it.
        try {
            $order->getPaymentSource();
            $order->getGateway();
        } catch (\Exception) {
            $order->paymentSourceId = null;
            $order->gatewayId = null;
        }

        $lineItems = [];
        $adjustments = [];

        foreach ($orderRequestData['order']['lineItems'] as $lineItemData) {
            // Normalize data
            $type = $lineItemData['type'] ?? LineItemType::Purchasable;
            if (is_string($type)) {
                $type = LineItemType::from($type);
            } elseif (is_array($type) && isset($type['value'])) {
                $type = LineItemType::from($type['value']);
            }

            $description = $lineItemData['description'] ?? null;
            $sku = $lineItemData['sku'] ?? null;
            $lineItemId = $lineItemData['id'] ?? null;
            $note = $lineItemData['note'] ?? '';
            $privateNote = $lineItemData['privateNote'] ?? '';
            $purchasableId = $lineItemData['purchasableId'];
            $lineItemStatusId = $lineItemData['lineItemStatusId'];
            $options = $lineItemData['options'] ?? [];
            $qty = $lineItemData['qty'] ?? 1;
            $shippingCategoryId = $lineItemData['shippingCategoryId'] ?? null;
            $taxCategoryId = $lineItemData['taxCategoryId'] ?? null;
            $hasFreeShipping = $lineItemData['hasFreeShipping'] ?? null;
            $isPromotable = $lineItemData['isPromotable'] ?? null;
            $isShippable = $lineItemData['isShippable'] ?? null;
            $isTaxable = $lineItemData['isTaxable'] ?? null;
            $uid = $lineItemData['uid'] ?? (string)\CraftCms\Cms\Support\Str::uuid();

            if ($lineItemId) {
                $lineItem = app(LineItems::class)->getLineItemById($lineItemId);
            } else {
                try {
                    $params = compact('options', 'qty', 'note', 'uid');
                    if ($type === LineItemType::Purchasable) {
                        $params['purchasableId'] = $purchasableId;
                    }

                    $lineItem = app(LineItems::class)->create($order, $params, $type);
                } catch (\Exception $exception) {
                    $order->addError('lineItems', $exception->getMessage());
                    continue;
                }
            }

            $lineItem->type = $type;

            $lineItem->purchasableId = $purchasableId;
            $lineItem->qty = $qty;
            $lineItem->note = $note;
            $lineItem->privateNote = $privateNote;
            $lineItem->lineItemStatusId = $lineItemStatusId;
            $lineItem->setOptions($options);
            $lineItem->uid = $uid;

            $lineItem->setOrder($order);

            if ($lineItem->type === LineItemType::Custom) {
                if ($description) {
                    $lineItem->setDescription($description);
                }

                if ($sku) {
                    $lineItem->setSku($sku);
                }

                if ($shippingCategoryId) {
                    $lineItem->shippingCategoryId = $shippingCategoryId;
                }

                if ($taxCategoryId) {
                    $lineItem->taxCategoryId = $taxCategoryId;
                }

                if ($hasFreeShipping !== null) {
                    $lineItem->setHasFreeShipping($hasFreeShipping);
                }

                if ($isPromotable !== null) {
                    $lineItem->setIsPromotable($isPromotable);
                }

                if ($isShippable !== null) {
                    $lineItem->setIsShippable($isShippable);
                }

                if ($isTaxable !== null) {
                    $lineItem->setIsTaxable($isTaxable);
                }
            }

            // Deleted a purchasable while we had a purchasable ID in memory on the order edit page, unset it.
            $customerIdForPurchasable = $orderRequestData['order']['customerId'] ?? false;
            if ($lineItem->type === LineItemType::Purchasable && $purchasableId && !app(Purchasables::class)->getPurchasableById((int)$purchasableId, (int)$orderRequestData['order']['orderSiteId'], $customerIdForPurchasable !== false ? (int)$customerIdForPurchasable : false)) {
                $lineItem->purchasableId = null;
            }

            if ($order->getRecalculationMode() == Order::RECALCULATION_MODE_NONE || $lineItem->type === LineItemType::Custom) {
                $promotionalPrice = $lineItemData['promotionalPrice'] ? Localization::normalizeNumber($lineItemData['promotionalPrice']) : null;
                $price = $lineItemData['price'] ? Localization::normalizeNumber($lineItemData['price']) : 0;

                $lineItem->setPromotionalPrice($promotionalPrice);
                $lineItem->setPrice($price);
            }

            if ($qty > 0) {
                $lineItems[] = $lineItem;
            }

            if ($order->getRecalculationMode() == Order::RECALCULATION_MODE_NONE) {
                foreach ($lineItemData['adjustments'] as $adjustmentData) {
                    $id = $adjustmentData['id'];

                    $adjustment = null;
                    if ($id) {
                        $adjustment = app(OrderAdjustments::class)->getOrderAdjustmentById($id);
                    }
                    if ($adjustment === null) {
                        $adjustment = new OrderAdjustment();
                    }

                    $adjustment->setOrder($order);
                    $adjustment->setLineItem($lineItem);
                    $adjustment->amount = $adjustmentData['amount'];
                    $adjustment->type = $adjustmentData['type'];
                    $adjustment->name = $adjustmentData['name'];
                    $adjustment->description = $adjustmentData['description'];
                    $adjustment->included = $adjustmentData['included'];
                    $adjustment->setSourceSnapshot($adjustmentData['sourceSnapshot']);

                    $adjustments[] = $adjustment;
                }
            }
        }

        $order->setLineItems($lineItems);

        // Only update the adjustments if the recalculation mode is none (manually updating adjustments)
        if ($order->getRecalculationMode() == Order::RECALCULATION_MODE_NONE) {
            foreach ($orderRequestData['order']['orderAdjustments'] as $adjustmentData) {
                $id = $adjustmentData['id'];

                $adjustment = null;
                if ($id) {
                    $adjustment = app(OrderAdjustments::class)->getOrderAdjustmentById($id);
                }
                if ($adjustment === null) {
                    $adjustment = new OrderAdjustment();
                }

                $adjustment->setOrder($order);
                $adjustment->amount = $adjustmentData['amount'];
                $adjustment->type = $adjustmentData['type'];
                $adjustment->name = $adjustmentData['name'];
                $adjustment->description = $adjustmentData['description'];
                $adjustment->included = $adjustmentData['included'];
                $adjustment->setSourceSnapshot($adjustmentData['sourceSnapshot']);

                $adjustments[] = $adjustment;
            }

            // add all the updated adjustments to the order
            $order->setAdjustments($adjustments);
        }
    }

    private function getTransactionsWithLevelsTableArray(array $transactions, int $level = 0): array
    {
        $return = [];
        $user = currentUserElement();
        foreach ($transactions as $transaction) {
            if (!Arr::contains($return, 'id', $transaction->id)) {
                $refundCapture = '';
                if ($user?->can('commerce-capturePayment') && $transaction->canCapture()) {
                    $refundCapture = template(
                        'commerce/orders/includes/_capture',
                        [
                            'currentUser' => $user,
                            'transaction' => $transaction,
                        ],
                        TemplateMode::Cp,
                    );
                } elseif ($user?->can('commerce-refundPayment') && $transaction->canRefund()) {
                    $refundCapture = template(
                        'commerce/orders/includes/_refund',
                        [
                            'currentUser' => $user,
                            'transaction' => $transaction,
                        ],
                        TemplateMode::Cp,
                    );
                }

                $transactionResponse = \CraftCms\Cms\Support\Json::decodeIfJson($transaction->response);
                if (is_array($transactionResponse)) {
                    $transactionResponse = \CraftCms\Cms\Support\Json::encode($transactionResponse, JSON_UNESCAPED_UNICODE | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS);
                }

                $transactionMessage = \CraftCms\Cms\Support\Json::decodeIfJson($transaction->message);
                $transactionMessage = \CraftCms\Cms\Support\Json::encode($transactionMessage, JSON_UNESCAPED_UNICODE | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS);

                $return[] = [
                    'id' => $transaction->id,
                    'level' => $level,
                    'type' => [
                        'label' => Html::encode(t(\CraftCms\Cms\Support\Str::title($transaction->type), category: 'commerce')),
                        'level' => $level,
                    ],
                    'status' => [
                        'key' => $transaction->status,
                        'label' => Html::encode(t(\CraftCms\Cms\Support\Str::title($transaction->status), category: 'commerce')),
                    ],
                    'paymentAmount' => $transaction->paymentAmountAsCurrency,
                    'amount' => $transaction->amountAsCurrency,
                    'gateway' => Html::encode($transaction->gateway->name ?? t('Missing Gateway', category: 'commerce')),
                    'date' => $transaction->dateUpdated ? $transaction->dateUpdated->format('H:i:s (jS M Y)') : '',
                    'info' => [
                        ['label' => Html::encode(t('Transaction ID', category: 'commerce')), 'type' => 'code', 'value' => $transaction->id],
                        ['label' => Html::encode(t('Transaction Hash', category: 'commerce')), 'type' => 'code', 'value' => $transaction->hash],
                        ['label' => Html::encode(t('Gateway Reference', category: 'commerce')), 'type' => 'code', 'value' => $transaction->reference],
                        ['label' => Html::encode(t('Gateway Message', category: 'commerce')), 'type' => 'text', 'value' => $transactionMessage],
                        ['label' => Html::encode(t('Note', category: 'commerce')), 'type' => 'text', 'value' => Html::encode($transaction->note)],
                        ['label' => Html::encode(t('Gateway Code', category: 'commerce')), 'type' => 'code', 'value' => $transaction->code],
                        ['label' => Html::encode(t('Converted Price', category: 'commerce')), 'type' => 'text', 'value' => $transaction->paymentAmountAsCurrency . ' <small class="light">(1 ' . $transaction->currency . ' = ' . $transaction->paymentRate . ' ' . $transaction->paymentCurrency . ')</small>'],
                        ['label' => Html::encode(t('Gateway Response', category: 'commerce')), 'type' => 'response', 'value' => $transactionResponse],
                    ],
                    'actions' => $refundCapture,
                ];

                if (!empty($transaction->childTransactions)) {
                    $childTransactions = $this->getTransactionsWithLevelsTableArray($transaction->childTransactions, $level + 1);

                    foreach ($childTransactions as $childTransaction) {
                        $return[] = $childTransaction;
                    }
                }
            }
        }

        return $return;
    }

    private function addLivePurchasableInfo(array $results, int $siteId, int|false|null $customerId = null): array
    {
        $purchasables = [];
        $store = app(Stores::class)->getStoreBySiteId($siteId);
        $baseCurrency = $store->getCurrency();

        $elementIdsByType = [];
        foreach ($results as $r) {
            if (!array_key_exists((string)$r['type'], $elementIdsByType)) {
                $elementIdsByType[$r['type']] = [];
            }
            $elementIdsByType[$r['type']][] = $r['id'];
        }

        $purchasablesById = [];
        foreach ($elementIdsByType as $type => $ids) {
            if (!class_exists($type)) {
                continue;
            }

            /** @var ElementQuery $query */
            $query = $type::find();

            if ($type::isLocalized()) {
                $query->siteId($siteId);
            }

            $query->status(null);

            if ($query instanceof PurchasableQuery) {
                $query->forCustomer($customerId);
            }

            $purchasablesById = [...$purchasablesById, ...$query->id($ids)->all()];
        }

        foreach ($results as $row) {
            /** @var PurchasableInterface|null $purchasable */
            $purchasable = Arr::first($purchasablesById, fn($p) => $p->id == $row['id']);
            if ($purchasable) {
                // @TODO Revisit purchasable price lookup once per-store currency handling is finalized
                $row['price'] = $purchasable->getSalePrice();
                $row['promotionalPrice'] = $purchasable->getPromotionalPrice();
                $row['priceAsCurrency'] = Money::toString(Money::toMoney(['value' => $purchasable->getSalePrice(), 'currency' => $baseCurrency]));
                $row['isAvailable'] = app(Purchasables::class)->isPurchasableAvailable($purchasable);
                $row['detail'] = [
                    'title' => t('Information', category: 'commerce'),
                    'content' => $purchasable->getSnapshot(),
                    'showAsList' => true,
                ];
                $row['newLineItemUid'] = (string)\CraftCms\Cms\Support\Str::uuid();
                $row['newLineItemOptionsSignature'] = LineItemHelper::generateOptionsSignature([]);
                $row['description'] = Html::encode($row['description']);
                $row['sku'] = Html::encode($row['sku']);
                $row['qty'] = '';
                $purchasables[] = $row;
            }
        }

        return $purchasables;
    }

    private function customerToArray(User $customer): array
    {
        $totalAddresses = Address::find()->ownerId($customer->id)->count();

        return $customer->toArray(expand: ['photo']) + [
            'cpEditUrl' => $customer->getCpEditUrl(),
            'totalAddresses' => $totalAddresses,
            'photoThumbHtml' => $customer->getThumbHtml(100),

            // @TODO Remove `photoThumbUrl` once the order edit Vue UI is updated to use `photoThumbHtml` instead
            'photoThumbUrl' => '',
        ];
    }

    protected function enforceManageOrderPermissions(Order $order): void
    {
        abort_unless(($user = currentUserElement()) && $order->canView($user), 403, 'User not authorized to view this order.');
    }

    protected function enforceEditOrderPermissions(Order $order): void
    {
        abort_unless(($user = currentUserElement()) && $order->canSave($user), 403, 'User not authorized to save this order.');
    }
}

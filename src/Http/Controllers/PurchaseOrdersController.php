<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Http\Controllers;

use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Http\Controllers\Concerns\RedirectsToShownSource;
use CraftCms\Cms\Http\Requests\ElementIndexRequest;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Support\Facades\Drafts;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use CraftCms\Commerce\Http\ViewModels\PurchaseOrderIndexViewModel;
use CraftCms\Commerce\Inventory\InventoryLocations;
use CraftCms\Commerce\PurchaseOrder\Data\PurchaseOrderDetail;
use CraftCms\Commerce\PurchaseOrder\Elements\PurchaseOrder;
use CraftCms\Commerce\PurchaseOrder\PurchaseOrders;
use CraftCms\Commerce\Store\Stores;
use CraftCms\Commerce\Ui\Controls\TransferReceive;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\t;

readonly class PurchaseOrdersController
{
    use RedirectsToShownSource;
    use RespondsWithFlash;

    public function index(ElementIndexRequest $request): InertiaResponse|RedirectResponse
    {
        $user = currentUserElement();
        abort_unless($user?->can('commerce-managePurchaseOrders') || $user?->can('commerce-receivePurchaseOrders'), 403);

        $viewModel = new PurchaseOrderIndexViewModel($request);

        return $this->shownSourceRedirect($request, $viewModel, false)
            ?? Inertia::render('commerce::inventory/purchase-orders/Index', [$viewModel]);
    }

    public function create(): Response
    {
        $user = currentUserElement();
        abort_unless($user !== null, 401);

        $purchaseOrder = new PurchaseOrder();
        abort_unless($purchaseOrder->canSave($user), 403, 'User not authorized to save this purchase order.');

        // The editor posts the element's own values, so its defaults must be set here rather than on the controls
        $purchaseOrder->destinationLocationId = app(InventoryLocations::class)->getAllInventoryLocations()->first()?->id;
        $purchaseOrder->currency = app(Stores::class)->getPrimaryStore()?->getCurrency()?->getCode();

        $purchaseOrder->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);

        if (!Drafts::saveElementAsDraft($purchaseOrder, $user->id, null, null, false)) {
            return $this->asModelFailure($purchaseOrder, t('Couldn’t create {type}.', [
                'type' => PurchaseOrder::lowerDisplayName(),
            ]), 'purchaseOrder');
        }

        $editUrl = $purchaseOrder->getCpEditUrl();

        if (!request()->expectsJson()) {
            return redirect(Url::urlWithParams($editUrl, ['fresh' => 1]));
        }

        return $this->asModelSuccess($purchaseOrder, t('{type} created.', [
            'type' => PurchaseOrder::displayName(),
        ]), 'purchaseOrder', ['cpEditUrl' => $editUrl]);
    }

    public function markAsOrdered(Request $request): Response
    {
        $purchaseOrder = $this->resolvePurchaseOrder($request);
        Gate::authorize('save', $purchaseOrder);

        // Order once, so a repeated submission can't add the items to incoming stock twice
        $lock = $this->lock($purchaseOrder->id);
        if ($lock === null) {
            return $this->asFailure(t('Another request is already updating this purchase order.', category: 'commerce'));
        }

        try {
            $purchaseOrder = $this->resolvePurchaseOrder($request);

            if (!app(PurchaseOrders::class)->markAsOrdered($purchaseOrder)) {
                return $this->asModelFailure($purchaseOrder, t('Couldn’t mark purchase order as ordered.', category: 'commerce'), 'purchaseOrder');
            }
        } finally {
            $lock->release();
        }

        return $this->asSuccess(t('Purchase order marked as ordered.', category: 'commerce'));
    }

    public function close(Request $request): Response
    {
        $purchaseOrder = $this->resolvePurchaseOrder($request);
        Gate::authorize('save', $purchaseOrder);

        $lock = $this->lock($purchaseOrder->id);
        if ($lock === null) {
            return $this->asFailure(t('Another request is already updating this purchase order.', category: 'commerce'));
        }

        try {
            // Reload while holding the lock, so it reflects any receipt that just finished
            $purchaseOrder = $this->resolvePurchaseOrder($request);

            if (!app(PurchaseOrders::class)->close($purchaseOrder)) {
                return $this->asFailure(t('Only ordered or partially received purchase orders can be closed.', category: 'commerce'));
            }
        } finally {
            $lock->release();
        }

        return $this->asSuccess(t('Purchase order closed.', category: 'commerce'));
    }

    /**
     * The form shown by the “Receive Inventory” modal. Its values are posted to {@see receive()}.
     */
    public function prepareReceiveModal(Request $request, UiResolver $uiResolver): JsonResponse
    {
        abort_unless($request->expectsJson(), 400);

        $purchaseOrder = $this->resolvePurchaseOrder($request);
        Gate::authorize('receive', $purchaseOrder);

        $rows = array_map(fn(PurchaseOrderDetail $detail) => [
            'uid' => $detail->uid,
            // The product's name and the supplier's SKU, which is what the delivery's packing slip shows
            'label' => ($detail->getInventoryItem()?->getPurchasable()?->getDescription() ?: $detail->inventoryItemDescription)
                . ($detail->supplierSku ? " ($detail->supplierSku)" : ''),
            'quantity' => $detail->quantity,
            'accepted' => $detail->quantityAccepted,
            'rejected' => $detail->quantityRejected,
            'deletedMessage' => $detail->inventoryItemId === null
                ? t('“{name}” deleted.', ['name' => $detail->inventoryItemDescription])
                : null,
        ], $purchaseOrder->getDetails());

        $ui = Ui::make([
            Field::make(null, TransferReceive::make('details')->rows($rows)->showOutstanding()),
        ]);

        return new JsonResponse([
            'ui' => $uiResolver->resolve($ui, new UiContext()),
            'title' => t('Receive Purchase Order', category: 'commerce'),
            'submitLabel' => t('Receive', category: 'commerce'),
        ]);
    }

    public function receive(Request $request): Response
    {
        $details = $request->input('details') ?? [];
        abort_unless(is_array($details), 400, 'Invalid purchase order details.');

        $purchaseOrder = $this->resolvePurchaseOrder($request);
        Gate::authorize('receive', $purchaseOrder);

        // Receive one delivery at a time, so concurrent requests can't each receive the same outstanding quantity
        $lock = $this->lock($purchaseOrder->id);
        if ($lock === null) {
            return $this->asFailure(t('Another request is already updating this purchase order.', category: 'commerce'));
        }

        try {
            $purchaseOrder = $this->resolvePurchaseOrder($request);
            abort_unless($purchaseOrder->canBeReceived(), 400, 'Only an ordered purchase order can be received.');

            // Surplus goes straight to available stock, so accepting it needs the stock levels permission
            $allowSurplus = (bool)currentUserElement()?->can('commerce-manageInventoryStockLevels');

            try {
                app(PurchaseOrders::class)->receive($purchaseOrder, $details, $allowSurplus);
            } catch (InvalidArgumentException $e) {
                return $this->asFailure($e->getMessage());
            } catch (\Throwable $e) {
                Log::error('Failed to receive purchase order: ' . $e->getMessage(), ['exception' => $e]);
                return $this->asFailure(t('Failed to receive purchase order: {error}', ['error' => $e->getMessage()], category: 'commerce'));
            }
        } finally {
            $lock->release();
        }

        return $this->asSuccess(t('Inventory received.', category: 'commerce'));
    }

    private function lock(int $purchaseOrderId): ?\Illuminate\Contracts\Cache\Lock
    {
        $lock = Cache::lock("commercePurchaseOrder:$purchaseOrderId", 30);

        try {
            $lock->block(15);
        } catch (LockTimeoutException) {
            return null;
        }

        return $lock;
    }

    private function resolvePurchaseOrder(Request $request): PurchaseOrder
    {
        abort_if(!is_numeric($request->input('purchaseOrderId')), 400, 'Invalid purchaseOrderId');

        $purchaseOrderId = $request->integer('purchaseOrderId');
        abort_if(!$purchaseOrderId, 400, 'Missing purchaseOrderId');

        $purchaseOrder = PurchaseOrder::find()->id($purchaseOrderId)->status(null)->one();
        abort_if($purchaseOrder === null, 404);

        return $purchaseOrder;
    }
}

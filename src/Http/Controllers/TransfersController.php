<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Http\Controllers;

use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Http\Controllers\Concerns\RedirectsToShownSource;
use CraftCms\Cms\Http\Requests\ElementIndexRequest;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Support\Facades\Drafts;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use CraftCms\Commerce\Http\ViewModels\TransferIndexViewModel;
use CraftCms\Commerce\Transfer\Data\TransferDetail;
use CraftCms\Commerce\Transfer\Elements\Transfer;
use CraftCms\Commerce\Transfer\Transfers;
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

readonly class TransfersController
{
    use RedirectsToShownSource;
    use RespondsWithFlash;

    public function create(): Response
    {
        $user = currentUserElement();
        abort_unless($user !== null, 401);

        $transfer = new Transfer();

        abort_unless($transfer->canSave($user), 403, 'User not authorized to save this transfer.');

        $transfer->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
        $success = Drafts::saveElementAsDraft($transfer, $user->id, null, null, false);

        if (!$success) {
            return $this->asModelFailure($transfer, t('Couldn’t create {type}.', [
                'type' => Transfer::lowerDisplayName(),
            ]), 'transfer');
        }

        $editUrl = $transfer->getCpEditUrl();

        $response = $this->asModelSuccess($transfer, t('{type} created.', [
            'type' => Transfer::displayName(),
        ]), 'transfer', array_filter([
            'cpEditUrl' => request()->isCpRequest() ? $editUrl : null,
        ]));

        if (!request()->expectsJson()) {
            return redirect(\CraftCms\Cms\Support\Url::urlWithParams($editUrl, [
                'fresh' => 1,
            ]));
        }

        return $response;
    }

    public function index(ElementIndexRequest $request): InertiaResponse|RedirectResponse
    {
        $viewModel = new TransferIndexViewModel($request);

        return $this->shownSourceRedirect($request, $viewModel, false)
            ?? Inertia::render('commerce::inventory/transfers/Index', [$viewModel]);
    }

    public function markAsPending(Request $request): Response
    {
        abort_if(!is_numeric($request->input('transferId')), 400, 'Invalid transferId');

        $transferId = $request->integer('transferId');
        abort_if(!$transferId, 400, 'Missing transferId');

        $transfer = Transfer::find()->id($transferId)->status(null)->one();
        abort_if($transfer === null, 404);

        if (!app(Transfers::class)->markAsPending($transfer)) {
            return $this->asFailure(t('Couldn’t mark transfer as pending.', category: 'commerce'));
        }

        return $this->asSuccess(t('Transfer marked as pending.', category: 'commerce'));
    }

    /**
     * The Form shown by the “Receive Inventory” modal. Its values are posted to {@see receive()}
     * along with the `transferId`.
     */
    public function prepareReceiveModal(Request $request, UiResolver $uiResolver): JsonResponse
    {
        abort_unless($request->expectsJson(), 400);

        $transfer = $this->resolveReceivableTransfer($request);

        $rows = array_map(fn(TransferDetail $detail) => [
            'uid' => $detail->uid,
            'label' => $detail->inventoryItemDescription,
            'quantity' => $detail->quantity,
            'accepted' => $detail->quantityAccepted,
            'rejected' => $detail->quantityRejected,
            'deletedMessage' => $detail->inventoryItemId === null
                ? t('“{name}” deleted.', ['name' => $detail->inventoryItemDescription])
                : null,
        ], $transfer->getDetails());

        // TODO: Add “Accept all remaining” / “Reject all remaining” shortcuts.
        $ui = Ui::make([
            Field::make(null, TransferReceive::make('details')->rows($rows)),
        ]);

        return new JsonResponse([
            'ui' => $uiResolver->resolve($ui, new UiContext()),
            'title' => t('Receive Transfer', category: 'commerce'),
            'submitLabel' => t('Receive', category: 'commerce'),
        ]);
    }

    public function receive(Request $request): Response
    {
        $details = $request->input('details') ?? [];
        abort_unless(is_array($details), 400, 'Invalid transfer details.');

        $transferId = $request->integer('transferId');
        abort_if(!$transferId, 400, 'Missing transferId');

        // Receive one transfer at a time, so concurrent requests can't each receive the same remaining quantity
        $lock = Cache::lock("commerceTransferReceive:$transferId", 30);

        try {
            $lock->block(15);
        } catch (LockTimeoutException) {
            return $this->asFailure(t('Another request is already receiving this transfer.', category: 'commerce'));
        }

        try {
            // Load the transfer while holding the lock, so it reflects any receipt that just finished
            $transfer = $this->resolveReceivableTransfer($request);

            // Surplus goes straight to available stock, so accepting it needs the stock levels permission
            $allowSurplus = (bool)currentUserElement()?->can('commerce-manageInventoryStockLevels');

            try {
                app(Transfers::class)->receive($transfer, $details, $allowSurplus);
            } catch (InvalidArgumentException $e) {
                return $this->asFailure($e->getMessage());
            } catch (\Throwable $e) {
                Log::error('Failed to save transfer details: ' . $e->getMessage(), ['exception' => $e]);
                return $this->asFailure(t('Failed to receive transfer: {error}', ['error' => $e->getMessage()], category: 'commerce'));
            }
        } finally {
            $lock->release();
        }

        return $this->asSuccess(t('Updated', category: 'commerce'));
    }

    private function resolveReceivableTransfer(Request $request): Transfer
    {
        $transferId = $request->integer('transferId');
        abort_if(!$transferId, 400, 'Missing transferId');

        $transfer = Transfer::find()->id($transferId)->one();
        abort_if($transfer === null, 404);
        Gate::authorize('save', $transfer);
        abort_unless($transfer->canBeReceived(), 400, 'Only a pending transfer can be received.');

        return $transfer;
    }
}

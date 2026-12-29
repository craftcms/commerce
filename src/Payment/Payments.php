<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Payment;

use CraftCms\Cms\Support\Facades\Template;
use CraftCms\Cms\View\TemplateMode;
use CraftCms\Commerce\Helpers\Currency;
use CraftCms\Commerce\Order\Elements\Order;
use CraftCms\Commerce\Payment\Data\Transaction;
use CraftCms\Commerce\Payment\Events\PaymentCompleted;
use CraftCms\Commerce\Payment\Events\PaymentProcessed;
use CraftCms\Commerce\Payment\Events\PaymentProcessing;
use CraftCms\Commerce\Payment\Events\TransactionCaptured;
use CraftCms\Commerce\Payment\Events\TransactionCapturing;
use CraftCms\Commerce\Payment\Events\TransactionRefunded;
use CraftCms\Commerce\Payment\Events\TransactionRefunding;
use CraftCms\Commerce\Payment\Exceptions\PaymentException;
use CraftCms\Commerce\Payment\Exceptions\RefundException;
use CraftCms\Commerce\Payment\Exceptions\TransactionException;
use CraftCms\Commerce\Payment\Forms\BasePaymentForm;
use CraftCms\Commerce\Payment\Gateway\Contracts\RequestResponseInterface;
use CraftCms\Commerce\Payment\Models\Transaction as TransactionRecord;
use CraftCms\Commerce\Plugin;
use CraftCms\Commerce\Store\Data\Store;
use Exception;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Twig\Error\LoaderError;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;
use function CraftCms\Cms\t;

#[Singleton]
class Payments
{
    public const string EVENT_AFTER_COMPLETE_PAYMENT = 'afterCompletePayment';

    public const string EVENT_BEFORE_CAPTURE_TRANSACTION = 'beforeCaptureTransaction';

    public const string EVENT_AFTER_CAPTURE_TRANSACTION = 'afterCaptureTransaction';

    public const string EVENT_BEFORE_REFUND_TRANSACTION = 'beforeRefundTransaction';

    public const string EVENT_AFTER_REFUND_TRANSACTION = 'afterRefundTransaction';

    public const string EVENT_BEFORE_PROCESS_PAYMENT = 'beforeProcessPaymentEvent';

    public const string EVENT_AFTER_PROCESS_PAYMENT = 'afterProcessPaymentEvent';

    public function __construct(private readonly Plugin $plugin)
    {
    }

    /**
     * Process a payment.
     *
     * @param string|null $redirect a string parameter by reference that will contain the redirect URL, if any
     * @param Transaction|null $transaction the transaction
     * @param array|null $redirectData the additional data the gateway might need to redirect the user to the payment page. This is useful for ajax payment responses.
     * @param Response|null $redirectResponse the response that sends the customer to the gateway, when the gateway needs a POST redirect
     * @throws PaymentException if the payment was unsuccessful
     */
    public function processPayment(Order $order, BasePaymentForm $form, ?string &$redirect, ?Transaction &$transaction, ?array &$redirectData = [], ?Response &$redirectResponse = null): void
    {
        // Raise the 'beforeProcessPaymentEvent' event
        $event = new PaymentProcessing(order: $order, form: $form);
        event($event);

        if (!$event->isValid) {
            // This error potentially is going to be displayed in the frontend, so we have to be vague about it.
            // Long story short - a plugin said "no."
            throw new PaymentException(t('Unable to make payment at this time.', category: 'commerce'));
        }

        // Order could have zero totalPrice and already considered 'paid'. Free orders complete immediately.
        $paymentStrategy = $order->getStore()->getFreeOrderPaymentStrategy();
        if (!$order->hasOutstandingBalance() && !$order->datePaid && $paymentStrategy === Store::FREE_ORDER_PAYMENT_STRATEGY_COMPLETE) {
            $order->updateOrderPaidInformation();

            if ($order->isCompleted) {
                return;
            }
        }

        $gateway = $order->getGateway();
        if (!$gateway) {
            throw new \RuntimeException(t('Missing Gateway', category: 'commerce'));
        }

        //choosing default action
        /** @phpstan-ignore-next-line property.notFound (paymentType is declared on legacy craft\commerce\base\Gateway, which implements GatewayInterface via the class_alias chain, which PHPStan can't trace) */
        $defaultAction = $gateway->paymentType;
        $defaultAction = ($defaultAction === TransactionRecord::TYPE_PURCHASE) ? $defaultAction : TransactionRecord::TYPE_AUTHORIZE;

        if ($defaultAction === TransactionRecord::TYPE_AUTHORIZE) {
            if (!$gateway->supportsAuthorize()) {
                throw new PaymentException(t('Gateway doesn’t support authorize', category: 'commerce'));
            }
        } elseif (!$gateway->supportsPurchase()) {
            throw new PaymentException(t('Gateway doesn’t support purchase', category: 'commerce'));
        }

        //creating order, transaction and request
        $transaction = app(Transactions::class)->createTransaction($order, null, $defaultAction);

        try {
            $response = match ($defaultAction) {
                TransactionRecord::TYPE_PURCHASE => $gateway->purchase($transaction, $form),
                TransactionRecord::TYPE_AUTHORIZE => $gateway->authorize($transaction, $form),
            };

            $this->updateTransaction($transaction, $response);

            $afterEvent = new PaymentProcessed(order: $order, form: $form);
            $afterEvent->transaction = $transaction;
            $afterEvent->response = $response;
            event($afterEvent);

            // For redirects or unsuccessful transactions, save the transaction before bailing
            if ($response->isRedirect()) {
                $redirectResponse = $this->handleRedirect($response, $redirect, $redirectData);
                return;
            }

            if (!in_array($transaction->status, [TransactionRecord::STATUS_SUCCESS, TransactionRecord::STATUS_PROCESSING])) {
                throw new PaymentException($transaction->message);
            }

            // Success!
            $order->updateOrderPaidInformation();
        } catch (Exception $e) {
            $transaction->status = TransactionRecord::STATUS_FAILED;
            $transaction->message = $e->getMessage();

            // If this transactions is already saved, don't even try.
            if (!$transaction->id) {
                $this->saveTransaction($transaction);
            }

            Log::error($e->getMessage(), ['exception' => $e]);
            throw new PaymentException($e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * Capture a transaction.
     *
     * @throws TransactionException if something went wrong when saving the transaction
     */
    public function captureTransaction(Transaction $transaction): Transaction
    {
        // Raise 'beforeCaptureTransaction' event
        $beforeEvent = new TransactionCapturing(transaction: $transaction);
        event($beforeEvent);

        $transaction = $this->capture($transaction);

        // Raise 'afterCaptureTransaction' event
        $afterEvent = new TransactionCaptured(transaction: $transaction);
        event($afterEvent);

        return $transaction;
    }

    /**
     * Refund a transaction.
     *
     * @param float|null $amount the amount to refund or null for full amount.
     * @param string $note the administrators note on the refund
     * @throws RefundException if something went wrong during the refund.
     */
    public function refundTransaction(Transaction $transaction, ?float $amount = null, string $note = ''): Transaction
    {
        // Serialize refunds of the same parent transaction, so concurrent requests can't each refund the same remaining amount
        $lock = Cache::lock('commerceRefundTransaction:' . $transaction->id, 60);

        try {
            $lock->block(15);
        } catch (LockTimeoutException) {
            throw new RefundException(t('Couldn’t refund transaction.', category: 'commerce'));
        }

        try {
            // A negative refund would increase the remaining amount
            if ($amount !== null && $amount < 0) {
                throw new RefundException(t('Couldn’t refund transaction.', category: 'commerce'));
            }

            // Validate the amount as refund() will round it
            if ($amount !== null) {
                $roundedAmount = Currency::round($amount, $transaction->paymentCurrency);

                // refund() treats zero as the full amount, so an amount that rounds to zero would refund everything
                if ($amount > 0 && $roundedAmount == 0) {
                    throw new RefundException(t('Couldn’t refund transaction.', category: 'commerce'));
                }

                $amount = $roundedAmount;
            }

            // Check the remaining amount now that we hold the lock
            $refundableAmount = $transaction->getRefundableAmount();

            if ($refundableAmount <= 0 || ($amount !== null && $amount > $refundableAmount)) {
                throw new RefundException(t('Can not refund amount greater than the remaining amount', category: 'commerce'));
            }

            // Raise 'beforeRefundTransaction' event
            $beforeEvent = new TransactionRefunding(transaction: $transaction, amount: $amount);
            event($beforeEvent);

            $refundTransaction = $this->refund($transaction, $amount, $note);

            // Raise 'afterRefundTransaction' event
            $afterEvent = new TransactionRefunded(transaction: $transaction, amount: $amount);
            $afterEvent->refundTransaction = $refundTransaction;
            event($afterEvent);

            return $refundTransaction;
        } finally {
            $lock->release();
        }
    }

    /**
     * Process return from off-site payment.
     *
     * @throws Throwable
     * @throws \CraftCms\Commerce\Order\Exceptions\OrderStatusException
     * @throws \CraftCms\Cms\Element\Queries\Exceptions\ElementNotFoundException
     */
    public function completePayment(Transaction $transaction, ?string &$customError, ?string &$redirect = null, ?Response &$redirectResponse = null): bool
    {
        // Only transactions with the status of "redirect" can be completed
        if (!in_array($transaction->status, [TransactionRecord::STATUS_REDIRECT, TransactionRecord::STATUS_SUCCESS], true)) {
            $customError = $transaction->message;

            return false;
        }

        $transactionLockName = 'commerceTransaction:' . $transaction->hash;
        $lock = Cache::lock($transactionLockName, 60);
        try {
            $lock->block(15);
        } catch (LockTimeoutException) {
            throw new Exception('Unable to acquire a lock for transaction: ' . $transaction->hash);
        }

        // Make sure we have the latest transaction data
        $transaction = app(Transactions::class)->getTransactionByHash($transaction->hash);

        // If it's successful already, we're good.
        if (app(Transactions::class)->isTransactionSuccessful($transaction)) {
            $transaction->getOrder()->updateOrderPaidInformation();
            $lock->release();
            return true;
        }

        // Load payment driver for the transaction we are trying to complete
        $gateway = $transaction->getGateway();

        switch ($transaction->type) {
            case TransactionRecord::TYPE_PURCHASE:
                $response = $gateway->completePurchase($transaction);
                break;
            case TransactionRecord::TYPE_AUTHORIZE:
                $response = $gateway->completeAuthorize($transaction);
                break;
            default:
                $lock->release();
                return false;
        }

        $childTransaction = app(Transactions::class)->createTransaction(null, $transaction);
        $this->updateTransaction($childTransaction, $response);

        // Success can mean 2 things in this context.
        // 1) The transaction completed successfully with the gateway, and is now marked as complete.
        // 2) The result of the gateway request was successful but also got a redirect response. We now need to redirect if $redirect is not null.
        $success = $response->isSuccessful() || $response->isProcessing();
        $isParentTransactionRedirect = ($transaction->status === TransactionRecord::STATUS_REDIRECT);

        if ($success) {
            if ($transaction->status === TransactionRecord::STATUS_SUCCESS || ($isParentTransactionRedirect && $childTransaction->status == TransactionRecord::STATUS_SUCCESS)) {
                $transaction->getOrder()->updateOrderPaidInformation();
            }

            if ($isParentTransactionRedirect && $childTransaction->status == TransactionRecord::STATUS_PROCESSING) {
                $transaction->getOrder()->markAsComplete();
            }
        }

        $completeEvent = new PaymentCompleted(transaction: $transaction);
        event($completeEvent);

        $redirectData = [];
        if ($response->isRedirect() && $transaction->status === TransactionRecord::STATUS_REDIRECT) {
            $lock->release();
            $redirectResponse = $this->handleRedirect($response, $redirect, $redirectData);

            return $success;
        }

        if (!$success) {
            $customError = $response->getMessage();
        }

        $lock->release();

        return $success;
    }

    /**
     * Handles a redirect. GET redirects set `$redirect`, and POST redirects return a page that submits
     * the redirect data to the gateway.
     *
     * @param-out string $redirect
     * @param-out array $redirectData
     * @throws LoaderError
     * @throws RuntimeError
     * @throws SyntaxError
     * @throws \Exception
     */
    private function handleRedirect(RequestResponseInterface $response, ?string &$redirect, ?array &$redirectData): ?Response
    {
        // If the gateway tells is it is a GET redirect, let them
        $redirect = $response->getRedirectUrl();
        $redirectData = $response->getRedirectData();

        if ($response->getRedirectMethod() === 'GET') {
            return null;
        }

        $hiddenFields = '';

        foreach ($redirectData as $key => $value) {
            $hiddenFields .= sprintf('<input type="hidden" name="%1$s" value="%2$s" />', htmlentities((string)$key, ENT_QUOTES, 'UTF-8', false), htmlentities((string)$value, ENT_QUOTES, 'UTF-8', false)) . "\n";
        }

        $gatewayPostRedirectTemplate = $this->plugin->getSettings()->gatewayPostRedirectTemplate;

        if (!empty($gatewayPostRedirectTemplate)) {
            return response(Template::renderPageTemplate($gatewayPostRedirectTemplate, [
                'inputs' => $hiddenFields,
                'actionUrl' => $redirect,
            ], TemplateMode::Site));
        }

        $actionUrl = htmlentities($redirect, ENT_QUOTES, 'UTF-8', false);
        $message = htmlentities(t('Redirecting…', category: 'commerce'), ENT_QUOTES, 'UTF-8', false);
        $continue = htmlentities(t('Continue', category: 'commerce'), ENT_QUOTES, 'UTF-8', false);

        return response(<<<HTML
            <!DOCTYPE html>
            <html>
            <head>
                <meta charset="UTF-8">
                <title>$message</title>
            </head>
            <body onload="document.forms[0].submit();">
                <form action="$actionUrl" method="post">
                    <p>$message</p>
                    $hiddenFields
                    <input type="submit" value="$continue">
                </form>
            </body>
            </html>
            HTML);
    }

    /**
     * Process a capture or refund exception.
     *
     * @throws TransactionException if unable to save transaction
     */
    private function capture(Transaction $parent): Transaction
    {
        $child = app(Transactions::class)->createTransaction(null, $parent, TransactionRecord::TYPE_CAPTURE);

        $gateway = $parent->getGateway();

        try {
            $response = $gateway->capture($child, (string)$parent->reference);
            $this->updateTransaction($child, $response);
        } catch (Exception $e) {
            $child->status = TransactionRecord::STATUS_FAILED;
            $child->message = $e->getMessage();
            $this->saveTransaction($child);

            Log::error($e->getMessage(), ['exception' => $e]);
        }

        return $child;
    }

    /**
     * Process a capture or refund exception.
     *
     * @param string $note the administrators note on the refund
     * @throws RefundException if anything goes wrong during a refund
     */
    private function refund(Transaction $parent, ?float $amount = null, string $note = ''): Transaction
    {
        try {
            $gateway = $parent->getGateway();

            if (!$gateway->supportsRefund()) {
                throw new RefundException(t('Gateway doesn’t support refunds.', category: 'commerce'));
            }

            if ($amount < $parent->paymentAmount && !$gateway->supportsPartialRefund()) {
                throw new RefundException(t('Gateway doesn’t support partial refunds.', category: 'commerce'));
            }

            $child = app(Transactions::class)->createTransaction(null, $parent, TransactionRecord::TYPE_REFUND);

            // If amount is not supplied refund the full amount
            // The refundable amount is in the payment currency
            $child->paymentAmount = Currency::round($amount, $child->paymentCurrency) ?: $parent->getRefundableAmount();

            // Calculate amount in the primary currency
            $child->amount = Currency::round($child->paymentAmount / $parent->paymentRate, $child->currency);
            $child->note = $note;

            $gateway = $parent->getGateway();

            try {
                $response = $gateway->refund($child);
                $this->updateTransaction($child, $response);
            } catch (Throwable $exception) {
                Log::error(t('Error refunding transaction: {transactionHash}', ['transactionHash' => $parent->hash], category: 'commerce'));
                $child->status = TransactionRecord::STATUS_FAILED;
                $child->message = $exception->getMessage();
                $this->saveTransaction($child);
            }

            return $child;
        } catch (Throwable $exception) {
            throw new RefundException($exception->getMessage());
        }
    }

    /**
     * Save a transaction.
     *
     * @throws TransactionException
     */
    private function saveTransaction(Transaction $child): void
    {
        if (!app(Transactions::class)->saveTransaction($child)) {
            throw new TransactionException('Error saving transaction: ' . implode(', ', $child->getFirstErrors()));
        }
    }

    /**
     * Updates a transaction.
     */
    private function updateTransaction(Transaction $transaction, RequestResponseInterface $response): void
    {
        if ($response->isSuccessful()) {
            $transaction->status = TransactionRecord::STATUS_SUCCESS;
        } elseif ($response->isProcessing()) {
            $transaction->status = TransactionRecord::STATUS_PROCESSING;
        } elseif ($response->isRedirect()) {
            $transaction->status = TransactionRecord::STATUS_REDIRECT;
        } else {
            $transaction->status = TransactionRecord::STATUS_FAILED;
        }

        $transaction->response = $response->getData();
        $transaction->code = $response->getCode();
        $transaction->reference = $response->getTransactionReference();
        $transaction->message = $response->getMessage();

        $this->saveTransaction($transaction);
    }
}

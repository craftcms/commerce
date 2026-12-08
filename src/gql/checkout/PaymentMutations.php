<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\gql\checkout;

use Craft;
use craft\commerce\base\CheckoutGatewayInterface;
use craft\commerce\elements\Order;
use craft\commerce\errors\PaymentException;
use craft\commerce\models\Checkout;
use craft\commerce\models\Transaction;
use craft\commerce\Plugin;
use craft\commerce\records\Transaction as TransactionRecord;
use craft\helpers\ArrayHelper;
use craft\helpers\Json;
use GraphQL\Error\UserError;

/**
 * Takes payment in the hosted checkout, for gateways that implement [[CheckoutGatewayInterface]].
 *
 * It runs the same checks as `commerce/payments/pay` and then [[\craft\commerce\services\Payments::processPayment()]],
 * and reports the result in a form the gateway’s checkout module can act on.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.8.0
 */
class PaymentMutations
{
    public const STATUS_SUCCESS = 'SUCCESS';
    public const STATUS_ACTION = 'ACTION';
    public const STATUS_REDIRECT = 'REDIRECT';
    public const STATUS_FAILED = 'FAILED';

    /**
     * Pays for the cart with its gateway.
     *
     * @param array $context The checkout context
     * @param array $args `fields` (JSON), `paymentAmount` (a partial payment’s token) and `returnUrl` (signed)
     * @return array The payment payload
     */
    public static function startPayment(array $context, array $args): array
    {
        $number = $context['number'];
        /** @var Checkout $checkout */
        $checkout = $context['checkout'];
        $mutex = Craft::$app->getMutex();
        $lockName = "order:$number";

        if (!$mutex->acquire($lockName, 10)) {
            throw new UserError(Craft::t('commerce', 'Your cart is busy. Please try again.'));
        }

        try {
            $cart = CartMutations::reloadCart($number);

            if ($cart->isCompleted) {
                throw new UserError(Craft::t('commerce', 'This order has already been placed.'));
            }

            $gateway = ArrayHelper::firstWhere(CartMutations::availableGateways($cart, $checkout), 'id', $cart->gatewayId);
            if (!$gateway) {
                return self::payload($cart, self::STATUS_FAILED, Craft::t('commerce', 'That payment method isn’t available.'));
            }

            if ($error = self::checkoutError($cart, $checkout)) {
                return self::payload($cart, self::STATUS_FAILED, $error);
            }

            $form = $gateway->getPaymentFormModel();
            $fields = Json::decodeIfJson($args['fields'] ?? '');
            if (is_array($fields)) {
                $form->setAttributes($fields, false);
            }

            if (!empty($args['returnUrl']) && ($returnUrl = Craft::$app->getSecurity()->validateData($args['returnUrl'])) !== false) {
                $cart->returnUrl = $returnUrl;
            }
            $cart->cancelUrl = Plugin::getInstance()->getCheckout()->getUrl();

            // Make sure the price hasn’t changed since the customer last saw it
            $balance = $cart->getOutstandingBalance();
            $cart->recalculate();
            if ($balance != $cart->getOutstandingBalance()) {
                Craft::$app->getElements()->saveElement($cart, false);
                return self::payload($cart, self::STATUS_FAILED, Craft::t('commerce', 'Something changed with the order before payment, please review your order and submit payment again.'));
            }

            if (!empty($args['paymentAmount'])) {
                $amount = Craft::$app->getSecurity()->validateData($args['paymentAmount']);
                if ($amount === false || !$checkout->allowsPartialPayment($cart->getStore()) || !$gateway->supportsPartialPayment()) {
                    return self::payload($cart, self::STATUS_FAILED, Craft::t('commerce', 'Partial payment not allowed.'));
                }
                $cart->setPaymentAmount((float)$amount);
            }

            if (!Craft::$app->getElements()->saveElement($cart, false)) {
                return self::payload($cart, self::STATUS_FAILED, Craft::t('commerce', 'Invalid payment or order. Please review.'));
            }

            if (!$form->validate()) {
                return self::payload($cart, self::STATUS_FAILED, implode(' ', $form->getErrorSummary(false)));
            }

            // Payments don’t recalculate the order, so a failed one leaves the cart as it was
            $cart->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
            $redirect = null;
            $redirectData = [];
            $transaction = null;

            try {
                Plugin::getInstance()->getPayments()->processPayment($cart, $form, $redirect, $transaction, $redirectData);
            } catch (PaymentException $e) {
                if (!$cart->isCompleted) {
                    $cart->setRecalculationMode(Order::RECALCULATION_MODE_ALL);
                }

                return self::payload($cart, self::STATUS_FAILED, $e->getMessage());
            }

            if ($transaction?->status === TransactionRecord::STATUS_REDIRECT) {
                $action = $gateway instanceof CheckoutGatewayInterface ? $gateway->getCheckoutPaymentAction($transaction) : null;

                return self::payload($cart, $action !== null ? self::STATUS_ACTION : self::STATUS_REDIRECT, null, $transaction, [
                    'redirect' => $action !== null ? null : $redirect,
                    'redirectData' => $action !== null ? null : Json::encode((object)($redirectData ?? [])),
                    'action' => $action !== null ? Json::encode((object)$action) : null,
                ]);
            }

            return self::payload($cart, self::STATUS_SUCCESS, null, $transaction);
        } finally {
            $mutex->release($lockName);
        }
    }

    /**
     * Finishes a payment once the gateway’s checkout module has handled its action, such as confirming it in the
     * browser.
     *
     * @param array $context The checkout context
     * @param string $transactionHash The hash `startPayment` returned
     * @return array The payment payload
     */
    public static function completePayment(array $context, string $transactionHash): array
    {
        $transaction = Plugin::getInstance()->getTransactions()->getTransactionByHash($transactionHash);

        if (!$transaction || $transaction->getOrder()?->number !== $context['number']) {
            throw new UserError(Craft::t('commerce', 'That payment couldn’t be found.'));
        }

        if ($transaction->status === TransactionRecord::STATUS_REDIRECT) {
            $error = null;
            $success = Plugin::getInstance()->getPayments()->completePayment($transaction, $error);

            if (!$success) {
                return self::payload(CartMutations::reloadCart($context['number']), self::STATUS_FAILED, $error ?: Craft::t('commerce', 'Your payment could not be processed.'), $transaction);
            }
        } elseif (!in_array($transaction->status, [TransactionRecord::STATUS_SUCCESS, TransactionRecord::STATUS_PROCESSING], true)) {
            return self::payload(CartMutations::reloadCart($context['number']), self::STATUS_FAILED, $transaction->message ?: Craft::t('commerce', 'Your payment could not be processed.'), $transaction);
        }

        return self::payload(CartMutations::reloadCart($context['number']), self::STATUS_SUCCESS, null, $transaction);
    }

    /**
     * Returns why the cart can’t be paid for yet, as `commerce/payments/pay` would.
     */
    private static function checkoutError(Order $cart, Checkout $checkout): ?string
    {
        $store = $cart->getStore();

        return match (true) {
            ($reason = $checkout->getBlockedReason($cart)) !== null => $reason,
            !$store->getAllowEmptyCartOnCheckout() && $cart->getIsEmpty() => Craft::t('commerce', 'Order can not be empty.'),
            !$cart->email => Craft::t('commerce', 'No customer email address exists on this cart.'),
            $store->getRequireShippingAddressAtCheckout() && !$cart->shippingAddressId => Craft::t('commerce', 'Shipping address required.'),
            $checkout->getRequireBillingAddress($store) && !$cart->billingAddressId => Craft::t('commerce', 'Billing address required.'),
            $cart->hasShippableItems() && $store->getRequireShippingMethodSelectionAtCheckout() && !$cart->shippingMethodHandle => Craft::t('commerce', 'There is no shipping method selected for this order.'),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $extra `redirect`, `redirectData` and `action`
     */
    private static function payload(Order $cart, string $status, ?string $message = null, ?Transaction $transaction = null, array $extra = []): array
    {
        return array_merge([
            'status' => $status,
            'message' => $message,
            'redirect' => $status === self::STATUS_SUCCESS ? ($cart->returnUrl ?: null) : null,
            'redirectData' => null,
            'action' => null,
            'transactionHash' => $transaction?->hash,
            'cart' => $cart,
        ], $extra);
    }
}

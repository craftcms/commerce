<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\base;

use craft\commerce\elements\Order;
use craft\commerce\models\Transaction;

/**
 * A gateway that can take payments in the hosted checkout.
 *
 * Only gateways that implement this interface are offered in the hosted checkout. The gateway provides an ES module
 * that renders its payment UI, and the checkout pays through the gateway’s usual `purchase()`/`authorize()` and
 * `completePurchase()`/`completeAuthorize()` methods.
 *
 * The module’s default export is an object with:
 *
 * - `mount(element, context)` (required): renders the payment UI into `element` and resolves to an object with
 *   `submit()`, which takes the payment and resolves to the checkout’s payment result; and optionally
 *   `addressChanged(context)` and `destroy()`. The checkout mounts the module again when the gateway, amount or email
 *   changes. When the cart’s shipping or billing address changes, it calls `addressChanged()` with a fresh context so
 *   the module can update its UI in place, such as a payment form that shows the billing address; modules without it
 *   are mounted again.
 * - `mountExpress(element, context)` (optional): renders express payment buttons, such as Apple Pay or Google Pay, at the
 *   top of the checkout, and resolves to an object with optional `update(context)` and `destroy()`.
 *
 * The context gives the module the cart, the amount to pay, the gateway’s {@see getCheckoutConfig()}, the checkout’s
 * theme, UI helpers that render fields, notes and alerts in the checkout’s style, `t()` for the checkout’s own
 * translated messages, and `startPayment()` and `completePayment()`, which call
 * {@see \craft\commerce\gql\checkout\CheckoutSchema}’s payment mutations. Gateways translate their own strings, such
 * as by sending them in {@see getCheckoutConfig()}.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.8.0
 */
interface CheckoutGatewayInterface extends GatewayInterface
{
    /**
     * Returns the URL of the ES module that renders the gateway’s payment UI in the hosted checkout.
     */
    public function getCheckoutModuleUrl(): string;

    /**
     * Returns the settings the checkout module needs for an order, such as a publishable API key.
     *
     * This is sent to the customer’s browser, so it must not contain secrets.
     *
     * @return array<string, mixed>
     */
    public function getCheckoutConfig(Order $order): array;

    /**
     * Returns what the checkout module needs to finish a payment that the gateway couldn’t complete straight away,
     * such as a client secret to confirm in the browser.
     *
     * It’s called when a payment ends with a redirect transaction, whose `response` holds the gateway’s response data.
     * Return `null` to use the checkout’s default, which sends the customer to the gateway’s redirect URL.
     *
     * @return array<string, mixed>|null
     */
    public function getCheckoutPaymentAction(Transaction $transaction): ?array;
}

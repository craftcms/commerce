<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\base;

use craft\commerce\elements\Order;

/**
 * A hosted checkout gateway that can collect the order’s addresses with its own UI, such as Stripe’s Address Element.
 *
 * When one of the checkout’s gateways returns address types from {@see getCheckoutAddressTypes()}, the checkout shows
 * that gateway’s address UI instead of its own fields for those addresses. If several do, it uses the first one.
 * Signed-in customers still choose from their address book with the checkout’s own list.
 *
 * The gateway’s checkout module (see {@see CheckoutGatewayInterface}) must then export
 * `mountAddress(element, context)`, which renders the address UI into `element` and resolves to an object with an
 * optional `destroy()`. The context has:
 *
 * - `type`: `shipping` or `billing`.
 * - `address`: the cart’s current address of that type, or `null`. Addresses use Craft’s address attributes, such as
 *   `addressLine1`, `locality`, `administrativeArea`, `postalCode` and `countryCode`.
 * - `countries`: the country codes the store accepts.
 * - `onChange(address)`: call it with a complete address whenever the customer changes it. The checkout saves it to the
 *   cart, as it does with its own fields.
 * - `config`, `theme`, `ui` and `t`, as for `mount()`.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.8.0
 */
interface CheckoutAddressGatewayInterface extends CheckoutGatewayInterface
{
    /**
     * Returns which of the order’s addresses the gateway collects in the hosted checkout: `shipping`, `billing`, both or
     * neither.
     *
     * @return string[]
     */
    public function getCheckoutAddressTypes(Order $order): array;
}

<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\gql\checkout;

use Craft;
use craft\commerce\base\CheckoutGatewayInterface;
use craft\commerce\base\GatewayInterface;
use craft\commerce\elements\Order;
use craft\commerce\models\Checkout;
use craft\commerce\Plugin;
use craft\elements\Address;
use craft\elements\User;
use craft\helpers\ArrayHelper;
use GraphQL\Error\UserError;
use Throwable;

/**
 * The operations the hosted checkout can perform on a cart.
 *
 * Each one is deliberately narrow: customers can change quantities, contact details, addresses, the coupon, the
 * shipping method and the gateway, and nothing else. Prices, statuses and ownership are never writable here.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.8.0
 */
class CartMutations
{
    /**
     * @var Order[] Carts that have already been loaded this request, indexed by number
     */
    private static array $_carts = [];

    /**
     * Loads the cart a checkout token is bound to.
     *
     * @throws UserError if the cart doesn’t exist or has already been completed
     */
    public static function loadCart(string $number): Order
    {
        $cart = self::$_carts[$number] ??= Plugin::getInstance()->getOrders()->getOrderByNumber($number);

        if (!$cart) {
            throw new UserError(Craft::t('commerce', 'This cart no longer exists.'));
        }

        return $cart;
    }

    /**
     * Loads the cart again, dropping the copy loaded earlier in the request.
     */
    public static function reloadCart(string $number): Order
    {
        unset(self::$_carts[$number]);

        return self::loadCart($number);
    }

    /**
     * Runs a callback against the cart, then saves it and returns a payload for the checkout.
     *
     * The callback modifies the cart, and returns the names of the attributes that should be validated (an empty
     * array skips validation). It may also return `false` after adding errors to the cart, to reject the change.
     *
     * @param array $context The checkout context (`number` and `user`)
     * @param callable(Order): (string[]|false) $callback
     * @return array{cart: Order, errors: array}
     */
    public static function run(array $context, callable $callback): array
    {
        $number = $context['number'];
        $lockName = "order:$number";
        $mutex = Craft::$app->getMutex();

        if (!$mutex->acquire($lockName, 10)) {
            throw new UserError(Craft::t('commerce', 'Your cart is busy. Please try again.'));
        }

        try {
            unset(self::$_carts[$number]);
            $cart = self::loadCart($number);

            if ($cart->isCompleted) {
                throw new UserError(Craft::t('commerce', 'This order has already been placed.'));
            }

            $cart->setRecalculationMode(Order::RECALCULATION_MODE_ALL);
            $attributes = $callback($cart);

            if ($attributes === false || ($attributes !== [] && !$cart->validate($attributes, false))) {
                $errors = self::errors($cart);
                // Reload so the response reflects what’s stored, not the rejected change
                unset(self::$_carts[$number]);

                return ['cart' => self::loadCart($number), 'errors' => $errors];
            }

            // Gateways’ conditions can depend on the address, items or totals, so a change can rule out the chosen one.
            // Fall back to the first gateway that’s still available.
            if ($cart->gatewayId) {
                $available = self::availableGateways($cart, $context['checkout'] ?? null);
                if (!ArrayHelper::firstWhere($available, 'id', $cart->gatewayId)) {
                    $cart->gatewayId = ($available[0] ?? null)?->id;
                }
            }

            $updateSearchIndex = Plugin::getInstance()->getSettings()->updateCartSearchIndexes;
            if (!Craft::$app->getElements()->saveElement($cart, false, false, $updateSearchIndex)) {
                $errors = self::errors($cart);
                unset(self::$_carts[$number]);

                return ['cart' => self::loadCart($number), 'errors' => $errors];
            }

            self::$_carts[$number] = $cart;

            return ['cart' => $cart, 'errors' => []];
        } finally {
            $mutex->release($lockName);
        }
    }

    /**
     * Returns the gateways the customer can pay with: those that implement [[CheckoutGatewayInterface]], narrowed by the
     * checkout’s own allowed gateways.
     *
     * @return GatewayInterface[]
     */
    public static function availableGateways(Order $cart, ?Checkout $checkout = null): array
    {
        // Gateways are first narrowed by their own settings (enabled for the front end, and their order conditions),
        // then by the ones this checkout allows
        return Plugin::getInstance()->getGateways()->getAllCustomerEnabledGatewaysAndAvailableForUseWithOrder($cart)
            ->filter(fn(GatewayInterface $g) => $g instanceof CheckoutGatewayInterface && (!$checkout || $checkout->allowsGateway($g)))
            ->values()
            ->all();
    }

    /**
     * Sets a line item’s quantity. A quantity of `0` removes it.
     */
    public static function updateLineItem(Order $cart, int $id, int $qty, Checkout $checkout): array|false
    {
        if (!$checkout->allowQtyChanges) {
            $cart->addError('lineItems', Craft::t('commerce', 'Quantities can’t be changed in this checkout.'));
            return false;
        }

        $lineItem = ArrayHelper::firstWhere($cart->getLineItems(), 'id', $id);

        if (!$lineItem) {
            $cart->addError('lineItems', Craft::t('commerce', 'That item isn’t in your cart.'));
            return false;
        }

        if ($qty <= 0) {
            $cart->removeLineItem($lineItem);
        } else {
            $lineItem->qty = $qty;
        }

        return ['lineItems'];
    }

    /**
     * Sets a guest’s email address. Signed-in customers keep their account’s email.
     */
    public static function updateEmail(Order $cart, string $email, ?User $user): array|false
    {
        if ($user) {
            return [];
        }

        $email = trim($email);

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $cart->addError('email', Craft::t('commerce', 'Enter a valid email address.'));
            return false;
        }

        if ($cart->getEmail() === $email) {
            return [];
        }

        try {
            $customer = Craft::$app->getUsers()->ensureUserByEmail($email);
            $cart->setCustomer($customer);

            // Mirrors CartController: guests using a credentialed account’s email must verify before recovering the cart
            if ($customer->getIsCredentialed()) {
                Craft::$app->getSession()->set('commerce:anonymousCartWithCredentialedCustomer:' . $cart->number, true);
            }
        } catch (Throwable $e) {
            Craft::warning($e->getMessage(), __METHOD__);
            $cart->addError('email', Craft::t('commerce', 'We couldn’t use that email address.'));
            return false;
        }

        return [];
    }

    public static function updateCoupon(Order $cart, ?string $code): array|false
    {
        $code = trim((string)$code) ?: null;
        $cart->couponCode = $code;

        if ($code) {
            // An unusable coupon is dropped with a notice rather than a validation error, so surface it as one
            $cart->validate(['couponCode'], false);

            if ($cart->couponCode === null) {
                $notice = ArrayHelper::firstWhere($cart->getNotices(), 'attribute', 'couponCode');
                // The notice reads “Coupon removed: …”, which doesn’t suit a code that was never applied
                $reason = $notice ? trim(preg_replace('/^Coupon removed:\s*/i', '', $notice->message)) : '';
                $cart->addError('couponCode', $reason !== '' ? $reason : Craft::t('commerce', 'That discount code isn’t valid.'));

                return false;
            }
        }

        return ['couponCode'];
    }

    public static function updateShippingMethod(Order $cart, string $handle): array
    {
        $cart->shippingMethodHandle = $handle;

        return ['shippingMethodHandle'];
    }

    public static function updateGateway(Order $cart, int $id, ?Checkout $checkout = null): array|false
    {
        $gateway = ArrayHelper::firstWhere(self::availableGateways($cart, $checkout), 'id', $id);

        if (!$gateway) {
            $cart->addError('gatewayId', Craft::t('commerce', 'That payment method isn’t available.'));
            return false;
        }

        $cart->setGatewayId($id);

        return ['gatewayId'];
    }

    /**
     * Sets the cart’s addresses, either from submitted values or from the signed-in customer’s address book.
     *
     * @param array<string, mixed> $args `shippingAddress`, `billingAddress`, `shippingAddressId`, `billingAddressId`, `billingSameAsShipping`, `estimatedShippingAddress`
     */
    public static function updateAddresses(Order $cart, array $args, ?User $user): array
    {
        $attributes = [];
        $sameAsShipping = $args['billingSameAsShipping'] ?? false;

        foreach (['shipping', 'billing'] as $type) {
            $idKey = "{$type}AddressId";
            $dataKey = "{$type}Address";

            if (empty($args[$idKey]) && !array_key_exists($dataKey, $args)) {
                continue;
            }

            if ($type === 'billing' && $sameAsShipping) {
                continue;
            }

            if (!empty($args[$idKey])) {
                $source = $user ? ArrayHelper::firstWhere($user->getAddresses(), 'id', $args[$idKey]) : null;

                if (!$source) {
                    $cart->addError($dataKey, Craft::t('commerce', 'That saved address couldn’t be found.'));
                    continue;
                }

                /** @var Address $copy */
                $copy = Craft::$app->getElements()->duplicateElement($source, [
                    'primaryOwner' => $cart,
                    'owner' => $cart,
                ]);
                $cart->{$type === 'shipping' ? 'sourceShippingAddressId' : 'sourceBillingAddressId'} = $source->id;
                $type === 'shipping' ? $cart->setShippingAddress($copy) : $cart->setBillingAddress($copy);
            } elseif ($args[$dataKey] === null) {
                $type === 'shipping' ? $cart->setShippingAddress(null) : $cart->setBillingAddress(null);
            } else {
                $cart->{$type === 'shipping' ? 'sourceShippingAddressId' : 'sourceBillingAddressId'} = null;
                $type === 'shipping' ? $cart->setShippingAddress($args[$dataKey]) : $cart->setBillingAddress($args[$dataKey]);
            }

            $attributes[] = $dataKey;
        }

        // Enough of an address to estimate shipping and tax with, without a full address’s required fields
        if (array_key_exists('estimatedShippingAddress', $args)) {
            $estimate = $args['estimatedShippingAddress'];
            if ($estimate !== null && $existing = $cart->getEstimatedShippingAddress()) {
                $existing->setAttributes($estimate);
                $estimate = $existing;
            }
            $cart->setEstimatedShippingAddress($estimate);
        }

        if ($sameAsShipping && $cart->getShippingAddress()) {
            $cart->sourceBillingAddressId = $cart->sourceShippingAddressId;
            $cart->setBillingAddress($cart->getShippingAddress());
            $attributes[] = 'billingAddress';
        }

        return $attributes ?: [];
    }

    /**
     * @return array<int, array{field: string|null, message: string}>
     */
    private static function errors(object $model): array
    {
        $errors = [];

        foreach ($model->getErrors() as $attribute => $messages) {
            foreach ((array)$messages as $message) {
                // Nested errors, such as an address’s, are keyed by their own attribute names
                foreach ((array)$message as $nested) {
                    $errors[] = ['field' => $attribute, 'message' => (string)$nested];
                }
            }
        }

        return $errors;
    }
}

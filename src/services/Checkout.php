<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\services;

use Craft;
use craft\commerce\elements\Order;
use craft\commerce\gql\checkout\CheckoutSchema;
use craft\commerce\models\Checkout as CheckoutModel;
use craft\commerce\Plugin;
use craft\elements\User;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use GraphQL\Error\DebugFlag;
use GraphQL\GraphQL;
use GraphQL\Type\Schema;
use yii\base\Component;

/**
 * Checkout service.
 *
 * Powers the hosted checkout. It issues short-lived tokens that are bound to a single cart (and, for signed-in
 * customers, to that customer), and executes GraphQL operations against a schema that can only touch that cart.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.8.0
 */
class Checkout extends Component
{
    /**
     * The hosted checkout’s own messages, which [[getMessages()]] translates for the checkout page. Its JavaScript
     * looks them up with `t()`.
     */
    public const MESSAGES = [
        'Address',
        'Apartment, suite, etc. (optional)',
        'Apply',
        'Billing address',
        'Calculated at next step',
        'Cancel',
        'Card number',
        'Change',
        'City',
        'Company (optional)',
        'Confirm delete',
        'Contact',
        'Continue shopping',
        'Country/Region',
        'CVC',
        'Decrease quantity of {item}',
        'Delete',
        'Delete saved address {address}',
        'Delivery',
        'Discount code',
        'Edit',
        'Edit address',
        'Edit saved address',
        'Edit saved address {address}',
        'Email',
        'Enter a valid email address.',
        'Enter your contact and delivery details to pay.',
        'Fill in the required address fields.',
        'First name',
        'Free',
        'Hide order summary',
        'Including {amount} in taxes',
        'Increase quantity of {item}',
        'Label',
        'Label (optional), such as Home or Office',
        'Last name',
        'Loading',
        'Log in',
        'Method',
        'MM / YYYY',
        'No payment methods are available.',
        'No shipping methods are available for this address.',
        'Pay in full',
        'Pay {amount}',
        'Pay {percentage}% now',
        'Payment',
        'Payment isn’t available for this order.',
        'Place order',
        'Postal code',
        'Processing…',
        'Reload',
        'Reload the page to pick up where you left off.',
        'Remove',
        'Remove discount code',
        'Same as shipping address',
        'Save address',
        'Save this address for next time',
        'Saving…',
        'Secure and encrypted',
        'Secure checkout',
        'Ship to',
        'Shipping',
        'Shipping method',
        'Show order summary',
        'Something went wrong. Please try again.',
        'State / Province',
        'Subtotal',
        'Test payment gateway. No card will be charged.',
        'This payment method couldn’t be loaded.',
        'The address form couldn’t be loaded.',
        'This store hasn’t been set up to ship anywhere yet. Add countries in the store’s settings.',
        'Total',
        'Use a different billing address',
        'Use a new address',
        'We couldn’t load your checkout',
        'We couldn’t save this address to your address book.',
        'We couldn’t use that email address.',
        'You won’t be charged now. We’ll send you the details for completing your payment after you place your order.',
        'Your cart is empty',
        'Your cart is empty.',
        'Your checkout session expired',
        'Your order can’t be checked out right now.',
        'Your payment could not be processed. Please try again.',
    ];

    /**
     * @var int How long, in seconds, a checkout token remains valid for.
     */
    public int $tokenDuration = 7200;

    private ?Schema $_schema = null;

    /**
     * Returns a signed token that grants access to the checkout GraphQL API for the given cart.
     *
     * @param Order $cart
     * @param User|null $user The signed-in customer, if there is one. Grants access to their address book.
     * @param CheckoutModel|null $checkout The checkout configuration the customer is using
     * @return string
     */
    public function createToken(Order $cart, ?User $user = null, ?CheckoutModel $checkout = null): string
    {
        $payload = Json::encode([
            'n' => $cart->number,
            'u' => $user?->id,
            'c' => $checkout?->uid,
            'e' => time() + $this->tokenDuration,
        ]);

        return Craft::$app->getSecurity()->hashData(base64_encode($payload));
    }

    /**
     * Validates a token, and returns the cart number and user ID it is bound to.
     *
     * @param string $token
     * @return array{number: string, userId: int|null, checkoutUid: string|null}|null `null` if the token is invalid or expired.
     */
    public function parseToken(string $token): ?array
    {
        $data = Craft::$app->getSecurity()->validateData($token);

        if ($data === false) {
            return null;
        }

        $payload = Json::decodeIfJson(base64_decode($data, true) ?: '');

        if (!is_array($payload) || empty($payload['n']) || ($payload['e'] ?? 0) < time()) {
            return null;
        }

        return [
            'number' => (string)$payload['n'],
            'userId' => isset($payload['u']) ? (int)$payload['u'] : null,
            'checkoutUid' => $payload['c'] ?? null,
        ];
    }

    /**
     * Returns the URL of the hosted checkout.
     *
     * ```twig
     * <a href="{{ craft.commerce.checkout.url({ redirect: 'shop/thanks' }) }}">Checkout</a>
     * ```
     *
     * @param array $params Query string params, such as a `redirect` URL to send the customer to after payment.
     * @return string
     */
    public function getUrl(array $params = []): string
    {
        return UrlHelper::siteUrl('commerce/checkout', $params);
    }

    /**
     * Returns the hosted checkout’s messages translated into the current language, indexed by their English source.
     *
     * @return array<string, string>
     */
    public function getMessages(): array
    {
        return array_combine(self::MESSAGES, array_map(fn(string $message) => Craft::t('commerce', $message), self::MESSAGES));
    }

    /**
     * Returns the URL of the checkout GraphQL endpoint.
     *
     * @return string
     */
    public function getGraphqlUrl(): string
    {
        return UrlHelper::actionUrl('commerce/checkout/graphql');
    }

    /**
     * Returns the checkout GraphQL schema.
     *
     * @return Schema
     */
    public function getSchema(): Schema
    {
        return $this->_schema ??= CheckoutSchema::create();
    }

    /**
     * Executes a GraphQL operation on behalf of the cart and user the token is bound to.
     *
     * @param string $token
     * @param string $query
     * @param array|null $variables
     * @param string|null $operationName
     * @return array The GraphQL result, ready to be sent as JSON.
     */
    public function execute(string $token, string $query, ?array $variables = null, ?string $operationName = null): array
    {
        $context = $this->parseToken($token);

        if ($context === null) {
            return ['errors' => [['message' => Craft::t('commerce', 'The checkout session has expired.'), 'extensions' => ['code' => 'EXPIRED']]]];
        }

        // Thumbnails are transforms of assets, which have to exist by the time the response is sent
        Craft::$app->getConfig()->getGeneral()->generateTransformsBeforePageLoad = true;

        $plugin = Plugin::getInstance();
        $context['user'] = $context['userId'] ? User::find()->id($context['userId'])->one() : null;
        $context['plugin'] = $plugin;

        $cart = $plugin->getOrders()->getOrderByNumber($context['number']);
        $context['checkout'] = $cart
            ? ($context['checkoutUid'] ? $plugin->getCheckouts()->getCheckoutByUid($context['checkoutUid']) : null)
                ?? $plugin->getCheckouts()->getCheckoutForStore($cart->getStore())
            : null;

        $debug = Craft::$app->getConfig()->getGeneral()->devMode ? DebugFlag::INCLUDE_DEBUG_MESSAGE | DebugFlag::INCLUDE_TRACE : DebugFlag::NONE;

        return GraphQL::executeQuery($this->getSchema(), $query, null, $context, $variables, $operationName)
            ->setErrorsHandler(function(array $errors, callable $formatter) {
                foreach ($errors as $error) {
                    // Client-safe errors are expected (a bad quantity, an expired token); anything else is a bug
                    if (!$error->isClientSafe()) {
                        Craft::error($error->getPrevious() ?? $error, __METHOD__);
                    }
                }

                return array_map($formatter, $errors);
            })
            ->toArray($debug);
    }
}

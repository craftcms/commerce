<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\controllers;

use Craft;
use craft\base\ElementInterface;
use craft\commerce\helpers\Purchasable as PurchasableHelper;
use craft\commerce\models\LineItem;
use craft\commerce\Plugin;
use craft\commerce\web\assets\checkout\CheckoutAsset;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\web\View;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Class Checkout Controller
 *
 * Serves the hosted checkout, and the GraphQL endpoint it talks to.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.8.0
 */
class CheckoutController extends BaseFrontEndController
{
    /**
     * @inheritdoc
     */
    protected array|bool|int $allowAnonymous = ['index', 'complete', 'graphql'];

    /**
     * @inheritdoc
     */
    public function beforeAction($action): bool
    {
        // The GraphQL endpoint authenticates with its own token rather than the session
        if ($action->id === 'graphql') {
            $this->enableCsrfValidation = false;
        }

        return parent::beforeAction($action);
    }

    /**
     * Renders the hosted checkout for the current cart.
     *
     * @return Response
     */
    public function actionIndex(): Response
    {
        $plugin = Plugin::getInstance();
        // The checkout’s GraphQL API looks the cart up by number, so it has to exist in the database
        $cart = $plugin->getCarts()->getCart(true);
        $user = Craft::$app->getUser()->getIdentity();

        // A link can name the checkout to use; otherwise it’s the store’s default
        $checkout = $plugin->getCheckouts()->getCheckoutForStore($cart->getStore(), $this->request->getParam('checkout'));

        // Where to send the customer after paying: the checkout’s custom page wins, then the link’s own `redirect`,
        // then the checkout’s order complete page
        $returnUrl = $checkout->getReturnUrlForOrder($cart);
        if (!$returnUrl && ($redirect = $this->request->getParam('redirect'))) {
            $returnUrl = $this->getValidatedReturnUrl($redirect);
            if ($returnUrl) {
                // Land on the order, like the example templates’ own checkout does
                $returnUrl = UrlHelper::urlWithParams($returnUrl, ['number' => $cart->number, 'success' => 'true']);
            }
        }
        $returnUrl ??= $checkout->getCompletePageUrl($cart);

        // Remember which checkout this cart is being paid through, so its rules apply when the payment is made
        Craft::$app->getSession()->set('commerce:checkout:' . $cart->number, $checkout->uid);

        $config = [
            'graphqlUrl' => $plugin->getCheckout()->getGraphqlUrl(),
            'token' => $plugin->getCheckout()->createToken($cart, $user, $checkout),
            // Signed-in customers manage their address book with Craft’s own address mutations on the storefront endpoint
            'storefrontUrl' => UrlHelper::actionUrl('commerce/storefront/graphql'),
            'csrf' => [
                'name' => $this->request->csrfParam,
                'token' => $this->request->getCsrfToken(),
            ],
            'cartNumber' => $cart->number,
            'messages' => $plugin->getCheckout()->getMessages(),
            'isGuest' => $user === null,
            'siteName' => Craft::$app->getSites()->getCurrentSite()->getName(),
            'homeUrl' => $checkout->getContinueShoppingUrlForSite(),
            'returnUrl' => $returnUrl,
            'returnUrlHash' => Craft::$app->getSecurity()->hashData($returnUrl),
            'loginUrl' => Craft::$app->getUser()->loginUrl,
            'theme' => [
                'brandColor' => $checkout->brandColor,
                'colorScheme' => $checkout->colorScheme,
                'cornerStyle' => $checkout->cornerStyle,
                'logoUrl' => $checkout->logoUrl,
            ],
        ];

        $bundle = $this->getView()->registerAssetBundle(CheckoutAsset::class);

        return $this->renderTemplate('commerce/_checkout/index', [
            'config' => Json::htmlEncode($config),
            'siteName' => $config['siteName'],
            'jsUrl' => $bundle->baseUrl . '/checkout.js',
            'cssUrl' => $bundle->baseUrl . '/checkout.css',
        ], View::TEMPLATE_MODE_CP);
    }

    /**
     * Renders the checkout’s order complete page, for a customer who just paid.
     *
     * @return Response
     * @throws NotFoundHttpException if the order doesn’t exist, or isn’t the customer’s to see
     */
    public function actionComplete(): Response
    {
        $plugin = Plugin::getInstance();
        $number = (string)$this->request->getRequiredQueryParam('number');
        $order = $plugin->getOrders()->getOrderByNumber($number);
        $session = Craft::$app->getSession();
        $checkoutUid = $session->get('commerce:checkout:' . $number);
        $user = Craft::$app->getUser()->getIdentity();

        // Only the browser that went through the checkout, or the signed-in customer, can see the order
        if (!$order || (!$checkoutUid && (!$user || $order->getCustomerId() !== $user->id))) {
            throw new NotFoundHttpException('Order not found');
        }

        // The payment hasn’t finished yet, so there’s nothing to confirm
        if (!$order->isCompleted) {
            return $this->redirect(UrlHelper::siteUrl('commerce/checkout'));
        }

        $checkout = ($checkoutUid ? $plugin->getCheckouts()->getCheckoutByUid($checkoutUid) : null)
            ?? $plugin->getCheckouts()->getCheckoutForStore($order->getStore());
        $bundle = $this->getView()->registerAssetBundle(CheckoutAsset::class);
        $email = (string)$order->getEmail();

        return $this->renderTemplate('commerce/_checkout/complete', [
            'order' => $order,
            // Shown at 64 px, like the checkout’s own summary
            'images' => collect($order->getLineItems())
                ->mapWithKeys(fn(LineItem $item) => [
                    $item->id => ($purchasable = $item->getPurchasable()) instanceof ElementInterface ? PurchasableHelper::thumbnailUrl($purchasable, 128) : null,
                ])
                ->all(),
            'checkout' => $checkout,
            'siteName' => Craft::$app->getSites()->getCurrentSite()->getName(),
            'homeUrl' => $checkout->getContinueShoppingUrlForSite(),
            'heading' => $checkout->completeHeading
                ? Craft::t('site', $checkout->completeHeading)
                : Craft::t('commerce', 'Thank you for your order'),
            'message' => $checkout->completeMessage
                ? Craft::t('site', $checkout->completeMessage, ['email' => $email])
                : Craft::t('commerce', 'We’ve sent a confirmation to {email}.', ['email' => $email]),
            'cssUrl' => $bundle->baseUrl . '/checkout.css',
        ], View::TEMPLATE_MODE_CP);
    }

    /**
     * Executes a checkout GraphQL operation.
     *
     * @return Response
     */
    public function actionGraphql(): Response
    {
        $this->requirePostRequest();

        $token = $this->request->getBearerToken() ?? '';
        $body = $this->request->getBodyParams();
        $query = (string)($body['query'] ?? '');
        $variables = isset($body['variables']) && is_array($body['variables']) ? $body['variables'] : null;
        $operationName = isset($body['operationName']) && is_string($body['operationName']) ? $body['operationName'] : null;

        $result = Plugin::getInstance()->getCheckout()->execute($token, $query, $variables, $operationName);

        $this->response->getHeaders()->set('Cache-Control', 'no-store');

        return $this->asJson($result);
    }

    /**
     * Only allows return URLs on the current host, so the checkout can’t be used as an open redirect.
     */
    private function getValidatedReturnUrl(string $url): ?string
    {
        if (!UrlHelper::isFullUrl($url)) {
            return UrlHelper::siteUrl($url);
        }

        return UrlHelper::hostInfo($url) === $this->request->getHostInfo() ? $url : null;
    }
}

<?php

declare(strict_types=1);

namespace CraftCms\Commerce\Order;

use CraftCms\Cms\Database\Table as CraftTable;
use CraftCms\Cms\Element\Events\ElementSaved;
use CraftCms\Cms\RouteToken\RouteTokens;
use CraftCms\Cms\Support\Config;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Url;
use CraftCms\Commerce\Database\Table;
use CraftCms\Commerce\Order\Elements\Order;
use CraftCms\Commerce\Order\Events\InactiveCartsPurging;
use CraftCms\Commerce\Order\Exceptions\OrderCompletedException;
use CraftCms\Commerce\Order\Exceptions\OrderNumberConflictException;
use CraftCms\Commerce\Payment\PaymentCurrencies;
use CraftCms\Commerce\Plugin;
use CraftCms\Commerce\Store\Stores;
use DateInterval;
use DateTime;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\Cookie;

use Illuminate\Support\Facades\DB;
use function CraftCms\Cms\currentUserElement;

#[Scoped]
class Carts
{
    public const string EVENT_BEFORE_PURGE_INACTIVE_CARTS = 'beforePurgeInactiveCarts';

    /**
     * @var array The configuration of the cart cookie.
     * @see setSessionCartNumber()
     */
    public array $cartCookie = [];

    /**
     * @var int The expiration duration of the cart cookie, in seconds. (Defaults to one year.)
     * @see setSessionCartNumber()
     */
    public int $cartCookieDuration = 31536000;

    private ?Order $cart = null;

    /**
     * @var string|false|null The current cart number
     */
    private string|false|null $cartNumber = null;

    public function __construct(private readonly Plugin $plugin)
    {
        $this->cartCookie['name'] ??= $this->defaultCartCookieName();

        if (!app()->runningInConsole()) {
            // Also check pre Commerce 4.0 for a cart number in the session just in case.
            if (session()->isStarted() && session()->has('commerce_cart')) {
                $this->setSessionCartNumber(session()->get('commerce_cart'));
                session()->forget('commerce_cart');
            }
        }
    }

    /**
     * Get the current cart for this session.
     *
     * @param bool $forceSave Save the cart immediately. If another request saved a cart with the same number first, return that cart when accessible.
     */
    public function getCart(bool $forceSave = false): Order
    {
        $this->loadCookie(); // @TODO Audit other public runtime entry points (e.g. forgetCart, restorePreviousCartForCurrentUser) to see if they also need loadCookie() called first

        $currentUser = currentUserElement();

        // If there is no cart set for this request, and we can't get a cart from session, create one.
        if (!isset($this->cart) && !$this->cart = $this->getCartFromSession()) {
            $cartAttributes = [
                'number' => $this->getSessionCartNumber(),
                'orderSiteId' => Sites::getCurrentSite()->id,
                'storeId' => app(Stores::class)->getCurrentStore()->id,
            ];

            if ($currentUser) {
                $cartAttributes['customer'] = $currentUser; // Will ensure the email is also set
            }

            $this->cart = new Order();
            $this->cart->setAttributes($cartAttributes);
        } elseif ($this->cart->orderSiteId != Sites::getCurrentSite()->id) {
            $this->cart->orderSiteId = Sites::getCurrentSite()->id;
            $forceSave = true;
        }

        // Just in case the cart go put into a non all recalculation mode
        if ($this->cart->getRecalculationMode() !== Order::RECALCULATION_MODE_ALL) {
            $this->cart->setRecalculationMode(Order::RECALCULATION_MODE_ALL);
            $forceSave = true;
        }

        $autoSetAddresses = false;
        // We only want to call autoSetAddresses() if we have a authed cart customer
        if ($currentUser && $currentUser->id == $this->cart->customerId) {
            $autoSetAddresses = $this->cart->autoSetAddresses();
        }
        $autoSetShippingMethod = $this->cart->autoSetShippingMethod();
        $autoSetPaymentSource = $this->cart->autoSetPaymentSource();
        if ($autoSetAddresses || $autoSetShippingMethod || $autoSetPaymentSource) {
            $forceSave = true;
        }

        // Ensure the session knows what the current cart is.
        $this->setSessionCartNumber($this->cart->number);

        // Track the things that might change on this cart
        $originalIp = $this->cart->lastIp;
        $originalOrderLanguage = $this->cart->orderLanguage;
        $originalSiteId = $this->cart->orderSiteId;
        $originalPaymentCurrency = $this->cart->paymentCurrency;
        $originalUserId = $this->cart->getCustomerId();

        // These values should always be kept up to date when a cart is retrieved from session.
        $this->cart->lastIp = request()->ip();
        $this->cart->orderLanguage = app()->getLocale();
        $this->cart->orderSiteId = Sites::getHasCurrentSite() ? Sites::getCurrentSite()->id : Sites::getPrimarySite()->id;
        $this->cart->paymentCurrency = $this->getCartPaymentCurrencyIso();
        $this->cart->origin = Order::ORIGIN_WEB;

        // Switch the cart customer if needed
        if ($currentUser && ($this->cart->getCustomer() === null || ($currentUser->email && $currentUser->email !== $this->cart->getEmail()))) {
            $this->cart->setCustomer($currentUser);
        }

        $hasIpChanged = $originalIp != $this->cart->lastIp;
        $hasOrderLanguageChanged = $originalOrderLanguage != $this->cart->orderLanguage;
        $hasOrderSiteIdChanged = $originalSiteId != $this->cart->orderSiteId;
        $hasPaymentCurrencyChanged = $originalPaymentCurrency != $this->cart->paymentCurrency;
        $hasUserChanged = $originalUserId != $this->cart->getCustomerId();

        $hasSomethingChangedOnCart = ($hasIpChanged || $hasOrderLanguageChanged || $hasUserChanged || $hasPaymentCurrencyChanged || $hasOrderSiteIdChanged);

        // If the cart has already been saved (has an ID), then only save if something else changed.
        if (($this->cart->id && $hasSomethingChangedOnCart) || $forceSave) {
            // The cart may have been completed by another request (e.g. a payment webhook) since it was loaded.
            // Saving a stale cart would force a recalculation over a completed order.
            // The completed check inside the save is authoritative; this one just avoids a pointless save.
            if ($this->cart->id && $this->isCartCompletedInDb($this->cart)) {
                $this->forgetCart();

                return $this->getCart();
            }

            $isNew = $this->cart->id === null;

            try {
                Elements::saveElement($this->cart, false);
            } catch (OrderNumberConflictException $e) { // @phpstan-ignore catch.neverThrown (thrown by Order::afterSave() through the element save)
                if (!$isNew) {
                    throw $e;
                }

                // The failed insert was rolled back. Resolve the winning cart from the primary DB using the normal access checks.
                DB::useWriteConnectionWhenReading();

                $this->cart = $this->getCartFromSession();
                if ($this->cart === null && $this->cartNumber !== false) {
                    throw $e;
                }

                return $this->getCart($this->cart === null && $forceSave);
            } catch (OrderCompletedException) { // @phpstan-ignore catch.neverThrown (thrown by Order::afterSave() through the element save)
                // Completed by another request during the save, which has been rolled back. Start again with a fresh cart.
                $this->forgetCart();

                return $this->getCart();
            }
        }

        return $this->cart;
    }

    private function isCartCompletedInDb(Order $cart): bool
    {
        return DB::table(Table::ORDERS)
            ->where('id', $cart->id)
            ->where('isCompleted', true)
            ->exists();
    }

    /**
     * Returns the existing cart for this session without creating one, setting cookies, or touching the session.
     * Returns null if no cart cookie is present or no matching cart exists.
     */
    public function peekCart(): ?Order
    {
        if (isset($this->cart)) {
            return $this->cart;
        }

        if ($this->cartNumber === false) {
            return null;
        }

        if (!$this->cartNumber) {
            $cookieNumber = request()->cookie($this->cartCookie['name']);
            if (!$cookieNumber) {
                return null;
            }
            $this->cartNumber = $cookieNumber;
        }

        /** @var Order|null $cart */
        $cart = Order::find()
            ->number($this->cartNumber)
            ->storeId(app(Stores::class)->getCurrentStore()->id)
            ->isCompleted(false)
            ->trashed(false)
            ->one();

        if (!$cart) {
            return null;
        }

        // Don't return a cart that belongs to a credentialed user who isn't currently logged in
        // as that user, unless this session has been authorized to use it (e.g. loaded via a valid
        // load-cart token). Mirrors the privacy check in getCartFromSession(), but without forgetting
        // the cart (which would set a Set-Cookie header and defeat the purpose of this method).
        $cartCustomer = $cart->getCustomer();
        if ($cartCustomer && $cartCustomer->getIsCredentialed()) {
            $authorizedForCredentialedCart = session()->get('commerce:anonymousCartWithCredentialedCustomer:' . $cart->number, false);
            if (!$authorizedForCredentialedCart) {
                $currentUser = currentUserElement();
                if (!$currentUser || $currentUser->id != $cartCustomer->id) {
                    return null;
                }
            }
        }

        $this->cart = $cart;
        return $this->cart;
    }

    /**
     * Get the current cart for this session.
     */
    private function getCartFromSession(): ?Order
    {
        $number = $this->getSessionCartNumber();
        /** @var Order|null $cart */
        $cart = Order::find()
            ->withLineItems()
            ->withAdjustments()
            ->number($number)
            ->storeId(app(Stores::class)->getCurrentStore()->id)
            ->trashed(null)
            ->status(null)
            ->one();

        // If the cart is already completed or trashed, forget the cart and start again.
        if ($cart && ($cart->isCompleted || $cart->trashed)) {
            $this->forgetCart();
            return null;
        }

        $currentUser = currentUserElement();

        $cartCustomer = $cart?->getCustomer();

        // Is this session authorized to use a cart that belongs to a credentialed user? This is the
        // case when an anonymous user submitted the credentialed user's email to the cart (see
        // CartController::actionUpdate()), or when the cart was loaded via a valid load-cart token
        // (see CartController::actionLoadCart()).
        $authorizedForCredentialedCart = $cart && session()->get('commerce:anonymousCartWithCredentialedCustomer:' . $cart->number, false);

        if ($cart && $cartCustomer && $cartCustomer->getIsCredentialed() &&
            !$authorizedForCredentialedCart &&
            (
                // Forget cart if they are not logged-in.
                !$currentUser
                ||
                // Forget cart if the logged-in user is not the same as the cart customer.
                $currentUser->id != $cartCustomer->id
            )
        ) {
            $this->forgetCart();
            return null;
        }

        return $cart;
    }

    /**
     * Forgets the cart in the current session.
     */
    public function forgetCart(): void
    {
        $this->cart = null;
        // Force a new cart number to be generated when next requested.
        $this->cartNumber = false;
        if (!app()->runningInConsole()) {
            Cookie::queue(Cookie::forget($this->cartCookie['name']));
        }
    }

    /**
     * Generates a new random cart number and returns it.
     */
    public function generateCartNumber(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Calculates the date of the active cart duration edge.
     */
    public function getActiveCartEdgeDuration(): string
    {
        $edge = new DateTime();
        $activeCartDuration = Config::durationInSeconds($this->plugin->getSettings()->activeCartDuration);
        $interval = new DateInterval("PT{$activeCartDuration}S");
        $edge->sub($interval);
        return $edge->format(DateTime::ATOM);
    }

    /**
     * Returns whether there is a cart number in the session.
     */
    public function getHasSessionCartNumber(): bool
    {
        if ($this->cartNumber === false) {
            return false;
        }

        if ($this->cartNumber === null) {
            return request()->cookie($this->cartCookie['name']) !== null;
        }

        return true;
    }

    /**
     * Get the session cart number or generates one if none exists.
     */
    protected function getSessionCartNumber(): string
    {
        if (!app()->runningInConsole()) {
            // Only try to retrieve the cart number from the cookie if `cartNumber` is `null`.
            if ($this->cartNumber === null && $cookieNumber = request()->cookie($this->cartCookie['name'])) {
                $this->cartNumber = $cookieNumber;
            }
        }

        // A `null` or `false` value means we need to generate a new cart number.
        if ($this->cartNumber === null || $this->cartNumber === false) {
            $this->cartNumber = $this->generateCartNumber();
        }

        // Just in case the current cart is not the one in session, clear the cached cart.
        if ($this->cart && $this->cart->number !== $this->cartNumber) {
            $this->cart = null;
        }

        return $this->cartNumber;
    }

    /**
     * Set the session cart number.
     */
    public function setSessionCartNumber(string $cartNumber): void
    {
        if (!app()->runningInConsole()) {
            $this->cartNumber = $cartNumber;
            Cookie::queue(Cookie::make(
                $this->cartCookie['name'],
                $cartNumber,
                (int)ceil($this->cartCookieDuration / 60),
                '/',
                $this->cartCookie['domain'] ?? null,
                $this->cartCookie['secure'] ?? null,
                $this->cartCookie['httpOnly'] ?? true,
                false,
                $this->cartCookie['sameSite'] ?? null,
            ));
        }
    }

    /**
     * Returns a URL to load a cart with a secure token.
     *
     * @param Order $cart The cart to generate the load URL for
     * @return string The URL with secure token
     */
    public function getLoadCartUrl(Order $cart): string
    {
        $linkExpiry = $this->plugin->getSettings()->loadCartUrlExpiry;
        $expiryDate = now('UTC')->add(new DateInterval("PT{$linkExpiry}S"));

        $token = app(RouteTokens::class)->createToken([
            'commerce/cart/load',
            ['cartNumber' => $cart->number],
        ], expiryDate: $expiryDate);

        $request = request();
        $isCpRequest = $request->isCpRequest();

        if ($isCpRequest) {
            $request->attributes->set('isCpRequest', false);
        }

        try {
            return Url::actionUrl('commerce/cart/load', [
                'number' => $cart->number,
                'code' => $token,
            ]);
        } finally {
            if ($isCpRequest) {
                $request->attributes->set('isCpRequest', $isCpRequest);
            }
        }
    }

    /**
     * Restores previous cart for the current user if their current cart is empty.
     * Ideally this is only used when a user logs in.
     */
    public function restorePreviousCartForCurrentUser(): void
    {
        $currentUser = currentUserElement();
        $currentStoreId = app(Stores::class)->getCurrentStore()->id;

        if (!$currentUser) {
            return;
        }

        // If the current cart is empty see if the logged-in user has a previous cart
        // Get any cart that is not empty, is not trashed or complete, and belongings to the user
        /** @var Order|null $previousCartsWithLineItems */
        $previousCartsWithLineItems = Order::find()
            ->customer($currentUser)
            ->isCompleted(false)
            ->hasLineItems()
            ->trashed(false)
            ->storeId($currentStoreId)
            ->one();

        /** @var Order|null $anyPreviousCart */
        $anyPreviousCart = Order::find()
            ->customer($currentUser)
            ->isCompleted(false)
            ->trashed(false)
            ->storeId($currentStoreId)
            ->one();

        /** @var Order|null $currentCartInSession */
        $currentCartInSession = Order::find()
            ->number($this->getSessionCartNumber())
            ->isCompleted(false)
            ->hasLineItems()
            ->trashed(false)
            ->storeId($currentStoreId)
            ->one();

        /**
         * Cart restoring preference order:
         * 1. Give the cart in session to the current customer if they are logging in and there are items in the cart
         * 2. Restore a previous cart belonging to the customer that has line items
         * 3. Restore any other previous cart for the customer
         */
        if ($currentCartInSession) {
            // Give the cart to the current customer if they are logging in and there are items in the cart
            // Call get cart as this will switch the user and save it if needed
            // This session already holds the cart's number, so it keeps it.
            $this->getCart();
            return;
        }

        if ($previousCartsWithLineItems) {
            // Restore previous cart that has line items
            $this->cart = $previousCartsWithLineItems;
        } elseif ($anyPreviousCart) {
            // Finally try to restore any other previous cart for the customer
            $this->cart = $anyPreviousCart;
        } else {
            return;
        }

        // Give the restored cart a new number. The old one may be known to another session, such as a guest
        // who created the cart with this customer's email address, which must not keep access to it.
        $this->cart->number = $this->generateCartNumber();
        try {
            $saved = Elements::saveElement($this->cart, false);
        } catch (OrderCompletedException) { // @phpstan-ignore catch.neverThrown (thrown by Order::afterSave() through the element save)
            $saved = false;
        }

        if (!$saved) {
            // Couldn't save it, e.g. because another request completed it. Start again with a fresh cart.
            $this->forgetCart();
            return;
        }

        $this->setSessionCartNumber($this->cart->number);
    }

    /**
     * Removes all carts that are incomplete and older than the config setting.
     *
     * @return int The number of carts purged from the database
     */
    public function purgeIncompleteCarts(): int
    {
        if (!$this->plugin->getSettings()->purgeInactiveCarts) {
            return 0;
        }

        $configInterval = Config::durationInSeconds($this->plugin->getSettings()->purgeInactiveCartsDuration);
        $edge = new DateTime();
        $interval = new DateInterval("PT{$configInterval}S");
        $edge->sub($interval);

        $cartIdsQuery = DB::table(Table::ORDERS, 'orders')
            ->select('orders.id')
            ->where('orders.isCompleted', false)
            ->where('orders.dateUpdated', '<=', Query::prepareDateForDb($edge));

        event($event = new InactiveCartsPurging($cartIdsQuery));

        if (!$event->isValid) {
            return 0;
        }

        $cartIds = $event->inactiveCartsQuery->pluck('id')->all();

        if (empty($cartIds)) {
            return 0;
        }

        // The searchindex table is probably MyISAM, though
        DB::table(CraftTable::SEARCHINDEX)->whereIn('elementId', $cartIds)->delete();

        // Taken from craft\services\Elements::deleteElement(); Using the method directly
        // takes too many resources since it retrieves the order before deleting it.
        // Delete the elements table rows, which will cascade across all other InnoDB tables
        DB::table(CraftTable::ELEMENTS)->whereIn('id', $cartIds)->delete();

        return count($cartIds);
    }

    protected function loadCookie(): void
    {
        $this->cartCookie['name'] ??= $this->defaultCartCookieName();

        // Don't restore from cookie if the cart was explicitly forgotten this request.
        if ($this->cartNumber === false) {
            return;
        }

        if (!app()->runningInConsole()) {
            // If we have a cart cookie, assign it to the cart number.
            if (request()->hasCookie($this->cartCookie['name'])) {
                $this->setSessionCartNumber(request()->cookie($this->cartCookie['name']));
            }
        }
    }

    /**
     * The cart cookie name, unique to the app and the current store.
     */
    private function defaultCartCookieName(): string
    {
        $storeHandle = app(Stores::class)->getCurrentStore()->handle;

        return md5(sprintf('Craft.%s.%s.%s', self::class, config('app.name'), $storeHandle)) . '_commerce_cart';
    }

    /**
     * Gets the current payment currency ISO code
     * @todo in Commerce 6.0, replace the COMMERCE_PAYMENT_CURRENCY constant with a proper per-store config setting and surface validation errors instead of throwing InvalidConfigException
     */
    private function getCartPaymentCurrencyIso(): string
    {
        if ($this->cart) {
            // Is the payment currency locked to the constant
            if (defined('COMMERCE_PAYMENT_CURRENCY')) {
                $paymentCurrencies = app(PaymentCurrencies::class)->getAllPaymentCurrencies($this->cart->storeId);
                // if not in array
                if (!$paymentCurrencies->contains('iso', '==', COMMERCE_PAYMENT_CURRENCY)) {
                    throw new \RuntimeException('The COMMERCE_PAYMENT_CURRENCY constant is not set to a valid payment currency.');
                }

                $this->cart->paymentCurrency = COMMERCE_PAYMENT_CURRENCY;
            }

            return $this->cart->paymentCurrency;
        }

        return app(PaymentCurrencies::class)->getPrimaryPaymentCurrencyIso();
    }

    public function afterSaveUserHandler(ElementSaved $event): void
    {
        $segments = request()->actionSegments();
        $userSaveSegments = ['users', 'save-user'];
        $isUserSaveAction = $segments == $userSaveSegments;

        // we have a cart number, currently anon, and the current action being executed is user save
        if (!currentUserElement() &&
            !request()->isCpRequest() &&
            $isUserSaveAction
        ) {
            $currentCartNumber = $this->getSessionCartNumber();
            // Set the session flag to preserve the cart for this user
            session()->put('commerce:anonymousCartWithCredentialedCustomer:' . $currentCartNumber, true);
        }
    }
}

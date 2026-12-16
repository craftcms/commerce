<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce\gql\resolvers\mutations;

use Craft;
use craft\base\Element;
use craft\commerce\elements\Order;
use craft\commerce\gql\types\input\Address as AddressInput;
use craft\commerce\helpers\Gql as GqlHelper;
use craft\commerce\models\LineItem;
use craft\commerce\models\ShippingMethodOption;
use craft\commerce\Plugin;
use craft\elements\Address;
use craft\elements\User;
use craft\gql\base\ElementMutationResolver;
use craft\helpers\Json;
use GraphQL\Error\Error;
use GraphQL\Type\Definition\ResolveInfo;
use Illuminate\Support\Collection;
use yii\base\InvalidArgumentException;

/**
 * Resolves the storefront’s cart queries and mutations.
 *
 * Anyone with a guest cart’s number can use it, as with `commerce/cart/update-cart`. Carts that belong to a
 * customer with an account can only be used by that customer.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.8.0
 */
class Cart extends ElementMutationResolver
{
    /**
     * The scope that marks a schema as the session endpoint’s, where the cart can come from the session.
     */
    public const SESSION_SCOPE = 'cartSession:use';

    /**
     * Resolves the `cart` query.
     */
    public static function resolveCart(mixed $source, array $arguments): ?Order
    {
        return self::findCart($arguments['number'], 'read');
    }

    /**
     * Resolves the `currentCart` query: the session’s cart, or the signed-in customer’s latest cart.
     */
    public static function resolveCurrentCart(mixed $source, array $arguments): ?Order
    {
        $storeIds = self::allowedStoreIds('read');
        if (isset($arguments['storeId'])) {
            $storeIds = array_intersect($storeIds, [$arguments['storeId']]);
        }

        if (self::isSessionSchema()) {
            $cart = Plugin::getInstance()->getCarts()->peekCart();
            return $cart && in_array($cart->storeId, $storeIds) ? $cart : null;
        }

        $user = GqlHelper::getSchemaUser();
        if (!$user || empty($storeIds)) {
            return null;
        }

        return Order::find()
            ->customerId($user->id)
            ->andWhere(['commerce_orders.storeId' => $storeIds])
            ->isCompleted(false)
            ->orderBy(['dateUpdated' => SORT_DESC])
            ->one();
    }

    public function cartCreate(mixed $source, array $arguments): array
    {
        $plugin = Plugin::getInstance();
        $store = isset($arguments['storeId'])
            ? $plugin->getStores()->getStoreById($arguments['storeId'])
            : $plugin->getStores()->getCurrentStore();

        if (!$store || !in_array($store->id, self::allowedStoreIds('save'))) {
            throw new Error('No such store exists');
        }

        $cart = new Order([
            'number' => $plugin->getCarts()->generateCartNumber(),
            'storeId' => $store->id,
            'orderSiteId' => Craft::$app->getSites()->getCurrentSite()->id,
            'orderLanguage' => Craft::$app->language,
            'origin' => Order::ORIGIN_WEB,
        ]);

        $errors = [];
        if ($user = GqlHelper::getSchemaUser()) {
            $cart->setCustomer($user);
        } elseif (!empty($arguments['email'])) {
            $errors = $this->setEmail($cart, $arguments['email']);
        }

        $errors = array_merge($errors, $this->addLines($cart, $arguments['lines'] ?? []));

        if ($errors) {
            return ['cart' => null, 'userErrors' => $errors];
        }

        $errors = $this->save($cart);
        return ['cart' => $errors ? null : $cart, 'userErrors' => $errors];
    }

    public function cartLinesAdd(mixed $source, array $arguments): array
    {
        return $this->mutate($arguments, fn(Order $cart) => $this->addLines($cart, $arguments['lines']));
    }

    public function cartLinesUpdate(mixed $source, array $arguments): array
    {
        return $this->mutate($arguments, function(Order $cart) use ($arguments) {
            foreach ($arguments['lines'] as $data) {
                $lineItem = $this->lineItem($cart, $data['id']);
                if (!$lineItem) {
                    return [self::userError('lines', 'No such line item exists in the cart.')];
                }

                if (isset($data['options'])) {
                    try {
                        $lineItem->setOptions(Json::decode($data['options']));
                    } catch (InvalidArgumentException) {
                        return [self::userError('lines', 'Line item options must be JSON-encoded.')];
                    }
                }
                if (isset($data['note'])) {
                    $lineItem->note = $data['note'];
                }
                if (isset($data['qty'])) {
                    $lineItem->qty = $data['qty'];
                }

                if ($lineItem->qty <= 0) {
                    $cart->removeLineItem($lineItem);
                } else {
                    $cart->addLineItem($lineItem);
                }
            }

            return [];
        });
    }

    public function cartLinesRemove(mixed $source, array $arguments): array
    {
        return $this->mutate($arguments, function(Order $cart) use ($arguments) {
            foreach ($arguments['lineItemIds'] as $id) {
                $lineItem = $this->lineItem($cart, $id);
                if (!$lineItem) {
                    return [self::userError('lineItemIds', 'No such line item exists in the cart.')];
                }
                $cart->removeLineItem($lineItem);
            }

            return [];
        });
    }

    public function cartCouponCodeUpdate(mixed $source, array $arguments): array
    {
        return $this->mutate($arguments, function(Order $cart) use ($arguments) {
            $cart->couponCode = trim((string)($arguments['couponCode'] ?? '')) ?: null;
            return [];
        });
    }

    public function cartEmailUpdate(mixed $source, array $arguments): array
    {
        return $this->mutate($arguments, function(Order $cart) use ($arguments) {
            if (GqlHelper::getSchemaUser()) {
                return [self::userError('email', 'Signed-in customers’ carts use their account’s email address.')];
            }

            return $this->setEmail($cart, $arguments['email']);
        });
    }

    public function cartAddressesUpdate(mixed $source, array $arguments): array
    {
        return $this->mutate($arguments, function(Order $cart) use ($arguments) {
            foreach (['shipping', 'billing'] as $type) {
                $errors = $this->setAddress($cart, $type, $arguments);
                if ($errors) {
                    return $errors;
                }
            }

            // Enough of an address to estimate shipping and tax with, without a full address’s required fields
            if (array_key_exists('estimatedShippingAddress', $arguments)) {
                $estimate = $arguments['estimatedShippingAddress'];
                // Update the existing estimate in place, as `commerce/cart/update-cart` does
                if ($estimate !== null && $existing = $cart->getEstimatedShippingAddress()) {
                    $existing->setAttributes(AddressInput::normalizeValue($estimate));
                    $estimate = $existing;
                }
                $cart->setEstimatedShippingAddress($estimate === null || $estimate instanceof Address ? $estimate : AddressInput::normalizeValue($estimate));
            }

            if (!empty($arguments['billingSameAsShipping'])) {
                $cart->sourceBillingAddressId = $cart->sourceShippingAddressId;
                $cart->setBillingAddress($cart->getShippingAddress());
            } elseif (!empty($arguments['shippingSameAsBilling'])) {
                $cart->sourceShippingAddressId = $cart->sourceBillingAddressId;
                $cart->setShippingAddress($cart->getBillingAddress());
            }

            return [];
        });
    }

    public function cartNoticesClear(mixed $source, array $arguments): array
    {
        return $this->mutate($arguments, function(Order $cart) {
            $cart->clearNotices();
            return [];
        });
    }

    public function cartShippingMethodUpdate(mixed $source, array $arguments): array
    {
        return $this->mutate($arguments, function(Order $cart) use ($arguments) {
            $available = Collection::make($cart->getAvailableShippingMethodOptions())
                ->filter(fn(ShippingMethodOption $option) => $option->matchesOrder)
                ->map(fn(ShippingMethodOption $option) => $option->getHandle());

            if (!$available->contains($arguments['shippingMethodHandle'])) {
                return [self::userError('shippingMethodHandle', 'That shipping method isn’t available for this cart.')];
            }

            $cart->shippingMethodHandle = $arguments['shippingMethodHandle'];
            return [];
        });
    }

    public function cartGatewayUpdate(mixed $source, array $arguments): array
    {
        return $this->mutate($arguments, function(Order $cart) use ($arguments) {
            $available = Plugin::getInstance()->getGateways()->getAllCustomerEnabledGatewaysAndAvailableForUseWithOrder($cart);

            if (!$available->contains(fn($gateway) => $gateway->id === $arguments['gatewayId'])) {
                return [self::userError('gatewayId', 'That payment gateway isn’t available for this cart.')];
            }

            $cart->setGatewayId($arguments['gatewayId']);
            return [];
        });
    }

    public function cartFieldsUpdate(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): array
    {
        $arguments = $this->recursivelyNormalizeArgumentValues($resolveInfo, $arguments);
        $handles = array_keys(array_intersect_key($arguments, $this->getResolutionData(self::CONTENT_FIELD_KEY) ?? []));

        return $this->mutate($arguments, function(Order $cart) use ($arguments, $handles) {
            foreach ($handles as $handle) {
                $cart->setFieldValueFromRequest($handle, $arguments[$handle]);
            }
            return [];
        }, $handles);
    }

    /**
     * Applies a change to the cart named in the arguments (or the session’s cart) and saves it.
     *
     * @param callable $change Makes the change, and returns any user errors.
     * @param string[] $customFields The handles of custom fields that were changed, to validate them like the cart controller does.
     * @return array The mutation payload.
     */
    private function mutate(array $arguments, callable $change, array $customFields = []): array
    {
        $cart = isset($arguments['number'])
            ? self::findCart($arguments['number'], 'save')
            : self::sessionCart();

        if (!$cart) {
            throw new Error('No such cart exists');
        }

        // Same lock as `commerce/cart/update-cart`
        $mutex = Craft::$app->getMutex();
        $lockName = "order:$cart->number";
        if (!$mutex->acquire($lockName, 5)) {
            throw new Error('The cart is being updated by another request. Please try again.');
        }

        try {
            // Signed-in customers take over guest carts, like they do in the session
            $user = GqlHelper::getSchemaUser();
            if ($user && $cart->getCustomerId() !== $user->id) {
                $cart->setCustomer($user);
            }

            $errors = $change($cart) ?: $this->save($cart, $customFields);

            if ($errors) {
                // Nothing was saved
                return ['cart' => Order::find()->id($cart->id)->one(), 'userErrors' => $errors];
            }

            return ['cart' => $cart, 'userErrors' => []];
        } finally {
            $mutex->release($lockName);
        }
    }

    /**
     * Validates and saves the cart, as `commerce/cart/update-cart` does.
     *
     * @return array User errors, if it couldn’t be saved.
     */
    private function save(Order $cart, array $customFields = []): array
    {
        $settings = Plugin::getInstance()->getSettings();
        $attributes = $cart->activeAttributes();

        if ($customFields && $settings->validateCartCustomFieldsOnSubmission) {
            $cart->setScenario(Element::SCENARIO_LIVE);
            $attributes = array_merge($attributes, array_map(fn($handle) => "field:$handle", $customFields));
        }

        if ($cart->validate($attributes, false) && Craft::$app->getElements()->saveElement($cart, false, false, $settings->updateCartSearchIndexes)) {
            return [];
        }

        $errors = [];
        foreach ($cart->getErrors() as $attribute => $messages) {
            foreach ($messages as $message) {
                $errors[] = self::userError($attribute, $message);
            }
        }

        return $errors ?: [self::userError(null, 'Unable to update the cart.')];
    }

    /**
     * Returns an incomplete cart the requester can use, or null.
     *
     * @param string $action `read` or `save`
     */
    private static function findCart(string $number, string $action): ?Order
    {
        $cart = Order::find()->number($number)->isCompleted(false)->one();

        if (!$cart || !in_array($cart->storeId, self::allowedStoreIds($action))) {
            return null;
        }

        $customer = $cart->getCustomer();
        if (!$customer || !$customer->getIsCredentialed()) {
            return $cart;
        }

        // Carts that belong to a customer with an account are theirs alone
        $user = GqlHelper::getSchemaUser();
        if ($user && $user->id === $customer->id) {
            return $cart;
        }

        // …or a session the cart was loaded into, as with `commerce/cart/load-cart`
        if (self::isSessionSchema() && Craft::$app->getSession()->get("commerce:anonymousCartWithCredentialedCustomer:$number")) {
            return $cart;
        }

        return null;
    }

    /**
     * Returns the session’s cart, creating it if needed, on the session endpoint.
     */
    private static function sessionCart(): ?Order
    {
        if (!self::isSessionSchema()) {
            return null;
        }

        $cart = Plugin::getInstance()->getCarts()->getCart(true);
        return in_array($cart->storeId, self::allowedStoreIds('save')) ? $cart : null;
    }

    /**
     * @return int[] The IDs of the stores whose carts the schema allows the action on.
     */
    private static function allowedStoreIds(string $action): array
    {
        $uids = GqlHelper::extractAllowedEntitiesFromSchema($action)['carts'] ?? [];

        return Plugin::getInstance()->getStores()->getAllStores()
            ->filter(fn($store) => in_array($store->uid, $uids, true))
            ->map(fn($store) => $store->id)
            ->values()
            ->all();
    }

    /**
     * Whether the cart can come from the session: on Craft’s `/api` endpoint for a domain listed in the
     * `statefulDomains` config setting, or on the deprecated `commerce/storefront/graphql` action.
     */
    private static function isSessionSchema(): bool
    {
        // `GqlSchema::$session` was added in Craft 5.13
        $schema = Craft::$app->getGql()->getActiveSchema();
        if (property_exists($schema, 'session') && $schema->session) {
            return true;
        }

        [$component, $action] = explode(':', self::SESSION_SCOPE);
        return GqlHelper::canSchema($component, $action);
    }

    private static function userError(?string $field, string $message): array
    {
        return ['field' => $field, 'message' => $message];
    }

    /**
     * @return array User errors
     */
    private function addLines(Order $cart, array $lines): array
    {
        $lineItems = Plugin::getInstance()->getLineItems();

        foreach ($lines as $data) {
            try {
                $options = isset($data['options']) ? Json::decode($data['options']) : [];
            } catch (InvalidArgumentException) {
                return [self::userError('lines', 'Line item options must be JSON-encoded.')];
            }

            $qty = $data['qty'] ?? 1;
            if ($qty <= 0) {
                return [self::userError('lines', 'Quantities must be greater than 0.')];
            }

            try {
                $lineItem = $lineItems->resolveLineItem($cart, $data['purchasableId'], $options ?? []);
            } catch (\Throwable) {
                return [self::userError('lines', 'No such purchasable exists.')];
            }

            // New line items already have a quantity of 1; existing ones are added to
            $lineItem->qty = $lineItem->id ? $lineItem->qty + $qty : $qty;

            if (isset($data['note'])) {
                $lineItem->note = $data['note'];
            }

            $cart->addLineItem($lineItem);
        }

        return [];
    }

    private function lineItem(Order $cart, int $id): ?LineItem
    {
        foreach ($cart->getLineItems() as $lineItem) {
            if ($lineItem->id === $id) {
                return $lineItem;
            }
        }

        return null;
    }

    /**
     * @return array User errors
     */
    private function setEmail(Order $cart, string $email): array
    {
        try {
            $customer = Craft::$app->getUsers()->ensureUserByEmail($email);
        } catch (\Throwable $e) {
            return [self::userError('email', $e->getMessage())];
        }

        $cart->setCustomer($customer);

        // Keep the session able to use the cart, as `commerce/cart/update-cart` does
        if ($customer->getIsCredentialed() && self::isSessionSchema()) {
            Craft::$app->getSession()->set("commerce:anonymousCartWithCredentialedCustomer:$cart->number", true);
        }

        return [];
    }

    /**
     * Sets the shipping or billing address from the arguments, if they include it.
     *
     * @param string $type `shipping` or `billing`
     * @return array User errors
     */
    private function setAddress(Order $cart, string $type, array $arguments): array
    {
        $setter = 'set' . ucfirst($type) . 'Address';
        $sourceAttribute = 'source' . ucfirst($type) . 'AddressId';

        if (isset($arguments["{$type}AddressId"])) {
            // Address book entries belong to the signed-in customer
            $user = GqlHelper::getSchemaUser();
            /** @var Address|null $address */
            $address = $user instanceof User
                ? Collection::make($user->getAddresses())->firstWhere('id', $arguments["{$type}AddressId"])
                : null;

            if (!$address) {
                return [self::userError("{$type}AddressId", 'No such address exists in your address book.')];
            }

            $cart->$sourceAttribute = $address->id;
            $cart->$setter(Craft::$app->getElements()->duplicateElement($address, [
                'primaryOwner' => $cart,
                'owner' => $cart,
            ]));
        } elseif (array_key_exists("{$type}Address", $arguments)) {
            $cart->$sourceAttribute = null;
            $cart->$setter(AddressInput::normalizeValue($arguments["{$type}Address"]));
        }

        return [];
    }
}

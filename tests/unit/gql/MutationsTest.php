<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\gql;

use Craft;
use craft\commerce\db\Table;
use craft\commerce\elements\Order;
use craft\commerce\elements\Product;
use craft\commerce\elements\Transfer;
use craft\commerce\elements\Variant;
use craft\commerce\helpers\Gql as GqlHelper;
use craft\commerce\models\InventoryLocation;
use craft\commerce\Plugin;
use craft\db\Query;
use craft\enums\CmsEdition;
use craft\helpers\StringHelper;
use craft\models\GqlSchema;
use craft\test\TestCase;
use craftcommercetests\fixtures\OrdersFixture;
use RuntimeException;
use yii\base\Event;

/**
 * Tests Commerce’s GraphQL mutations.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.8.0
 */
class MutationsTest extends TestCase
{
    private bool $lazyGqlTypes;

    public function _fixtures(): array
    {
        return [
            'orders' => [
                'class' => OrdersFixture::class,
            ],
        ];
    }

    protected function _before(): void
    {
        Craft::$app->edition = CmsEdition::Pro;

        // Prebuilt schemas can only be built once per process
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $this->lazyGqlTypes = $generalConfig->lazyGqlTypes;
        $generalConfig->lazyGqlTypes = true;
    }

    protected function _after(): void
    {
        Craft::$app->getConfig()->getGeneral()->lazyGqlTypes = $this->lazyGqlTypes;
        Craft::$app->getGql()->flushCaches();
        Craft::$app->getUser()->setIdentity(null);
    }

    public function testSaveProductWithVariants(): void
    {
        $uid = Plugin::getInstance()->getProductTypes()->getProductTypeByHandle('tShirts')->uid;
        $schema = $this->schema(["productTypes.$uid:read", "productTypes.$uid:create", "productTypes.$uid:save"]);

        $product = $this->execute($schema, 'mutation {
            save_tShirts_Product(title: "GraphQL Tee", sortOrder: ["new:2", "new:1"], variants: [
                {sku: "gql-small", basePrice: 10},
                {sku: "gql-large", basePrice: 12, isDefault: true}
            ]) { id title defaultSku variants { id sku price } }
        }')['data']['save_tShirts_Product'];

        self::assertSame('GraphQL Tee', $product['title']);
        self::assertSame('gql-large', $product['defaultSku']);
        self::assertSame(['gql-large', 'gql-small'], array_column($product['variants'], 'sku'));
        [$large, $small] = array_column($product['variants'], 'id');

        // Variants can be updated without changing which variants the product has
        $variants = $this->execute($schema, "mutation {
            save_tShirts_Product(id: {$product['id']}, variants: [{id: $small, basePrice: 9}, {sku: \"ignored\", basePrice: 1}]) { variants { sku price } }
        }")['data']['save_tShirts_Product']['variants'];

        self::assertSame([['sku' => 'gql-large', 'price' => 12.0], ['sku' => 'gql-small', 'price' => 9.0]], $variants);

        // Variants left out of the sort order are deleted
        $variants = $this->execute($schema, "mutation {
            save_tShirts_Product(id: {$product['id']}, sortOrder: [$large], variants: [{id: $large, basePrice: 15}]) { variants { id price } }
        }")['data']['save_tShirts_Product']['variants'];

        self::assertSame([['id' => $large, 'price' => 15.0]], $variants);
        self::assertNull(Variant::find()->id($small)->status(null)->one());

        // Variants can also be saved individually
        $variant = $this->execute($schema, "mutation {
            save_tShirts_Variant(productId: {$product['id']}, sku: \"gql-medium\", basePrice: 11) { sku product { id } }
        }")['data']['save_tShirts_Variant'];

        self::assertSame(['sku' => 'gql-medium', 'product' => ['id' => $product['id']]], $variant);
    }

    public function testProductAndVariantMutationsDefaultToAllowedSitesOnly(): void
    {
        $uid = Plugin::getInstance()->getProductTypes()->getProductTypeByHandle('tShirts')->uid;
        $siteUid = Craft::$app->getSites()->getSiteById(1000)->uid;
        $schema = new GqlSchema(['name' => 'Test', 'uid' => StringHelper::UUID(), 'scope' => [
            "sites.$siteUid:read", "productTypes.$uid:read", "productTypes.$uid:create", "productTypes.$uid:save",
        ]]);
        $product = Variant::find()->sku('hct-white')->one()->getOwner();
        $variantId = Variant::find()->sku('hct-white')->one()->id;

        // Omitting siteId uses the primary site, which this schema can’t edit
        foreach ([
            "save_tShirts_Product(id: $product->id, title: \"Primary\") { id }",
            "save_tShirts_Variant(id: $variantId, basePrice: 1) { id }",
        ] as $mutation) {
            $result = $this->execute($schema, "mutation { $mutation }");
            self::assertSame('Unable to perform the action.', $result['errors'][0]['message'] ?? null, json_encode($result));
        }
        self::assertSame($product->title, Product::find()->id($product->id)->one()->title);

        $result = $this->execute($schema, "mutation { save_tShirts_Product(id: $product->id, siteId: 1000, title: \"Site 1\") { title } }");
        self::assertSame('Site 1', $result['data']['save_tShirts_Product']['title'] ?? null, json_encode($result));
    }

    public function testStandaloneVariantCreationRespectsMaxVariants(): void
    {
        $uid = Plugin::getInstance()->getProductTypes()->getProductTypeByHandle('hoodies')->uid;
        $schema = $this->schema(["productTypes.$uid:read", "productTypes.$uid:save"]);
        $product = Variant::find()->sku('rad-hood')->one()->getOwner();

        $result = $this->execute($schema, "mutation { save_hoodies_Variant(productId: $product->id, sku: \"rad-hood-2\", basePrice: 1) { id } }");
        self::assertSame('Too many variants for this product.', $result['errors'][0]['message'] ?? null, json_encode($result));
        self::assertCount(1, Product::find()->id($product->id)->one()->getVariants(true));

        // Existing variants can still be updated
        $variantId = $product->getVariants(true)->first()->id;
        $result = $this->execute($schema, "mutation { save_hoodies_Variant(id: $variantId, basePrice: 5) { price } }");
        self::assertSame(['price' => 5.0], $result['data']['save_hoodies_Variant'] ?? null, json_encode($result));
    }

    public function testFailedProductDraftSaveDoesNotLeaveVariantDrafts(): void
    {
        $uid = Plugin::getInstance()->getProductTypes()->getProductTypeByHandle('tShirts')->uid;
        $schema = $this->schema(["productTypes.$uid:read", "productTypes.$uid:save"]);
        $product = Variant::find()->sku('hct-white')->one()->getOwner();
        $variantId = Variant::find()->sku('hct-white')->one()->id;
        $draftId = $this->execute($schema, "mutation { createProductDraft(id: $product->id) }")['data']['createProductDraft'];
        $variantDrafts = Variant::find()->drafts()->status(null)->count();

        // The first variant is duplicated as a draft before the unknown ID fails the mutation
        $result = $this->execute($schema, "mutation {
            save_tShirts_ProductDraft(draftId: $draftId, sortOrder: [$variantId, 999999], variants: [{id: $variantId, basePrice: 5}]) { id }
        }");
        self::assertSame('No such variant exists on this product', $result['errors'][0]['message'] ?? null, json_encode($result));
        self::assertSame($variantDrafts, Variant::find()->drafts()->status(null)->count());
    }

    public function testDraftMutationsRequireAnAllowedSite(): void
    {
        // The ukOnly product type only has the “Test site 3” site
        $uid = Plugin::getInstance()->getProductTypes()->getProductTypeByHandle('ukOnly')->uid;
        $schemaForSite = fn(int $siteId) => new GqlSchema(['name' => 'Test', 'uid' => StringHelper::UUID(), 'scope' => [
            'sites.' . Craft::$app->getSites()->getSiteById($siteId)->uid . ':read', "productTypes.$uid:read", "productTypes.$uid:save",
        ]]);
        $allowed = $schemaForSite(1002);
        $forbidden = $schemaForSite(1000);
        $productId = Variant::find()->sku('ddb-red')->siteId(1002)->one()->getOwner()->id;

        $result = $this->execute($forbidden, "mutation { createProductDraft(id: $productId) }");
        self::assertSame('Unable to perform the action.', $result['errors'][0]['message'] ?? null, json_encode($result));

        $draftId = $this->execute($allowed, "mutation { createProductDraft(id: $productId) }")['data']['createProductDraft'];
        $result = $this->execute($forbidden, "mutation { publishProductDraft(id: $draftId) }");
        self::assertSame('Unable to perform the action.', $result['errors'][0]['message'] ?? null, json_encode($result));
        $result = $this->execute($allowed, "mutation { publishProductDraft(id: $draftId) }");
        self::assertSame((string)$productId, $result['data']['publishProductDraft'] ?? null, json_encode($result));
    }

    public function testPublishingUnpublishedDraftsRequiresCreateScopeAndVariants(): void
    {
        $uid = Plugin::getInstance()->getProductTypes()->getProductTypeByHandle('tShirts')->uid;
        $createSchema = $this->schema(["productTypes.$uid:read", "productTypes.$uid:create", "productTypes.$uid:save"]);
        $saveSchema = $this->schema(["productTypes.$uid:read", "productTypes.$uid:save"]);
        $count = Product::find()->status(null)->count();

        $draftId = $this->execute($createSchema, 'mutation { save_tShirts_ProductDraft(asUnpublishedDraft: true, title: "No variants") { draftId } }')['data']['save_tShirts_ProductDraft']['draftId'];

        $result = $this->execute($saveSchema, "mutation { publishProductDraft(id: $draftId) }");
        self::assertSame('Unable to perform the action.', $result['errors'][0]['message'] ?? null, json_encode($result));

        // An enabled product needs a variant, even if its draft didn’t
        $result = $this->execute($createSchema, "mutation { publishProductDraft(id: $draftId) }");
        self::assertSame('Must have at least one variant.', $result['errors'][0]['message'] ?? null, json_encode($result));
        self::assertSame($count, Product::find()->status(null)->count());

        $result = $this->execute($createSchema, "mutation { save_tShirts_ProductDraft(draftId: $draftId, asUnpublishedDraft: true, title: \"Again\") { id } }");
        self::assertSame('An existing draft can’t be saved as a new unpublished draft.', $result['errors'][0]['message'] ?? null, json_encode($result));

        $result = $this->execute($createSchema, "mutation { save_tShirts_ProductDraft(draftId: $draftId, sortOrder: [\"new:1\"], variants: [{sku: \"unpublished-1\", basePrice: 1}]) { id } }");
        self::assertArrayNotHasKey('errors', $result, json_encode($result));
        $result = $this->execute($createSchema, "mutation { publishProductDraft(id: $draftId) }");
        self::assertSame(['unpublished-1'], Product::find()->id($result['data']['publishProductDraft'] ?? null)->one()?->getVariants()->pluck('sku')->all(), json_encode($result));
    }

    public function testNullListArgumentsLeaveRelationsUnchanged(): void
    {
        $typeUid = Plugin::getInstance()->getProductTypes()->getProductTypeByHandle('tShirts')->uid;
        $storeUid = Plugin::getInstance()->getStores()->getPrimaryStore()->uid;
        $schema = $this->schema([
            "productTypes.$typeUid:read", "productTypes.$typeUid:save",
            "orders.$storeUid:create", 'transfers.all:create',
        ]);
        $product = Variant::find()->sku('hct-white')->one()->getOwner();

        $result = $this->execute($schema, "mutation { save_tShirts_Product(id: $product->id, title: \"Null variants\", variants: null) { variants { sku } } }");
        self::assertSame([['sku' => 'hct-white'], ['sku' => 'hct-blue']], $result['data']['save_tShirts_Product']['variants'] ?? null, json_encode($result));

        $result = $this->execute($schema, 'mutation { save_Order(email: "null@example.com", lineItems: null) { lineItems { id } } }');
        self::assertSame([], $result['data']['save_Order']['lineItems'] ?? null, json_encode($result));

        // Reaches validation instead of failing to normalize the input
        $result = $this->execute($schema, 'mutation { save_Transfer(details: null) { id } }');
        self::assertStringContainsString('Origin Location Id cannot be blank.', $result['errors'][0]['message'] ?? '', json_encode($result));

        $result = $this->execute($schema, 'mutation { save_Transfer(details: [{inventoryItemId: 999999, quantity: 1}]) { id } }');
        self::assertSame('No such inventory item exists', $result['errors'][0]['message'] ?? null, json_encode($result));
    }

    public function testAuthenticatedUsersNeedPermissionToCreateProducts(): void
    {
        $productType = Plugin::getInstance()->getProductTypes()->getProductTypeByHandle('tShirts');
        $user = Craft::$app->getUsers()->getUserByUsernameOrEmail('customer2@crafttest.com');
        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, [
            'editSite:' . Craft::$app->getSites()->getPrimarySite()->uid,
            "commerce-viewProductType:$productType->uid",
            "commerce-saveProductType:$productType->uid",
        ]);
        $schema = Craft::$app->getGql()->getSchemaForUser(Craft::$app->getUsers()->getUserById($user->id));

        $result = $this->execute($schema, 'mutation { save_tShirts_Product(title: "New", sortOrder: ["new:1"], variants: [{sku: "new", basePrice: 1}]) { id } }');
        self::assertSame('Unable to perform the action.', $result['errors'][0]['message']);

        $productId = Product::find()->typeId($productType->id)->one()->id;
        $result = $this->execute($schema, "mutation { save_tShirts_Product(id: $productId, title: \"Renamed\") { title } }");
        self::assertSame('Renamed', $result['data']['save_tShirts_Product']['title']);
    }

    public function testProductDrafts(): void
    {
        $productType = Plugin::getInstance()->getProductTypes()->getProductTypeByHandle('tShirts');
        $user = Craft::$app->getUsers()->getUserByUsernameOrEmail('customer2@crafttest.com');
        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, [
            'accessCp',
            'editSite:' . Craft::$app->getSites()->getPrimarySite()->uid,
            "commerce-viewProductType:$productType->uid",
            "commerce-saveProductType:$productType->uid",
        ]);
        $user = Craft::$app->getUsers()->getUserById($user->id);
        $schema = Craft::$app->getGql()->getSchemaForUser($user);
        self::assertContains('elements.drafts:read', $schema->scope);

        $product = Product::find()->typeId($productType->id)->one();
        $variants = $product->getVariants(true)->all();
        $variantId = $variants[0]->id;
        $price = $variants[0]->basePrice;

        // creatorId is ignored for authenticated requests
        $draftId = $this->execute($schema, "mutation { createProductDraft(id: $product->id, name: \"Draft\", creatorId: 1) }")['data']['createProductDraft'];
        $draft = Product::find()->draftId($draftId)->status(null)->one();
        self::assertSame($user->id, $draft->creatorId);

        $result = $this->execute($schema, "mutation {
            save_tShirts_ProductDraft(draftId: $draftId, title: \"Draft title\", sortOrder: [$variantId], variants: [{id: $variantId, basePrice: 99}]) {
                id title isDraft variants { price }
            }
        }")['data']['save_tShirts_ProductDraft'];
        self::assertSame(['title' => 'Draft title', 'isDraft' => true, 'variants' => [['price' => 99.0]]], array_diff_key($result, ['id' => true]));

        // The draft’s variants require the drafts scope, like the draft itself
        $draftVariantsQuery = "{ variants(productId: {$result['id']}) { price } }";
        $readScope = ["productTypes.$productType->uid:read"];
        self::assertSame([], $this->execute($this->schema($readScope), $draftVariantsQuery)['data']['variants']);
        self::assertSame([['price' => 99.0]], $this->execute($this->schema([...$readScope, 'elements.drafts:read']), $draftVariantsQuery)['data']['variants']);

        // The canonical product and its variants are untouched until the draft is published
        $canonical = Product::find()->id($product->id)->status(null)->one();
        self::assertSame($product->title, $canonical->title);
        self::assertCount(count($variants), $canonical->getVariants(true));
        self::assertEquals($price, Variant::find()->id($variantId)->status(null)->one()->basePrice);

        $drafts = $this->execute($schema, "{ products(drafts: true, draftOf: $product->id, status: null) { draftId draftName } }")['data']['products'];
        self::assertSame([['draftId' => (int)$draftId, 'draftName' => 'Draft']], $drafts);

        $id = $this->execute($schema, "mutation { publishProductDraft(id: $draftId) }")['data']['publishProductDraft'];
        self::assertSame((string)$product->id, $id);
        $canonical = Product::find()->id($product->id)->status(null)->one();
        self::assertSame('Draft title', $canonical->title);
        self::assertSame([$variantId], $canonical->getVariants(true)->pluck('id')->all());
        self::assertEquals(99, Variant::find()->id($variantId)->status(null)->one()->basePrice);
    }

    public function testSaveOrder(): void
    {
        $storeUid = Plugin::getInstance()->getStores()->getPrimaryStore()->uid;
        $schema = $this->schema(["orders.$storeUid:create", "orders.$storeUid:save"]);
        $white = Variant::find()->sku('hct-white')->one()->id;
        $blue = Variant::find()->sku('hct-blue')->one()->id;

        // The order’s site must belong to its store
        $result = $this->execute($schema, 'mutation { save_Order(email: "gql@example.com", orderSiteId: 1001) { id } }');
        self::assertSame('No such site exists in the order’s store', $result['errors'][0]['message'] ?? null, json_encode($result));

        // The order language follows its site
        $siteStore = Plugin::getInstance()->getStores()->getStoreBySiteId(1001);
        $siteStoreSchema = $this->schema(["orders.$siteStore->uid:create"]);
        $id = $this->execute($siteStoreSchema, "mutation { save_Order(email: \"gql@example.com\", storeId: $siteStore->id, orderSiteId: 1001) { id } }")['data']['save_Order']['id'];
        self::assertSame('nl', Order::find()->id($id)->one()->orderLanguage);

        $order = $this->execute($schema, "mutation {
            save_Order(email: \"gql@example.com\", lineItems: [{purchasableId: $white, qty: 2}]) {
                id email isCompleted lineItems { id sku qty }
            }
        }")['data']['save_Order'];

        self::assertSame('gql@example.com', $order['email']);
        self::assertFalse($order['isCompleted']);
        self::assertSame([['sku' => 'hct-white', 'qty' => 2]], array_map(fn($li) => ['sku' => $li['sku'], 'qty' => $li['qty']], $order['lineItems']));

        // Line items left out of the list are removed, and the order can be completed
        $order = $this->execute($schema, "mutation {
            save_Order(id: {$order['id']}, lineItems: [{purchasableId: $blue, qty: 3}], isCompleted: true) {
                isCompleted dateOrdered lineItems { sku qty }
            }
        }")['data']['save_Order'];

        self::assertTrue($order['isCompleted']);
        self::assertNotNull($order['dateOrdered']);
        self::assertSame([['sku' => 'hct-blue', 'qty' => 3]], $order['lineItems']);
    }

    public function testOrderMutationsRejectDuplicateLineItemsAndForeignStatuses(): void
    {
        $storeUid = Plugin::getInstance()->getStores()->getPrimaryStore()->uid;
        $schema = $this->schema(["orders.$storeUid:read", "orders.$storeUid:create", "orders.$storeUid:save"]);
        $white = Variant::find()->sku('hct-white')->one()->id;
        $order = $this->execute($schema, "mutation {
            save_Order(email: \"gql@example.com\", lineItems: [{purchasableId: $white, qty: 1}]) { id number shortNumber lineItems { id } }
        }")['data']['save_Order'];
        $lineItemId = $order['lineItems'][0]['id'];

        // Order numbers are single values
        $result = $this->execute($schema, "{
            byNumber: orders(number: \"{$order['number']}\", isCompleted: false) { id }
            byShortNumber: orders(shortNumber: \"{$order['shortNumber']}\", isCompleted: false) { id }
        }")['data'];
        self::assertSame([['id' => $order['id']]], $result['byNumber']);
        self::assertSame([['id' => $order['id']]], $result['byShortNumber']);

        $result = $this->execute($schema, "mutation {
            save_Order(id: {$order['id']}, lineItems: [{id: $lineItemId, qty: 1}, {id: $lineItemId, qty: 2}]) { id }
        }");
        self::assertSame('No such line item exists on this order', $result['errors'][0]['message']);

        $foreignStatusId = (new Query())
            ->select('id')
            ->from(Table::ORDERSTATUSES)
            ->where(['not', ['storeId' => Plugin::getInstance()->getStores()->getPrimaryStore()->id]])
            ->scalar();
        self::assertNotFalse($foreignStatusId);
        $result = $this->execute($schema, "mutation { save_Order(id: {$order['id']}, orderStatusId: $foreignStatusId) { id } }");
        self::assertSame('No such order status exists', $result['errors'][0]['message']);

        $order = Order::find()->id($order['id'])->one();
        self::assertNull($order->orderStatusId);
        self::assertEquals(1, $order->getTotalQty());
    }

    public function testAuthenticatedUsersNeedPermissionToEditOrders(): void
    {
        $orderId = Order::find()->isCompleted()->one()->id;
        $user = Craft::$app->getUsers()->getUserByUsernameOrEmail('customer1@crafttest.com');
        $mutation = "mutation { save_Order(id: $orderId, message: \"Hi\") { id } }";

        // Customers can query their own orders, but not edit them
        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, []);
        $schema = Craft::$app->getGql()->getSchemaForUser(Craft::$app->getUsers()->getUserById($user->id));
        $storeUid = Plugin::getInstance()->getStores()->getPrimaryStore()->uid;
        self::assertContains("orders.$storeUid:read", $schema->scope);
        self::assertNotContains("orders.$storeUid:save", $schema->scope);
        self::assertArrayNotHasKey('save_Order', $this->execute($schema, $mutation)['data'] ?? []);

        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, ['commerce-manageOrders', 'commerce-editOrders']);
        $schema = Craft::$app->getGql()->getSchemaForUser(Craft::$app->getUsers()->getUserById($user->id));
        self::assertSame((string)$orderId, $this->execute($schema, $mutation)['data']['save_Order']['id']);
        self::assertSame('Hi', Order::find()->id($orderId)->one()->message);
    }

    public function testAuthenticatedUsersCanManageTransfers(): void
    {
        // Authenticated users with the “Manage inventory transfers” permission can manage transfers
        $user = Craft::$app->getUsers()->getUserByUsernameOrEmail('customer2@crafttest.com');
        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, ['commerce-manageInventoryTransfers']);
        $schema = Craft::$app->getGql()->getSchemaForUser(Craft::$app->getUsers()->getUserById($user->id));
        $origin = Plugin::getInstance()->getInventoryLocations()->getAllInventoryLocations()->first()->id;
        $destination = new InventoryLocation(['name' => 'Warehouse', 'handle' => 'warehouse']);
        Plugin::getInstance()->getInventoryLocations()->saveInventoryLocation($destination, false);
        $purchasableId = Variant::find()->sku('hct-white')->one()->id;

        $transfer = $this->execute($schema, "mutation {
            save_Transfer(originLocationId: $origin, destinationLocationId: $destination->id, details: [{purchasableId: $purchasableId, quantity: 2}]) {
                id transferStatus details { inventoryItemDescription quantity }
            }
        }")['data']['save_Transfer'];

        self::assertSame('draft', $transfer['transferStatus']);
        self::assertSame([['inventoryItemDescription' => 'hct-white', 'quantity' => 2]], $transfer['details']);

        $status = $this->execute($schema, "mutation { save_Transfer(id: {$transfer['id']}, markAsPending: true) { transferStatus } }");
        self::assertSame('pending', $status['data']['save_Transfer']['transferStatus']);

        $result = $this->execute($schema, "mutation { save_Transfer(id: {$transfer['id']}, details: [{purchasableId: $purchasableId, quantity: 1}]) { id } }");
        self::assertSame('Only draft transfers’ locations and items can be changed.', $result['errors'][0]['message']);

        $result = $this->execute($schema, "mutation { deleteTransfer(id: {$transfer['id']}) }");
        self::assertSame('Only draft transfers can be deleted.', $result['errors'][0]['message']);
    }

    public function testTransferDispatchValidatesDetailsAndWritesInventory(): void
    {
        $schema = $this->schema(['transfers.all:create', 'transfers.all:save', 'transfers.all:read']);
        $origin = Plugin::getInstance()->getInventoryLocations()->getAllInventoryLocations()->first()->id;
        $destination = new InventoryLocation(['name' => 'Warehouse', 'handle' => 'warehouse']);
        self::assertTrue(Plugin::getInstance()->getInventoryLocations()->saveInventoryLocation($destination, false));
        $variant = Variant::find()->sku('hct-white')->one();
        $blueId = Variant::find()->sku('hct-blue')->one()->id;
        $locations = "originLocationId: $origin, destinationLocationId: $destination->id";
        $draft = $this->execute($schema, "mutation { save_Transfer($locations, details: [{purchasableId: $variant->id, quantity: 2}]) { id } }")['data']['save_Transfer']['id'];
        $count = Transfer::find()->count();

        foreach ([-1, 0, 100000] as $quantity) {
            foreach ([$locations, "id: $draft"] as $identify) {
                $result = $this->execute($schema, "mutation {
                    save_Transfer($identify, markAsPending: true, details: [{purchasableId: $variant->id, quantity: $quantity}, {purchasableId: $blueId, quantity: 2}]) { id }
                }");
                self::assertNotEmpty($result['errors'] ?? [], "Quantity $quantity must be rejected.");
                self::assertSame($count, Transfer::find()->count());
                $fresh = Transfer::find()->id($draft)->one();
                self::assertSame('draft', $fresh->getTransferStatus()->value);
                self::assertSame(2, $fresh->getDetails()[0]->quantity);
                self::assertSame(0, (int)(new Query())->from(Table::INVENTORYTRANSACTIONS)->where(['transferId' => $draft])->count());
            }
        }

        $transactionCount = (new Query())->from(Table::INVENTORYTRANSACTIONS)->count();
        $handler = function(Event $event) {
            if ($event->sender->getTransferStatus()->value === 'pending') {
                throw new RuntimeException('Dispatch failed after inventory update.');
            }
        };
        Event::on(Transfer::class, Transfer::EVENT_AFTER_SAVE, $handler);
        try {
            foreach ([$locations, "id: $draft"] as $identify) {
                $result = $this->execute($schema, "mutation { save_Transfer($identify, markAsPending: true, details: [{purchasableId: $variant->id, quantity: 3}]) { id } }");
                self::assertNotEmpty($result['errors']);
                self::assertSame($count, Transfer::find()->count());
                $fresh = Transfer::find()->id($draft)->one();
                self::assertSame('draft', $fresh->getTransferStatus()->value);
                self::assertSame(2, $fresh->getDetails()[0]->quantity);
                self::assertSame($transactionCount, (new Query())->from(Table::INVENTORYTRANSACTIONS)->count());
            }
        } finally {
            Event::off(Transfer::class, Transfer::EVENT_AFTER_SAVE, $handler);
        }

        // Both create-and-dispatch and editing an existing draft must write the ledger exactly once.
        foreach ([[$locations, 1], ["id: $draft", 99999]] as [$identify, $quantity]) {
            $result = $this->execute($schema, "mutation {
                save_Transfer($identify, markAsPending: true, details: [{purchasableId: $variant->id, quantity: $quantity}]) { id transferStatus details { quantity } }
            }");
            self::assertArrayNotHasKey('errors', $result);
            $transfer = $result['data']['save_Transfer'];
            self::assertSame('pending', $transfer['transferStatus']);
            self::assertSame([['quantity' => $quantity]], $transfer['details']);
            $rows = (new Query())->from(Table::INVENTORYTRANSACTIONS)->where(['transferId' => $transfer['id']])->orderBy(['quantity' => SORT_ASC])->all();
            self::assertSame([-$quantity, $quantity], array_map(fn($row) => (int)$row['quantity'], $rows));
            self::assertSame(['available', 'incoming'], array_column($rows, 'type'));
            self::assertSame([$origin, $destination->id], array_map(fn($row) => (int)$row['inventoryLocationId'], $rows));
            self::assertSame([$variant->getInventoryItem()->id, $variant->getInventoryItem()->id], array_map(fn($row) => (int)$row['inventoryItemId'], $rows));
            $retry = $this->execute($schema, "mutation { save_Transfer(id: {$transfer['id']}, markAsPending: true) { id } }");
            self::assertNotEmpty($retry['errors']);
            self::assertSame(2, (int)(new Query())->from(Table::INVENTORYTRANSACTIONS)->where(['transferId' => $transfer['id']])->count());
        }
    }

    public function testDraftSaveRequiresDraftOrUnpublishedCreation(): void
    {
        $type = Plugin::getInstance()->getProductTypes()->getProductTypeByHandle('tShirts');
        $schema = $this->schema(["productTypes.$type->uid:read", "productTypes.$type->uid:create", "productTypes.$type->uid:save", 'elements.drafts:read']);
        $count = Product::find()->status(null)->count();
        $result = $this->execute($schema, 'mutation { save_tShirts_ProductDraft(title: "Not canonical") { id } }');
        self::assertSame('A draft ID is required unless creating an unpublished draft.', $result['errors'][0]['message']);
        self::assertSame($count, Product::find()->status(null)->count());

        $result = $this->execute($schema, 'mutation {
            save_tShirts_ProductDraft(asUnpublishedDraft: true, title: "Unpublished", sortOrder: ["new:1"], variants: [{sku: "unpublished", basePrice: 5}]) { id draftId isDraft isUnpublishedDraft }
        }');
        self::assertTrue($result['data']['save_tShirts_ProductDraft']['isDraft']);
        self::assertTrue($result['data']['save_tShirts_ProductDraft']['isUnpublishedDraft']);
        self::assertSame($count, Product::find()->status(null)->count());

        $result = $this->execute($schema, 'mutation { save_tShirts_Product(title: "Null variant", variants: [null]) { id } }');
        self::assertNotEmpty($result['errors']);
        self::assertStringNotContainsString('Something went wrong', $result['errors'][0]['message']);
    }

    public function testVariantDeletionUsesProductSavePermission(): void
    {
        $type = Plugin::getInstance()->getProductTypes()->getProductTypeByHandle('tShirts');
        $user = Craft::$app->getUsers()->getUserByUsernameOrEmail('customer2@crafttest.com');
        $permissions = ['editSite:' . Craft::$app->getSites()->getPrimarySite()->uid, "commerce-viewProductType:$type->uid"];
        $variant = Variant::find()->sku('hct-white')->one();

        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, [...$permissions, "commerce-deleteProductType:$type->uid"]);
        $schema = Craft::$app->getGql()->getSchemaForUser(Craft::$app->getUsers()->getUserById($user->id));
        $result = $this->execute($schema, "mutation { deleteVariant(id: $variant->id) }");
        self::assertNotEmpty($result['errors']);
        self::assertNotNull(Variant::find()->id($variant->id)->one());

        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, [...$permissions, "commerce-saveProductType:$type->uid"]);
        $schema = Craft::$app->getGql()->getSchemaForUser(Craft::$app->getUsers()->getUserById($user->id));
        $foreign = Variant::find()->sku('rad-hood')->one();
        $result = $this->execute($schema, "mutation { deleteVariant(id: $foreign->id) }");
        self::assertNotEmpty($result['errors'] ?? [], json_encode($result));
        $result = $this->execute($schema, "mutation { deleteVariant(id: $variant->id) }");
        self::assertArrayNotHasKey('errors', $result);
        self::assertTrue($result['data']['deleteVariant']);
        self::assertNull(Variant::find()->id($variant->id)->one());
    }

    public function testLastVariantOfEnabledProductCannotBeDeleted(): void
    {
        // Token schemas skip user authorization, so this can’t rely on Variant::canDelete()
        $uid = Plugin::getInstance()->getProductTypes()->getProductTypeByHandle('hoodies')->uid;
        $schema = $this->schema(["productTypes.$uid:read", "productTypes.$uid:save"]);
        $variantId = Variant::find()->sku('rad-hood')->one()->id;

        $result = $this->execute($schema, "mutation { deleteVariant(id: $variantId) }");
        self::assertSame('Must have at least one variant.', $result['errors'][0]['message'] ?? null, json_encode($result));
        self::assertNotNull(Variant::find()->id($variantId)->one());
    }

    public function testOrderAddressesCanBeClearedIndependently(): void
    {
        $uid = Plugin::getInstance()->getStores()->getPrimaryStore()->uid;
        $schema = $this->schema(["orders.$uid:create", "orders.$uid:save"]);
        $result = $this->execute($schema, 'mutation { save_Order(email: "addresses@example.com", billingAddress: {countryCode: "US", administrativeArea: "NY", locality: "New York", addressLine1: "1 Test", postalCode: "10001"}, shippingAddress: {countryCode: "CA", administrativeArea: "ON", locality: "Toronto", addressLine1: "2 Test", postalCode: "M5V 3L9"}) { id } }');
        self::assertArrayNotHasKey('errors', $result, json_encode($result));
        $id = $result['data']['save_Order']['id'];
        $result = $this->execute($schema, "mutation { save_Order(id: $id, billingAddress: null) { billingAddress { locality } shippingAddress { locality } } }");
        self::assertSame(['billingAddress' => null, 'shippingAddress' => ['locality' => 'Toronto']], $result['data']['save_Order']);
        $result = $this->execute($schema, "mutation { save_Order(id: $id, shippingAddress: null) { billingAddress { locality } shippingAddress { locality } } }");
        self::assertSame(['billingAddress' => null, 'shippingAddress' => null], $result['data']['save_Order']);
        $fresh = Order::find()->id($id)->one();
        self::assertNull($fresh->billingAddressId);
        self::assertNull($fresh->shippingAddressId);
    }

    public function testOrderCompletionErrorCanLeaveCompletedOrder(): void
    {
        $uid = Plugin::getInstance()->getStores()->getPrimaryStore()->uid;
        $schema = $this->schema(["orders.$uid:create", "orders.$uid:save"]);
        $id = $this->execute($schema, 'mutation { save_Order(email: "completion@example.com") { id } }')['data']['save_Order']['id'];
        $handler = function() {
            throw new RuntimeException('Completion event failed.');
        };

        Event::on(Order::class, Order::EVENT_AFTER_COMPLETE_ORDER, $handler);
        try {
            $result = $this->execute($schema, "mutation { save_Order(id: $id, message: \"Saved before completion\", isCompleted: true) { id } }");
            self::assertNotEmpty($result['errors']);
        } finally {
            Event::off(Order::class, Order::EVENT_AFTER_COMPLETE_ORDER, $handler);
        }
        $fresh = Order::find()->id($id)->one();
        self::assertSame('Saved before completion', $fresh->message);
        self::assertTrue($fresh->isCompleted);
        self::assertNotNull($fresh->dateOrdered);

        // A retry refetches the already-completed order instead of completing it a second time.
        $orderedAt = $fresh->dateOrdered;
        $result = $this->execute($schema, "mutation { save_Order(id: $id, isCompleted: true) { isCompleted } }");
        self::assertSame(['isCompleted' => true], $result['data']['save_Order']);
        self::assertEquals($orderedAt, Order::find()->id($id)->one()->dateOrdered);
    }

    public function testProductRevisionsIncludeHistoricalVariantsAndLatestRevision(): void
    {
        $type = Plugin::getInstance()->getProductTypes()->getProductTypeByHandle('tShirts');
        $product = Product::find()->typeId($type->id)->one();
        $first = Craft::$app->getRevisions()->createRevision($product, null, 'First', force: true);
        $second = Craft::$app->getRevisions()->createRevision(Product::find()->id($product->id)->one(), null, 'Second', force: true);
        $schema = $this->schema(["productTypes.$type->uid:read", "productTypes.$type->uid:save", 'elements.revisions:read', 'elements.inactive:read']);
        $result = $this->execute($schema, "{
            products(revisions: true, revisionOf: $product->id, status: null) { id variants { sku } }
            product(id: $product->id) { currentRevision { id revisionNotes } }
        }");
        self::assertCount(2, $result['data']['products']);
        foreach ($result['data']['products'] as $revision) {
            self::assertSame(['hct-white', 'hct-blue'], array_column($revision['variants'], 'sku'));
        }
        self::assertSame('Second', $result['data']['product']['currentRevision']['revisionNotes']);
        self::assertSame((string)$second, $result['data']['product']['currentRevision']['id']);
        self::assertNotSame($first, $second);

        // Canonical and historical variants must remain separate, even in the same eager-loading batch.
        $whiteId = $product->getVariants(true)->first()->id;
        $result = $this->execute($schema, "mutation { save_tShirts_Product(id: $product->id, sortOrder: [$whiteId]) { id } }");
        self::assertArrayNotHasKey('errors', $result);
        $result = $this->execute($schema, "{ products(id: [$product->id, $first], revisions: null, status: null) { id variants { sku } } }");
        $products = array_column($result['data']['products'], 'variants', 'id');
        self::assertSame([['sku' => 'hct-white']], $products[$product->id]);
        self::assertSame([['sku' => 'hct-white'], ['sku' => 'hct-blue']], $products[$first]);
    }

    public function testGuestCartMutations(): void
    {
        $schema = $this->cartSchema();
        $white = Variant::find()->sku('hct-white')->one()->id;
        $blue = Variant::find()->sku('hct-blue')->one()->id;

        $result = $this->execute($schema, "mutation {
            cartCreate(email: \"guest-cart@example.com\", lines: [{purchasableId: $white, qty: 2}]) {
                cart { number email lineItems { id sku qty } } userErrors { field message }
            }
        }");
        $payload = $result['data']['cartCreate'] ?? null;
        self::assertSame([], $payload['userErrors'] ?? null, json_encode($result));
        $number = $payload['cart']['number'];
        self::assertSame('guest-cart@example.com', $payload['cart']['email']);
        $whiteLineId = $payload['cart']['lineItems'][0]['id'];

        // Adding the same purchasable adds to its line; a new one gets its own
        $lines = $this->execute($schema, "mutation {
            cartLinesAdd(number: \"$number\", lines: [{purchasableId: $white, qty: 3}, {purchasableId: $blue}]) {
                cart { lineItems { id sku qty } } userErrors { message }
            }
        }")['data']['cartLinesAdd']['cart']['lineItems'];
        self::assertEquals(['hct-white' => 5, 'hct-blue' => 1], array_column($lines, 'qty', 'sku'));

        // A quantity of 0 removes the line
        $lines = $this->execute($schema, "mutation {
            cartLinesUpdate(number: \"$number\", lines: [{id: $whiteLineId, qty: 0}]) { cart { lineItems { sku } } }
        }")['data']['cartLinesUpdate']['cart']['lineItems'];
        self::assertSame([['sku' => 'hct-blue']], $lines);

        // Invalid input comes back as user errors and changes nothing
        $payload = $this->execute($schema, "mutation {
            cartShippingMethodUpdate(number: \"$number\", shippingMethodHandle: \"nope\") { cart { shippingMethodHandle } userErrors { field } }
        }")['data']['cartShippingMethodUpdate'];
        self::assertSame([['field' => 'shippingMethodHandle']], $payload['userErrors']);
        self::assertNull(Order::find()->number($number)->one()->shippingMethodHandle);

        // A partial address is enough for an estimate; a full one can be copied to the billing address
        $cart = $this->execute($schema, "mutation {
            cartAddressesUpdate(number: \"$number\", estimatedShippingAddress: {countryCode: \"US\", postalCode: \"97201\"}) {
                cart { estimatedShippingAddress { countryCode postalCode } shippingAddress { countryCode } } userErrors { message }
            }
        }")['data']['cartAddressesUpdate'];
        self::assertSame([], $cart['userErrors']);
        self::assertSame(['countryCode' => 'US', 'postalCode' => '97201'], $cart['cart']['estimatedShippingAddress']);
        self::assertNull($cart['cart']['shippingAddress']);

        $result = $this->execute($schema, "mutation {
            cartAddressesUpdate(number: \"$number\", billingSameAsShipping: true, shippingAddress: {
                countryCode: \"US\", administrativeArea: \"OR\", locality: \"Portland\", postalCode: \"97201\", addressLine1: \"1 Main St\"
            }) { cart { shippingAddress { locality } billingAddress { locality } } userErrors { message } }
        }");
        self::assertSame([], $result['data']['cartAddressesUpdate']['userErrors'] ?? null, json_encode($result));
        self::assertSame(['shippingAddress' => ['locality' => 'Portland'], 'billingAddress' => ['locality' => 'Portland']], $result['data']['cartAddressesUpdate']['cart']);

        // An invalid coupon is removed with a notice, which can then be cleared
        $notices = $this->execute($schema, "mutation {
            cartCouponCodeUpdate(number: \"$number\", couponCode: \"NOPE\") { cart { couponCode notices { type } } }
        }")['data']['cartCouponCodeUpdate']['cart'];
        self::assertSame(['couponCode' => null, 'notices' => [['type' => 'invalidCouponRemoved']]], $notices);
        $notices = $this->execute($schema, "mutation { cartNoticesClear(number: \"$number\") { cart { notices { type } } } }");
        self::assertSame([], $notices['data']['cartNoticesClear']['cart']['notices']);

        // Anyone with a guest cart’s number can read it
        self::assertSame($number, $this->execute($schema, "{ cart(number: \"$number\") { number } }")['data']['cart']['number']);
    }

    public function testCartsOfCustomersWithAccountsAreTheirsAlone(): void
    {
        $owner = Craft::$app->getUsers()->getUserByUsernameOrEmail('customer1@crafttest.com');
        $other = Craft::$app->getUsers()->getUserByUsernameOrEmail('customer2@crafttest.com');
        $white = Variant::find()->sku('hct-white')->one()->id;

        $number = $this->execute($this->cartSchema($owner), "mutation {
            cartCreate(lines: [{purchasableId: $white}]) { cart { number email } }
        }")['data']['cartCreate']['cart']['number'];
        self::assertSame($owner->id, Order::find()->number($number)->one()->getCustomerId());

        $query = "{ cart(number: \"$number\") { number } }";
        $mutation = "mutation { cartCouponCodeUpdate(number: \"$number\", couponCode: \"x\") { cart { number } } }";

        foreach ([null, $other] as $requester) {
            $schema = $this->cartSchema($requester);
            self::assertNull($this->execute($schema, $query)['data']['cart']);
            self::assertSame('No such cart exists', $this->execute($schema, $mutation)['errors'][0]['message'] ?? null);
        }

        $schema = $this->cartSchema($owner);
        self::assertSame($number, $this->execute($schema, $query)['data']['cart']['number']);
        self::assertSame($number, $this->execute($schema, '{ currentCart { number } }')['data']['currentCart']['number']);

        // Signed-in customers’ email comes from their account
        $payload = $this->execute($schema, "mutation {
            cartEmailUpdate(number: \"$number\", email: \"else@example.com\") { userErrors { field } }
        }")['data']['cartEmailUpdate'];
        self::assertSame([['field' => 'email']], $payload['userErrors']);

        // Completed orders aren’t carts, even to their customer
        $completed = Order::find()->isCompleted()->customerId($owner->id)->one()->number;
        self::assertNull($this->execute($schema, "{ cart(number: \"$completed\") { number } }")['data']['cart']);
    }

    public function testCartApiIsLimitedToTheSchemasStores(): void
    {
        $white = Variant::find()->sku('hct-white')->one()->id;
        $number = $this->execute($this->cartSchema(), "mutation {
            cartCreate(lines: [{purchasableId: $white}]) { cart { number } }
        }")['data']['cartCreate']['cart']['number'];

        $otherStore = Plugin::getInstance()->getStores()->getAllStores()->first(fn($store) => !$store->primary);
        self::assertNotNull($otherStore);
        $schema = $this->schema(["carts.$otherStore->uid:read", "carts.$otherStore->uid:save"]);
        self::assertNull($this->execute($schema, "{ cart(number: \"$number\") { number } }")['data']['cart']);

        // Without the scope, there’s no cart API at all
        $result = $this->execute($this->schema([]), "{ cart(number: \"$number\") { number } }");
        self::assertNotEmpty($result['errors'] ?? null);
    }

    public function testStorefrontSchemaManagesTheCustomersAddressBook(): void
    {
        $owner = Craft::$app->getUsers()->getUserByUsernameOrEmail('customer1@crafttest.com');
        $other = Craft::$app->getUsers()->getUserByUsernameOrEmail('customer2@crafttest.com');
        $white = Variant::find()->sku('hct-white')->one()->id;
        $schema = GqlHelper::storefrontSchema($owner);

        // Guests get no address book mutations
        $guest = $this->execute(GqlHelper::storefrontSchema(null), 'mutation { deleteAddress(id: 1) }');
        self::assertNotEmpty($guest['errors'] ?? null);

        // Craft’s own mutation saves to the customer’s address book…
        $result = $this->execute($schema, 'mutation {
            save_Address(title: "Home", countryCode: "US", administrativeArea: "OR", locality: "Portland", postalCode: "97201", addressLine1: "1 Main St") { id }
        }');
        $addressId = (int)($result['data']['save_Address']['id'] ?? 0);
        self::assertNotSame(0, $addressId, json_encode($result));
        $book = $this->execute($schema, '{ currentUser { addresses { id title } } }')['data']['currentUser']['addresses'];
        self::assertContains(['id' => (string)$addressId, 'title' => 'Home'], $book);

        // …and the cart API copies it onto the cart
        $number = $this->execute($schema, "mutation { cartCreate(lines: [{purchasableId: $white}]) { cart { number } } }")['data']['cartCreate']['cart']['number'];
        $payload = $this->execute($schema, "mutation {
            cartAddressesUpdate(number: \"$number\", shippingAddressId: $addressId, billingSameAsShipping: true) {
                cart { shippingAddress { id addressLine1 } billingAddress { addressLine1 } } userErrors { field }
            }
        }")['data']['cartAddressesUpdate'];
        self::assertSame([], $payload['userErrors']);
        self::assertSame('1 Main St', $payload['cart']['billingAddress']['addressLine1']);
        self::assertNotSame((string)$addressId, $payload['cart']['shippingAddress']['id']);

        // Another customer can’t change it or use it in their cart
        $otherSchema = GqlHelper::storefrontSchema($other);
        $result = $this->execute($otherSchema, "mutation { save_Address(id: $addressId, addressLine1: \"Taken\") { id } }");
        self::assertSame('Unable to perform the action.', $result['errors'][0]['message'] ?? null);
        $otherCart = $this->execute($otherSchema, "mutation { cartCreate(lines: [{purchasableId: $white}]) { cart { number } } }")['data']['cartCreate']['cart']['number'];
        $payload = $this->execute($otherSchema, "mutation {
            cartAddressesUpdate(number: \"$otherCart\", shippingAddressId: $addressId) { userErrors { field } }
        }")['data']['cartAddressesUpdate'];
        self::assertSame([['field' => 'shippingAddressId']], $payload['userErrors']);

        self::assertTrue($this->execute($schema, "mutation { deleteAddress(id: $addressId) }")['data']['deleteAddress']);
    }

    private function cartSchema(?\craft\elements\User $user = null): GqlSchema
    {
        $storeUid = Plugin::getInstance()->getStores()->getPrimaryStore()->uid;
        $schema = $this->schema(["carts.$storeUid:read", "carts.$storeUid:save"]);
        $schema->user = $user;
        return $schema;
    }

    private function schema(array $scope): GqlSchema
    {
        $scope[] = 'sites.' . Craft::$app->getSites()->getPrimarySite()->uid . ':read';
        return new GqlSchema(['name' => 'Test', 'uid' => StringHelper::UUID(), 'scope' => $scope]);
    }

    private function execute(GqlSchema $schema, string $query): array
    {
        $gql = Craft::$app->getGql();
        $gql->flushCaches();
        Craft::$app->getUser()->setIdentity($schema->user);
        return $gql->executeQuery($schema, $query, debugMode: true);
    }
}

<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\commerce;

use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\ckeditor\events\DefineLinkOptionsEvent;
use craft\ckeditor\Field as CKEditorField;
use craft\commerce\base\Purchasable;
use craft\commerce\behaviors\CustomerAddressBehavior;
use craft\commerce\behaviors\CustomerBehavior;
use craft\commerce\behaviors\StoreBehavior;
use craft\commerce\controllers\UsersController as CommerceUsersController;
use craft\commerce\db\Table;
use craft\commerce\debug\CommercePanel;
use craft\commerce\elements\Donation;
use craft\commerce\elements\Order;
use craft\commerce\elements\Product;
use craft\commerce\elements\Subscription;
use craft\commerce\elements\Transfer;
use craft\commerce\elements\Variant;
use craft\commerce\errors\PaymentException;
use craft\commerce\events\EmailEvent;
use craft\commerce\events\ProcessPaymentEvent;
use craft\commerce\exports\LineItemExport;
use craft\commerce\exports\OrderExport;
use craft\commerce\fieldlayoutelements\ProductTitleField;
use craft\commerce\fieldlayoutelements\PurchasableAllowedQtyField;
use craft\commerce\fieldlayoutelements\PurchasableAvailableForPurchaseField;
use craft\commerce\fieldlayoutelements\PurchasableDimensionsField;
use craft\commerce\fieldlayoutelements\PurchasableFreeShippingField;
use craft\commerce\fieldlayoutelements\PurchasablePriceField;
use craft\commerce\fieldlayoutelements\PurchasablePromotableField;
use craft\commerce\fieldlayoutelements\PurchasableSkuField;
use craft\commerce\fieldlayoutelements\PurchasableStockField;
use craft\commerce\fieldlayoutelements\PurchasableWeightField;
use craft\commerce\fieldlayoutelements\TransferManagementField;
use craft\commerce\fieldlayoutelements\UserAddressSettings;
use craft\commerce\fieldlayoutelements\VariantsField as VariantsLayoutElement;
use craft\commerce\fieldlayoutelements\VariantTitleField;
use craft\commerce\fields\Products as ProductsField;
use craft\commerce\fields\Variants as VariantsField;
use craft\commerce\gql\handlers\HasProduct;
use craft\commerce\gql\handlers\HasVariant;
use craft\commerce\gql\handlers\RelatedProducts;
use craft\commerce\gql\handlers\RelatedVariants;
use craft\commerce\gql\interfaces\elements\Donation as GqlDonationInterface;
use craft\commerce\gql\interfaces\elements\Order as GqlOrderInterface;
use craft\commerce\gql\interfaces\elements\Product as GqlProductInterface;
use craft\commerce\gql\interfaces\elements\Transfer as GqlTransferInterface;
use craft\commerce\gql\interfaces\elements\Variant as GqlVariantInterface;
use craft\commerce\gql\mutations\Cart as GqlCartMutations;
use craft\commerce\gql\mutations\Donation as GqlDonationMutations;
use craft\commerce\gql\mutations\Order as GqlOrderMutations;
use craft\commerce\gql\mutations\Product as GqlProductMutations;
use craft\commerce\gql\mutations\Transfer as GqlTransferMutations;
use craft\commerce\gql\queries\Cart as GqlCartQueries;
use craft\commerce\gql\queries\Donation as GqlDonationQueries;
use craft\commerce\gql\queries\Order as GqlOrderQueries;
use craft\commerce\gql\queries\Product as GqlProductQueries;
use craft\commerce\gql\queries\Settings as GqlSettingsQueries;
use craft\commerce\gql\queries\Transfer as GqlTransferQueries;
use craft\commerce\gql\queries\Variant as GqlVariantQueries;
use craft\commerce\gql\types\input\criteria\ProductRelation;
use craft\commerce\gql\types\input\criteria\VariantRelation;
use craft\commerce\helpers\ProjectConfigData;
use craft\commerce\linktypes\Product as ProductLinkType;
use craft\commerce\migrations\Install;
use craft\commerce\models\ProductType;
use craft\commerce\models\Settings;
use craft\commerce\plugin\Routes;
use craft\commerce\plugin\Services as CommerceServices;
use craft\commerce\plugin\Variables;
use craft\commerce\services\Carts;
use craft\commerce\services\CatalogPricing;
use craft\commerce\services\CatalogPricingRules;
use craft\commerce\services\Checkout;
use craft\commerce\services\Checkouts;
use craft\commerce\services\Coupons;
use craft\commerce\services\Currencies;
use craft\commerce\services\Customers;
use craft\commerce\services\Discounts;
use craft\commerce\services\Emails;
use craft\commerce\services\Formulas;
use craft\commerce\services\Gateways;
use craft\commerce\services\Inventory;
use craft\commerce\services\InventoryLocations;
use craft\commerce\services\LineItems;
use craft\commerce\services\LineItemStatuses;
use craft\commerce\services\OrderAdjustments;
use craft\commerce\services\OrderHistories;
use craft\commerce\services\OrderNotices;
use craft\commerce\services\Orders as OrdersService;
use craft\commerce\services\OrderStatuses;
use craft\commerce\services\PaymentCurrencies;
use craft\commerce\services\Payments;
use craft\commerce\services\PaymentSources;
use craft\commerce\services\Pdfs;
use craft\commerce\services\Plans;
use craft\commerce\services\Products;
use craft\commerce\services\ProductTypes;
use craft\commerce\services\Purchasables;
use craft\commerce\services\Sales;
use craft\commerce\services\ShippingCategories;
use craft\commerce\services\ShippingMethods;
use craft\commerce\services\ShippingRuleCategories;
use craft\commerce\services\ShippingRules;
use craft\commerce\services\ShippingZones;
use craft\commerce\services\Store;
use craft\commerce\services\Stores;
use craft\commerce\services\StoreSettings;
use craft\commerce\services\Subscriptions;
use craft\commerce\services\TaxCategories;
use craft\commerce\services\Taxes;
use craft\commerce\services\TaxRates;
use craft\commerce\services\TaxZones;
use craft\commerce\services\Transactions;
use craft\commerce\services\Transfers;
use craft\commerce\services\Transfers as TransfersService;
use craft\commerce\services\Variants as VariantsService;
use craft\commerce\services\Vat;
use craft\commerce\services\Webhooks;
use craft\commerce\web\twig\CraftVariableBehavior;
use craft\commerce\web\twig\Extension;
use craft\commerce\widgets\AverageOrderTotal;
use craft\commerce\widgets\NewCustomers;
use craft\commerce\widgets\Orders;
use craft\commerce\widgets\RepeatCustomers;
use craft\commerce\widgets\TopCustomers;
use craft\commerce\widgets\TopProducts;
use craft\commerce\widgets\TopProductTypes;
use craft\commerce\widgets\TopPurchasables;
use craft\commerce\widgets\TotalOrders;
use craft\commerce\widgets\TotalOrdersByCountry;
use craft\commerce\widgets\TotalRevenue;
use craft\console\Application as ConsoleApplication;
use craft\console\Controller as ConsoleController;
use craft\console\controllers\ResaveController;
use craft\controllers\UsersController;
use craft\db\Query;
use craft\debug\Module;
use craft\elements\Address;
use craft\elements\db\UserQuery;
use craft\elements\User as UserElement;
use craft\enums\CmsEdition;
use craft\events\DefineBehaviorsEvent;
use craft\events\DefineConsoleActionsEvent;
use craft\events\DefineEditUserScreensEvent;
use craft\events\DefineFieldLayoutFieldsEvent;
use craft\events\DeleteSiteEvent;
use craft\events\ExecuteGqlQueryEvent;
use craft\events\PopulateElementsEvent;
use craft\events\RebuildConfigEvent;
use craft\events\RegisterCacheOptionsEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterElementExportersEvent;
use craft\events\RegisterEmailMessagesEvent;
use craft\events\RegisterGqlArgumentHandlersEvent;
use craft\events\RegisterGqlEagerLoadableFields;
use craft\events\RegisterGqlMutationsEvent;
use craft\events\RegisterGqlQueriesEvent;
use craft\events\RegisterGqlSchemaComponentsEvent;
use craft\events\RegisterGqlTypesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\fields\Link;
use craft\fixfks\controllers\RestoreController;
use craft\gql\ArgumentManager;
use craft\gql\ElementQueryConditionBuilder;
use craft\helpers\ArrayHelper;
use craft\helpers\Console;
use craft\helpers\Db;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\models\FieldLayout;
use craft\models\Site;
use craft\redactor\events\RegisterLinkOptionsEvent;
use craft\redactor\Field as RedactorField;
use craft\services\Dashboard;
use craft\services\Elements;
use craft\services\Fields;
use craft\services\Gc;
use craft\services\Gql;
use craft\services\ProjectConfig;
use craft\services\Sites;
use craft\services\SystemMessages;
use craft\services\UserPermissions;
use craft\services\Users;
use craft\utilities\ClearCaches;
use craft\web\Application;
use craft\web\twig\variables\CraftVariable;
use Exception;
use Illuminate\Support\Collection;
use yii\base\Event;
use yii\console\ExitCode;
use yii\web\User;

/**
 * @property array $cpNavItem the control panel navigation menu
 * @property Settings $settings
 * @property mixed $settingsResponse the settings page response
 * @method Settings getSettings()
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 2.0
 */
class Plugin extends BasePlugin
{
    public const EDITION_PRO = 'pro';
    public const EDITION_ENTERPRISE = 'enterprise';

    public const EDITION_PRO_STORE_LIMIT = 5;

    public static function config(): array
    {
        return [
            'components' => [
                'carts' => ['class' => Carts::class],
                'catalogPricing' => ['class' => CatalogPricing::class],
                'catalogPricingRules' => ['class' => CatalogPricingRules::class],
                'checkout' => ['class' => Checkout::class],
                'checkouts' => ['class' => Checkouts::class],
                'coupons' => ['class' => Coupons::class],
                'currencies' => ['class' => Currencies::class],
                'customers' => ['class' => Customers::class],
                'discounts' => ['class' => Discounts::class],
                'emails' => ['class' => Emails::class],
                'formulas' => ['class' => Formulas::class],
                'gateways' => ['class' => Gateways::class],
                'inventory' => ['class' => Inventory::class],
                'inventoryLocations' => ['class' => InventoryLocations::class],
                'lineItemStatuses' => ['class' => LineItemStatuses::class],
                'lineItems' => ['class' => LineItems::class],
                'orderAdjustments' => ['class' => OrderAdjustments::class],
                'orderHistories' => ['class' => OrderHistories::class],
                'orderNotices' => ['class' => OrderNotices::class],
                'orderStatuses' => ['class' => OrderStatuses::class],
                'orders' => ['class' => OrdersService::class],
                'paymentCurrencies' => ['class' => PaymentCurrencies::class],
                'paymentMethods' => ['class' => Gateways::class],
                'paymentSources' => ['class' => PaymentSources::class],
                'payments' => ['class' => Payments::class],
                'pdfs' => ['class' => Pdfs::class],
                'plans' => ['class' => Plans::class],
                'productTypes' => ['class' => ProductTypes::class],
                'products' => ['class' => Products::class],
                'purchasables' => ['class' => Purchasables::class],
                'sales' => ['class' => Sales::class],
                'shippingCategories' => ['class' => ShippingCategories::class],
                'shippingMethods' => ['class' => ShippingMethods::class],
                'shippingRuleCategories' => ['class' => ShippingRuleCategories::class],
                'shippingRules' => ['class' => ShippingRules::class],
                'shippingZones' => ['class' => ShippingZones::class],
                'store' => ['class' => Store::class],
                'storeSettings' => ['class' => StoreSettings::class],
                'stores' => ['class' => Stores::class],
                'subscriptions' => ['class' => Subscriptions::class],
                'taxCategories' => ['class' => TaxCategories::class],
                'taxRates' => ['class' => TaxRates::class],
                'taxZones' => ['class' => TaxZones::class],
                'taxes' => ['class' => Taxes::class],
                'transactions' => ['class' => Transactions::class],
                'transfers' => ['class' => Transfers::class],
                'variants' => ['class' => VariantsService::class],
                'vat' => ['class' => Vat::class],
                'webhooks' => ['class' => Webhooks::class],
            ],
        ];
    }

    /**
     * Returns the editions for Craft Commerce
     *
     * @inheritDoc
     */
    public static function editions(): array
    {
        return [
            self::EDITION_PRO,
            self::EDITION_ENTERPRISE,
        ];
    }

    /**
     * @inheritDoc
     */
    public string $schemaVersion = '5.8.0.1';

    /**
     * @inheritdoc
     */
    public bool $hasCpSettings = true;

    /**
     * @inheritdoc
     */
    public bool $hasCpSection = true;

    /**
     * @inheritdoc
     */
    public string $minVersionRequired = '3.4.11';

    /**
     * @inheritdoc
     */
    public CmsEdition $minCmsEdition = CmsEdition::Pro;

    /**
     * @inheritdoc
     */
    public bool $hasReadOnlyCpSettings = true;

    use CommerceServices;
    use Variables;
    use Routes;

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        parent::init();
        $request = Craft::$app->getRequest();

        $this->_addTwigExtensions();
        $this->_registerFieldTypes();
        $this->_registerPermissions();
        $this->_registerCraftEventListeners();
        $this->_registerProjectConfigEventListeners();
        $this->_registerVariables();
        $this->_registerCheckoutEnforcement();
        $this->_registerForeignKeysRestore();
        $this->_registerPoweredByHeader();
        $this->_registerElementTypes();
        $this->_registerGqlInterfaces();
        $this->_registerGqlQueries();
        $this->_registerGqlMutations();
        $this->_registerGqlComponents();
        $this->_registerGqlEagerLoadableFields();
        $this->_registerGqlArgumentHandlers();
        $this->_registerLinkTypes();
        $this->_registerCacheTypes();
        $this->_registerGarbageCollection();

        if ($request->getIsConsoleRequest()) {
            $this->_defineResaveCommand();
        } elseif ($request->getIsCpRequest()) {
            $this->_registerCpRoutes();
            $this->_registerWidgets();
            $this->_registerElementExports();
            $this->_defineFieldLayoutElements();
            $this->_registerRedactorLinkOptions();
            $this->_registerCKEditorLinkOptions();
        } else {
            $this->_registerSiteRoutes();
        }

        Craft::$app->onInit(function() {
            $this->_registerDebugPanels();
        });

        Craft::setAlias('@commerceLib', Craft::getAlias('@craft/commerce/../lib'));
    }

    /**
     * @inheritdoc
     */
    public function beforeInstall(): void
    {
        // Check version before installing
        if (version_compare(Craft::$app->getInfo()->version, '5.1.0', '<')) {
            throw new Exception('Craft Commerce 5 requires Craft CMS 5.1+ in order to run.');
        }

        if (!defined('PHP_VERSION_ID') || PHP_VERSION_ID < 80200) {
            Craft::error('Craft Commerce requires PHP 8.2.0+ in order to run.');
        }
    }

    /**
     * @inheritdoc
     */
    public function getSettingsResponse(): mixed
    {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('commerce/settings/general'));
    }

    /**
     * @inheritdoc
     */
    public function getReadOnlySettingsResponse(): mixed
    {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('commerce/settings/general'));
    }

    /**
     * @inheritdoc
     */
    public function getCpNavItem(): ?array
    {
        $ret = parent::getCpNavItem();
        $userService = Craft::$app->getUser();

        if ($userService->checkPermission('accessPlugin-commerce')) {
            $ret['label'] = Craft::t('commerce', 'Commerce');
        }

        if ($userService->checkPermission('commerce-manageOrders')) {
            $ret['subnav']['orders'] = [
                'label' => Craft::t('commerce', 'Orders'),
                'url' => 'commerce/orders',
            ];
        }

        $hasViewableProductTypes = Plugin::getInstance()->getProductTypes()->getViewableProductTypeIds(true);
        if ($hasViewableProductTypes) {
            $ret['subnav']['products'] = [
                'label' => Craft::t('commerce', 'Products'),
                'url' => 'commerce/products',
            ];
        }

        if (Craft::$app->getUser()->checkPermission('commerce-manageInventoryStockLevels')) {
            $ret['subnav']['inventory'] = [
                'label' => Craft::t('commerce', 'Inventory'),
                'url' => 'commerce/inventory',
            ];
        }

        if (Craft::$app->getUser()->checkPermission('commerce-manageInventoryLocations')) {
            $ret['subnav']['inventory-locations'] = [
                'label' => Craft::t('commerce', 'Inventory Locations'),
                'url' => 'commerce/inventory-locations',
            ];
        }

        $multipleLocations = Plugin::getInstance()->getInventoryLocations()->getAllInventoryLocations()->count() > 1;
        if ($multipleLocations && Craft::$app->getUser()->checkPermission('commerce-manageInventoryTransfers')) {
            $ret['subnav']['inventory-transfers'] = [
                'label' => Craft::t('commerce', 'Inventory Transfers'),
                'url' => 'commerce/inventory/transfers',
            ];
        }

        if (Craft::$app->getUser()->checkPermission('commerce-manageSubscriptions') && Plugin::getInstance()->getPlans()->getAllPlans()) {
            $ret['subnav']['subscriptions'] = [
                'label' => Craft::t('commerce', 'Subscriptions'),
                'url' => 'commerce/subscriptions',
            ];
        }

        if (Craft::$app->getUser()->checkPermission('commerce-manageSubscriptionPlans')) {
            $ret['subnav']['subscription-plans'] = [
                'label' => Craft::t('commerce', 'Subscription Plans'),
                'url' => 'commerce/subscription-plans',
            ];
        }

        if (Craft::$app->getUser()->checkPermission('commerce-manageDonationSettings')) {
            $ret['subnav']['donations'] = [
                'label' => Craft::t('commerce', 'Donations'),
                'url' => 'commerce/donations',
            ];
        }

        if (Craft::$app->getUser()->checkPermission('commerce-manageStoreSettings')) {
            $ret['subnav']['store-management'] = [
                'label' => Craft::t('commerce', 'Store Management'),
                'url' => 'commerce/store-management',
            ];
        }

        if (Craft::$app->getUser()->getIsAdmin()) {
            $ret['subnav']['settings'] = [
                'ariaLabel' => Craft::t('commerce', 'Commerce Settings'),
                'label' => Craft::t('app', 'Settings'),
                'url' => 'commerce/settings/general',
            ];
        }

        return $ret;
    }


    /**
     * @inheritdoc
     */
    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }


    /**
     * Register Commerce’s twig extensions
     */
    private function _addTwigExtensions(): void
    {
        Craft::$app->view->registerTwigExtension(new Extension());
    }

    /**
     * Register Link types
     */
    private function _registerLinkTypes(): void
    {
        if (!class_exists(Link::class)) {
            return;
        }

        Event::on(Link::class, Link::EVENT_REGISTER_LINK_TYPES, function(RegisterComponentTypesEvent $event) {
            $event->types[] = ProductLinkType::class;
        });
    }

    /**
     * Register links to product in the redactor rich text field
     */
    private function _registerRedactorLinkOptions(): void
    {
        if (!class_exists(RedactorField::class)) {
            return;
        }

        Event::on(RedactorField::class, RedactorField::EVENT_REGISTER_LINK_OPTIONS, function(RegisterLinkOptionsEvent $event) {
            // Include a Product link option if there are any product types that have URLs
            $productSources = [];

            $sites = Craft::$app->getSites()->getAllSites();

            foreach ($this->getProductTypes()->getAllProductTypes() as $productType) {
                foreach ($sites as $site) {
                    $productTypeSettings = $productType->getSiteSettings();
                    if (isset($productTypeSettings[$site->id]) && $productTypeSettings[$site->id]->hasUrls) {
                        $productSources[] = 'productType:' . $productType->uid;
                    }
                }
            }

            $productSources = array_unique($productSources);

            if ($productSources) {
                $event->linkOptions[] = [
                    'optionTitle' => Craft::t('commerce', 'Link to a product'),
                    'elementType' => Product::class,
                    'refHandle' => Product::refHandle(),
                    'sources' => $productSources,
                ];

                $event->linkOptions[] = [
                    'optionTitle' => Craft::t('commerce', 'Link to a variant'),
                    'elementType' => Variant::class,
                    'refHandle' => Variant::refHandle(),
                    'sources' => $productSources,
                ];
            }
        });
    }

    /**
     * Register links to product in the ckeditor rich text field
     */
    private function _registerCKEditorLinkOptions(): void
    {
        $ckEditorPlugin = Craft::$app->getPlugins()->getPlugin('ckeditor');
        if (!class_exists(CKEditorField::class) || !$ckEditorPlugin || version_compare($ckEditorPlugin->getVersion(), '3.0', '<')) {
            return;
        }

        Event::on(CKEditorField::class, CKEditorField::EVENT_DEFINE_LINK_OPTIONS, function(DefineLinkOptionsEvent $event) {
            // Include a Product link option if there are any product types that have URLs
            $productSources = [];

            $sites = Craft::$app->getSites()->getAllSites();

            foreach ($this->getProductTypes()->getAllProductTypes() as $productType) {
                foreach ($sites as $site) {
                    $productTypeSettings = $productType->getSiteSettings();
                    if (isset($productTypeSettings[$site->id]) && $productTypeSettings[$site->id]->hasUrls) {
                        $productSources[] = 'productType:' . $productType->uid;
                    }
                }
            }

            $productSources = array_unique($productSources);

            if ($productSources) {
                $event->linkOptions[] = [
                    'label' => Craft::t('commerce', 'Link to a product'),
                    'elementType' => Product::class,
                    'refHandle' => Product::refHandle(),
                    'sources' => $productSources,
                ];

                $event->linkOptions[] = [
                    'label' => Craft::t('commerce', 'Link to a variant'),
                    'elementType' => Variant::class,
                    'refHandle' => Variant::refHandle(),
                    'sources' => $productSources,
                ];
            }
        });
    }

    /**
     * Register Commerce’s permissions
     */
    private function _registerPermissions(): void
    {
        Event::on(UserPermissions::class, UserPermissions::EVENT_REGISTER_PERMISSIONS, function(RegisterUserPermissionsEvent $event) {
            $this->_productPermissions($event->permissions);
            $this->_orderPermissions($event->permissions);
            $this->_subscriptionPermissions($event->permissions);
            $this->_inventoryPermissions($event->permissions);
            $this->_adminPermissions($event->permissions);
        });
    }

    private function _productPermissions(array &$permissions): void
    {
        $productTypes = self::getInstance()->getProductTypes()->getAllProductTypes();

        if (empty($productTypes)) {
            return;
        }

        $pluralType = Product::pluralLowerDisplayName();

        foreach ($productTypes as $productType) {
            $permissions[] = [
                'heading' => Craft::t('commerce', 'Craft Commerce - Product Type - {name}', [
                    'name' => Craft::t('site', $productType->name),
                ]),
                'permissions' => [
                    "commerce-viewProductType:$productType->uid" => [
                        'label' => Craft::t('app', 'View {type}', ['type' => $pluralType]),
                        'info' => Craft::t('app', 'Allows viewing existing {type} and creating drafts for them.', [
                            'type' => $pluralType,
                        ]),
                        'nested' => [
                            "commerce-createProductType:$productType->uid" => [
                                'label' => StringHelper::upperCaseFirst(Craft::t('app', 'Create {type}', ['type' => $pluralType])),
                                'info' => Craft::t('app', 'Allows creating drafts of new {type}.', ['type' => $pluralType]),
                            ],
                            "commerce-saveProductType:$productType->uid" => [
                                'label' => StringHelper::upperCaseFirst(Craft::t('app', 'Save {type}', ['type' => $pluralType])),
                                'info' => Craft::t('app', 'Allows fully saving canonical {type} (directly or by applying drafts).', [
                                    'type' => $pluralType,
                                ]),
                            ],
                            "commerce-deleteProductType:$productType->uid" => [
                                'label' => StringHelper::upperCaseFirst(Craft::t('app', 'Delete {type}', ['type' => $pluralType])),
                                'info' => Craft::t('app', 'Allows deleting {type} for all sites.', [
                                    'type' => $pluralType,
                                ]),
                            ],
                            "commerce-viewPeerProductDrafts:$productType->uid" => [
                                'label' => StringHelper::upperCaseFirst(Craft::t('app', 'View other users’ {type}', [
                                    'type' => Craft::t('app', 'drafts'),
                                ])),
                                'nested' => [
                                    "commerce-savePeerProductDrafts:$productType->uid" => [
                                        'label' => StringHelper::upperCaseFirst(Craft::t('app', 'Save other users’ {type}', [
                                            'type' => Craft::t('app', 'drafts'),
                                        ])),
                                    ],
                                    "commerce-deletePeerProductDrafts:$productType->uid" => [
                                        'label' => Craft::t('app', 'Delete other users’ {type}', [
                                            'type' => Craft::t('app', 'drafts'),
                                        ]),
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ];
        }
    }

    private function _orderPermissions(array &$permissions): void
    {
        $permissions[] = [
            'heading' => Craft::t('commerce', 'Craft Commerce - Orders'),
            'permissions' => [
                'commerce-manageOrders' => [
                    'label' => Craft::t('commerce', 'Manage orders'), 'nested' => [
                        'commerce-editOrders' => [
                            'label' => Craft::t('commerce', 'Edit orders'),
                        ],
                        'commerce-deleteOrders' => [
                            'label' => Craft::t('commerce', 'Delete orders'),
                        ],
                        'commerce-capturePayment' => [
                            'label' => Craft::t('commerce', 'Capture payment'),
                        ],
                        'commerce-refundPayment' => [
                            'label' => Craft::t('commerce', 'Refund payment'),
                        ],

                    ],
                ],
            ],
        ];
    }

    private function _subscriptionPermissions(array &$permissions): void
    {
        $permissions[] = [
            'heading' => Craft::t('commerce', 'Craft Commerce - Subscriptions'),
            'permissions' => [
                'commerce-manageSubscriptions' => ['label' => Craft::t('commerce', 'Manage subscriptions')],
                'commerce-manageSubscriptionPlans' => ['label' => Craft::t('commerce', 'Manage subscription plans')],
            ],
        ];
    }

    private function _inventoryPermissions(array &$permissions): void
    {
        $permissions[] = [
            'heading' => Craft::t('commerce', 'Craft Commerce - Inventory'),
            'permissions' => [
                'commerce-manageInventoryStockLevels' => ['label' => Craft::t('commerce', 'Manage inventory stock levels')],
                'commerce-manageInventoryLocations' => ['label' => Craft::t('commerce', 'Manage inventory locations')],
                'commerce-manageInventoryTransfers' => ['label' => Craft::t('commerce', 'Manage inventory transfers')],
            ],
        ];
    }

    private function _adminPermissions(array &$permissions): void
    {
        $permissions[] = [
            'heading' => Craft::t('commerce', 'Craft Commerce - Administration'),
            'permissions' => [
                'commerce-manageStoreSettings' => ['label' => Craft::t('commerce', 'Manage store settings'),
                    'nested' => [
                        'commerce-manageGeneralStoreSettings' => ['label' => Craft::t('commerce', 'Manage general store settings')],
                        'commerce-managePaymentCurrencies' => ['label' => Craft::t('commerce', 'Manage payment currencies')],
                        'commerce-manageShipping' => ['label' => Craft::t('commerce', 'Manage shipping')],
                        'commerce-manageTaxes' => ['label' => Craft::t('commerce', 'Manage taxes')],
                        'commerce-managePromotions' => [
                            'label' => Craft::t('commerce', 'Manage promotions'),
                            'nested' => [
                                'commerce-editSales' => ['label' => Craft::t('commerce', 'Edit sales')],
                                'commerce-createSales' => ['label' => Craft::t('commerce', 'Create sales')],
                                'commerce-deleteSales' => ['label' => Craft::t('commerce', 'Delete sales')],
                                'commerce-editCatalogPricingRules' => ['label' => Craft::t('commerce', 'Edit catalog pricing rules')],
                                'commerce-createCatalogPricingRules' => ['label' => Craft::t('commerce', 'Create catalog pricing rules')],
                                'commerce-deleteCatalogPricingRules' => ['label' => Craft::t('commerce', 'Delete catalog pricing rules')],
                                'commerce-editDiscounts' => ['label' => Craft::t('commerce', 'Edit discounts')],
                                'commerce-createDiscounts' => ['label' => Craft::t('commerce', 'Create discounts')],
                                'commerce-deleteDiscounts' => ['label' => Craft::t('commerce', 'Delete discounts')],
                            ],
                        ],
                    ],
                ],
                'commerce-manageDonationSettings' => ['label' => Craft::t('commerce', 'Manage donation settings')],
            ],
        ];
    }

    /**
     * Register Commerce’s project config event listeners
     */
    private function _registerProjectConfigEventListeners(): void
    {
        $projectConfigService = Craft::$app->getProjectConfig();

        $gatewayService = $this->getGateways();
        $projectConfigService->onAdd(Gateways::CONFIG_GATEWAY_KEY . '.{uid}', [$gatewayService, 'handleChangedGateway'])
            ->onUpdate(Gateways::CONFIG_GATEWAY_KEY . '.{uid}', [$gatewayService, 'handleChangedGateway'])
            ->onRemove(Gateways::CONFIG_GATEWAY_KEY . '.{uid}', [$gatewayService, 'handleArchivedGateway']);

        $productTypeService = $this->getProductTypes();
        $projectConfigService->onAdd(ProductTypes::CONFIG_PRODUCTTYPES_KEY . '.{uid}', [$productTypeService, 'handleChangedProductType'])
            ->onUpdate(ProductTypes::CONFIG_PRODUCTTYPES_KEY . '.{uid}', [$productTypeService, 'handleChangedProductType'])
            ->onRemove(ProductTypes::CONFIG_PRODUCTTYPES_KEY . '.{uid}', [$productTypeService, 'handleDeletedProductType']);

        Event::on(Sites::class, Sites::EVENT_AFTER_DELETE_SITE, function(DeleteSiteEvent $event) use ($productTypeService) {
            if (!Craft::$app->getProjectConfig()->getIsApplyingExternalChanges()) {
                $productTypeService->pruneDeletedSite($event);
            }
        });

        $ordersService = $this->getOrders();
        $projectConfigService->onAdd(OrdersService::CONFIG_FIELDLAYOUT_KEY, [$ordersService, 'handleChangedFieldLayout'])
            ->onUpdate(OrdersService::CONFIG_FIELDLAYOUT_KEY, [$ordersService, 'handleChangedFieldLayout'])
            ->onRemove(OrdersService::CONFIG_FIELDLAYOUT_KEY, [$ordersService, 'handleDeletedFieldLayout']);

        $transfersService = $this->getTransfers();
        $projectConfigService->onAdd(TransfersService::CONFIG_FIELDLAYOUT_KEY, [$transfersService, 'handleChangedFieldLayout'])
            ->onUpdate(TransfersService::CONFIG_FIELDLAYOUT_KEY, [$transfersService, 'handleChangedFieldLayout'])
            ->onRemove(TransfersService::CONFIG_FIELDLAYOUT_KEY, [$transfersService, 'handleDeletedFieldLayout']);

        $subscriptionsService = $this->getSubscriptions();
        $projectConfigService->onAdd(Subscriptions::CONFIG_FIELDLAYOUT_KEY, [$subscriptionsService, 'handleChangedFieldLayout'])
            ->onUpdate(Subscriptions::CONFIG_FIELDLAYOUT_KEY, [$subscriptionsService, 'handleChangedFieldLayout'])
            ->onRemove(Subscriptions::CONFIG_FIELDLAYOUT_KEY, [$subscriptionsService, 'handleDeletedFieldLayout']);

        $orderStatusService = $this->getOrderStatuses();
        $projectConfigService->onAdd(OrderStatuses::CONFIG_STATUSES_KEY . '.{uid}', [$orderStatusService, 'handleChangedOrderStatus'])
            ->onUpdate(OrderStatuses::CONFIG_STATUSES_KEY . '.{uid}', [$orderStatusService, 'handleChangedOrderStatus'])
            ->onRemove(OrderStatuses::CONFIG_STATUSES_KEY . '.{uid}', [$orderStatusService, 'handleDeletedOrderStatus']);

        Event::on(Emails::class, Emails::EVENT_AFTER_DELETE_EMAIL, function(EmailEvent $event) use ($orderStatusService) {
            if (!Craft::$app->getProjectConfig()->getIsApplyingExternalChanges()) {
                $orderStatusService->pruneDeletedEmail($event);
            }
        });

        $lineItemStatusService = $this->getLineItemStatuses();
        $projectConfigService->onAdd(LineItemStatuses::CONFIG_STATUSES_KEY . '.{uid}', [$lineItemStatusService, 'handleChangedLineItemStatus'])
            ->onUpdate(LineItemStatuses::CONFIG_STATUSES_KEY . '.{uid}', [$lineItemStatusService, 'handleChangedLineItemStatus'])
            ->onRemove(LineItemStatuses::CONFIG_STATUSES_KEY . '.{uid}', [$lineItemStatusService, 'handleArchivedLineItemStatus']);

        $emailService = $this->getEmails();
        $projectConfigService->onAdd(Emails::CONFIG_EMAILS_KEY . '.{uid}', [$emailService, 'handleChangedEmail'])
            ->onUpdate(Emails::CONFIG_EMAILS_KEY . '.{uid}', [$emailService, 'handleChangedEmail'])
            ->onRemove(Emails::CONFIG_EMAILS_KEY . '.{uid}', [$emailService, 'handleDeletedEmail']);

        $storesService = $this->getStores();
        $projectConfigService->onAdd(Stores::CONFIG_STORES_KEY . '.{uid}', [$storesService, 'handleChangedStore'])
            ->onUpdate(Stores::CONFIG_STORES_KEY . '.{uid}', [$storesService, 'handleChangedStore'])
            ->onRemove(Stores::CONFIG_STORES_KEY . '.{uid}', [$storesService, 'handleDeletedStore']);

        $projectConfigService->onAdd(Stores::CONFIG_SITESTORES_KEY . '.{uid}', [$storesService, 'handleChangedSiteStore'])
            ->onUpdate(Stores::CONFIG_SITESTORES_KEY . '.{uid}', [$storesService, 'handleChangedSiteStore'])
            ->onRemove(Stores::CONFIG_SITESTORES_KEY . '.{uid}', [$storesService, 'handleDeletedSiteStore']);

        $checkoutsService = $this->getCheckouts();
        $projectConfigService->onAdd(Checkouts::CONFIG_CHECKOUTS_KEY . '.{uid}', [$checkoutsService, 'handleChangedCheckout'])
            ->onUpdate(Checkouts::CONFIG_CHECKOUTS_KEY . '.{uid}', [$checkoutsService, 'handleChangedCheckout'])
            ->onRemove(Checkouts::CONFIG_CHECKOUTS_KEY . '.{uid}', [$checkoutsService, 'handleDeletedCheckout']);

        $pdfService = $this->getPdfs();
        $projectConfigService->onAdd(Pdfs::CONFIG_PDFS_KEY . '.{uid}', [$pdfService, 'handleChangedPdf'])
            ->onUpdate(Pdfs::CONFIG_PDFS_KEY . '.{uid}', [$pdfService, 'handleChangedPdf'])
            ->onRemove(Pdfs::CONFIG_PDFS_KEY . '.{uid}', [$pdfService, 'handleDeletedPdf']);

        Event::on(ProjectConfig::class, ProjectConfig::EVENT_REBUILD, static function(RebuildConfigEvent $event) {
            $event->config['commerce'] = ProjectConfigData::rebuildProjectConfig();
        });
    }

    /**
     * Register general event listeners
     */
    private function _registerCraftEventListeners(): void
    {
        // Guard against the case where the Plugin class is loaded during Craft installation due to a project config existing but commerce is not installed.
        // Also fixed in core but this is an extra guard: https://github.com/craftcms/cms/commit/369807d9b8da0ff0968e292591eee5f8924b57cc
        if (!$this->isInstalled) {
            return;
        }

        if (!Craft::$app->getRequest()->isConsoleRequest) {
            Event::on(User::class, User::EVENT_AFTER_LOGIN, [$this->getCustomers(), 'loginHandler']);
            Event::on(User::class, User::EVENT_AFTER_LOGOUT, [$this->getCarts(), 'forgetCart']);

            Event::on(UserElement::class, UserElement::EVENT_AFTER_SAVE, [$this->getCarts(), 'afterSaveUserHandler']);
        }

        Event::on(Sites::class, Sites::EVENT_AFTER_SAVE_SITE, [$this->getProductTypes(), 'afterSaveSiteHandler']);
        Event::on(Sites::class, Sites::EVENT_AFTER_SAVE_SITE, [$this->getProducts(), 'afterSaveSiteHandler']);
        Event::on(Sites::class, Sites::EVENT_AFTER_SAVE_SITE, [$this->getStores(), 'afterSaveCraftSiteHandler']);
        Event::on(Sites::class, Sites::EVENT_AFTER_DELETE_SITE, [$this->getStores(), 'afterDeleteCraftSiteHandler']);

        Event::on(UserElement::class, UserElement::EVENT_DEFINE_DELETION_BLOCKERS, [$this->getOrders(), 'beforeDeleteUserHandler']);
        Event::on(UserElement::class, UserElement::EVENT_DEFINE_DELETION_BLOCKERS, [$this->getSubscriptions(), 'beforeDeleteUserHandler']);
        Event::on(Address::class, Address::EVENT_AFTER_SAVE, [$this->getOrders(), 'afterSaveAddressHandler']);

        Event::on(
            UserElement::class,
            UserElement::EVENT_DEFINE_BEHAVIORS,
            function(DefineBehaviorsEvent $event) {
                $event->behaviors['commerce:customer'] = CustomerBehavior::class;
            }
        );

        Event::on(UserQuery::class, UserQuery::EVENT_AFTER_POPULATE_ELEMENTS, function(PopulateElementsEvent $event) {
            $users = $event->elements;
            $customerIds = ArrayHelper::getColumn($users, 'id');

            if (empty($customerIds)) {
                return;
            }

            $customers = (new Query())
                ->select(['customerId', 'primaryBillingAddressId', 'primaryShippingAddressId'])
                ->from([Table::CUSTOMERS])
                ->where(['customerId' => $customerIds])
                ->all();

            if (empty($customers)) {
                return;
            }

            foreach ($customers as $customer) {
                /** @var User|CustomerBehavior|null $user */
                $user = ArrayHelper::firstWhere($users, 'id', $customer['customerId']);
                if (!$user) {
                    continue;
                }

                $user->setPrimaryBillingAddressId($customer['primaryBillingAddressId']);
                $user->setPrimaryShippingAddressId($customer['primaryShippingAddressId']);
            }
        });

        // Add Commerce info to user edit screen
        Event::on(UsersController::class, UsersController::EVENT_DEFINE_EDIT_SCREENS, function(DefineEditUserScreensEvent $event) {
            // Add Commerce screen to user edit screen if the user has permission to access Commerce
            if (Craft::$app->getUser()->checkPermission('accessPlugin-commerce')) {
                $event->screens[CommerceUsersController::SCREEN_COMMERCE] = ['label' => Craft::t('commerce', 'Commerce')];
            }
        });

        // Don't attach behavior if Craft is in the middle of an update
        if (!Craft::$app->getUpdates()->getIsCraftUpdatePending()) {
            // Site models are instantiated early meaning we have to manually attach the behavior alongside using the event
            $sites = Craft::$app->getSites()->getAllSites(true);
            foreach ($sites as $site) {
                $site->attachBehavior('commerce:store', StoreBehavior::class);
            }
            Event::on(Site::class, Site::EVENT_DEFINE_BEHAVIORS, function(DefineBehaviorsEvent $event) {
                $event->behaviors['commerce:store'] = StoreBehavior::class;
            });
        }

        Event::on(UserElement::class, UserElement::EVENT_AFTER_SAVE, [$this->getCatalogPricingRules(), 'afterSaveUserHandler']);
        Event::on(Users::class, Users::EVENT_AFTER_ASSIGN_USER_TO_GROUPS, [$this->getCatalogPricingRules(), 'afterSaveUserHandler']);

        Event::on(Address::class, Address::EVENT_DEFINE_BEHAVIORS, function(DefineBehaviorsEvent $event) {
            /** @var Address $address */
            $address = $event->sender;

            if ($address->ownerId) {
                $owner = $address->getOwner();
                if ($owner instanceof UserElement) {
                    $event->behaviors['commerce:address'] = CustomerAddressBehavior::class;
                }
            }
        });

        Event::on(Purchasable::class, Elements::EVENT_BEFORE_RESTORE_ELEMENT, [$this->getPurchasables(), 'beforeRestorePurchasableHandler']);

        // Register system message for PDF download emails
        Event::on(
            SystemMessages::class,
            SystemMessages::EVENT_REGISTER_MESSAGES,
            function(RegisterEmailMessagesEvent $event) {
                $event->messages = array_merge($event->messages, [
                    [
                        'key' => 'commerce_pdf_download',
                        'heading' => Craft::t('commerce', 'Order PDF Download Link'),
                        'subject' => Craft::t('commerce', 'Your Order PDF Download Link'),
                        'body' => $this->_getDefaultPdfDownloadMessage(),
                    ],
                    [
                        'key' => 'commerce_cart_recovery',
                        'heading' => Craft::t('commerce', 'Cart Recovery Link'),
                        'subject' => Craft::t('commerce', 'Your Cart Recovery Link'),
                        'body' => $this->_getDefaultCartRecoveryMessage(),
                    ],
                ]);
            }
        );

        Event::on(Elements::class, Elements::EVENT_AUTHORIZE_VIEW, [$this->getStoreSettings(), 'authorizeStoreLocationView']);
        Event::on(Elements::class, Elements::EVENT_AUTHORIZE_SAVE, [$this->getStoreSettings(), 'authorizeStoreLocationEdit']);
        Event::on(Elements::class, Elements::EVENT_AUTHORIZE_CREATE_DRAFTS, [$this->getStoreSettings(), 'authorizeStoreLocationEdit']);

        Event::on(Elements::class, Elements::EVENT_AUTHORIZE_VIEW, [$this->getInventoryLocations(), 'authorizeInventoryLocationAddress']);
        Event::on(Elements::class, Elements::EVENT_AUTHORIZE_SAVE, [$this->getInventoryLocations(), 'authorizeInventoryLocationAddress']);
        Event::on(Elements::class, Elements::EVENT_AUTHORIZE_CREATE_DRAFTS, [$this->getInventoryLocations(), 'authorizeInventoryLocationAddress']);
    }

    /**
     * Register Commerce’s fields
     */
    private function _registerFieldTypes(): void
    {
        Event::on(Fields::class, Fields::EVENT_REGISTER_FIELD_TYPES, static function(RegisterComponentTypesEvent $event) {
            $event->types[] = ProductsField::class;
            $event->types[] = VariantsField::class;
        });
    }

    /**
     * Register Commerce’s widgets.
     */
    private function _registerWidgets(): void
    {
        Event::on(Dashboard::class, Dashboard::EVENT_REGISTER_WIDGET_TYPES, static function(RegisterComponentTypesEvent $event) {
            $event->types[] = AverageOrderTotal::class;
            $event->types[] = NewCustomers::class;
            $event->types[] = Orders::class;
            $event->types[] = RepeatCustomers::class;
            $event->types[] = TotalOrders::class;
            $event->types[] = TotalOrdersByCountry::class;
            $event->types[] = TopCustomers::class;
            $event->types[] = TopProducts::class;
            $event->types[] = TopProductTypes::class;
            $event->types[] = TopPurchasables::class;
            $event->types[] = TotalRevenue::class;
        });
    }

    /**
     * Register Commerce’s template variable.
     */
    private function _registerVariables(): void
    {
        Event::on(CraftVariable::class, CraftVariable::EVENT_INIT, static function(Event $event) {
            /** @var CraftVariable $variable */
            $variable = $event->sender;
            $variable->attachBehavior('commerce', CraftVariableBehavior::class);
        });
    }

    /**
     * Applies a checkout’s rules when a payment is made through it. The checkout page records which checkout a cart is
     * being paid through in the session, so payments made some other way aren’t affected.
     */
    private function _registerCheckoutEnforcement(): void
    {
        Event::on(Payments::class, Payments::EVENT_BEFORE_PROCESS_PAYMENT, function(ProcessPaymentEvent $event) {
            $request = Craft::$app->getRequest();

            if ($request->getIsConsoleRequest() || !$request->getIsSiteRequest()) {
                return;
            }

            $order = $event->order;
            $uid = Craft::$app->getSession()->get('commerce:checkout:' . $order->number);
            $checkout = $uid ? $this->getCheckouts()->getCheckoutByUid($uid) : null;

            if (!$checkout) {
                return;
            }

            if ($reason = $checkout->getBlockedReason($order)) {
                throw new PaymentException($reason);
            }

            $gateway = $order->getGateway();
            if ($gateway && !$checkout->allowsGateway($gateway)) {
                throw new PaymentException(Craft::t('commerce', 'That payment method isn’t available.'));
            }

            if ($order->isPaymentAmountPartial()) {
                $balance = $order->getOutstandingBalance();
                $allowed = $checkout->allowsPartialPayment($order->getStore()) && collect($checkout->partialPaymentPercentages)
                    ->contains(fn(int $percentage) => abs(round($balance * $percentage / 100, 2) - $order->getPaymentAmount()) < 0.01);

                if (!$allowed) {
                    throw new PaymentException(Craft::t('commerce', 'That payment amount isn’t available.'));
                }
            }
        });
    }

    /**
     * Register for FK restore plugin
     */
    private function _registerForeignKeysRestore(): void
    {
        if (!class_exists(RestoreController::class)) {
            return;
        }

        Event::on(RestoreController::class, RestoreController::EVENT_AFTER_RESTORE_FKS, static function() {
            // Add default FKs
            (new Install())->addForeignKeys();
        });
    }

    /**
     * Register the powered-by header
     */
    private function _registerPoweredByHeader(): void
    {
        if (!Craft::$app->request->isConsoleRequest) {
            $headers = Craft::$app->getResponse()->getHeaders();
            // Send the X-Powered-By header?
            if (Craft::$app->getConfig()->getGeneral()->sendPoweredByHeader) {
                $original = $headers->get('X-Powered-By');
                $headers->set('X-Powered-By', $original . ($original ? ',' : '') . 'Craft Commerce');
            } else {
                // In case PHP is already setting one
                header_remove('X-Powered-By');
            }
        }
    }

    /**
     * Register the element types supplied by Craft Commerce
     */
    private function _registerElementTypes(): void
    {
        Event::on(Elements::class, Elements::EVENT_REGISTER_ELEMENT_TYPES, static function(RegisterComponentTypesEvent $e) {
            $e->types[] = Variant::class;
            $e->types[] = Product::class;
            $e->types[] = Order::class;
            $e->types[] = Subscription::class;
            $e->types[] = Donation::class;
            $e->types[] = Transfer::class;
        });
    }

    /**
     * Register the Gql interfaces
     */
    private function _registerGqlInterfaces(): void
    {
        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_TYPES, static function(RegisterGqlTypesEvent $event) {
            // Add my GraphQL types
            $types = $event->types;
            $types[] = GqlProductInterface::class;
            $types[] = GqlVariantInterface::class;
            $types[] = GqlOrderInterface::class;
            $types[] = GqlDonationInterface::class;
            $types[] = GqlTransferInterface::class;
            $event->types = $types;
        });
    }

    /**
     * Register the Gql queries
     */
    private function _registerGqlQueries(): void
    {
        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_QUERIES, static function(RegisterGqlQueriesEvent $event) {
            // Add my GraphQL queries
            $event->queries = array_merge(
                $event->queries,
                GqlProductQueries::getQueries(),
                GqlVariantQueries::getQueries(),
                GqlOrderQueries::getQueries(),
                GqlDonationQueries::getQueries(),
                GqlTransferQueries::getQueries(),
                GqlSettingsQueries::getQueries(),
                GqlCartQueries::getQueries(),
            );
        });

        // Carts are per customer, but Craft’s result cache only varies by the user’s permissions
        $cachingEnabled = null;
        Event::on(Gql::class, Gql::EVENT_BEFORE_EXECUTE_GQL_QUERY, static function(ExecuteGqlQueryEvent $event) use (&$cachingEnabled) {
            if (preg_match('/\b(cart|currentCart)\b/', $event->query)) {
                $generalConfig = Craft::$app->getConfig()->getGeneral();
                $cachingEnabled = $generalConfig->enableGraphqlCaching;
                $generalConfig->enableGraphqlCaching = false;
            }
        });
        Event::on(Gql::class, Gql::EVENT_AFTER_EXECUTE_GQL_QUERY, static function() use (&$cachingEnabled) {
            if ($cachingEnabled !== null) {
                Craft::$app->getConfig()->getGeneral()->enableGraphqlCaching = $cachingEnabled;
                $cachingEnabled = null;
            }
        });
    }

    /**
     * Register the Gql mutations
     */
    private function _registerGqlMutations(): void
    {
        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_MUTATIONS, static function(RegisterGqlMutationsEvent $event) {
            $event->mutations = array_merge(
                $event->mutations,
                GqlProductMutations::getMutations(),
                GqlOrderMutations::getMutations(),
                GqlDonationMutations::getMutations(),
                GqlTransferMutations::getMutations(),
                GqlCartMutations::getMutations(),
            );
        });
    }

    /**
     * Register the Gql permissions
     */
    private function _registerGqlComponents(): void
    {
        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_SCHEMA_COMPONENTS, static function(RegisterGqlSchemaComponentsEvent $event) {
            $queryComponents = [];
            $mutationComponents = [];

            $productTypes = Plugin::getInstance()->getProductTypes()->getAllProductTypes();

            if (!empty($productTypes)) {
                $label = Craft::t('commerce', 'Products');
                $productPermissions = [
                    'settings.producttypes:read' => [
                        'label' => Craft::t('commerce', 'Query for product types'),
                        'authenticated' => fn(UserElement $user) => $user->can('accessCp'),
                        'info' => Craft::t('commerce', 'Adds “{plural}” and “{singular}” queries, and a “{field}” field to products.', [
                            'plural' => 'productTypes',
                            'singular' => 'productType',
                            'field' => 'productType',
                        ]),
                    ],
                ];

                $productMutations = [];

                foreach ($productTypes as $productType) {
                    $suffix = 'productTypes.' . $productType->uid;
                    $name = Craft::t('site', $productType->name);
                    $productPermissions[$suffix . ':read'] = [
                        'label' => Craft::t('commerce', 'View product type - {productType}', ['productType' => $name]),
                        // Customers can read live products; anything else needs permission to view the product type
                        'authenticated' => true,
                    ];
                    $productMutations[$suffix . ':edit'] = [
                        'label' => Craft::t('commerce', 'Edit products in the “{productType}” product type', ['productType' => $name]),
                        'authenticated' => fn(UserElement $user) => (
                            $user->can("commerce-createProductType:$productType->uid") ||
                            $user->can("commerce-saveProductType:$productType->uid") ||
                            $user->can("commerce-deleteProductType:$productType->uid")
                        ),
                        'nested' => [
                            $suffix . ':create' => [
                                'label' => Craft::t('commerce', 'Create products in the “{productType}” product type', ['productType' => $name]),
                                'authenticated' => fn(UserElement $user) => $user->can("commerce-createProductType:$productType->uid"),
                            ],
                            $suffix . ':save' => [
                                'label' => Craft::t('commerce', 'Save products and variants in the “{productType}” product type', ['productType' => $name]),
                                'authenticated' => fn(UserElement $user) => $user->can("commerce-saveProductType:$productType->uid"),
                            ],
                            $suffix . ':delete' => [
                                'label' => Craft::t('commerce', 'Delete products in the “{productType}” product type', ['productType' => $name]),
                                'authenticated' => fn(UserElement $user) => $user->can("commerce-deleteProductType:$productType->uid"),
                            ],
                        ],
                    ];
                }

                $queryComponents[$label] = $productPermissions;
                $mutationComponents[$label] = $productMutations;
            }

            $queryComponents[Craft::t('commerce', 'Stores')] = [
                'settings.stores:read' => [
                    'label' => Craft::t('commerce', 'Query for stores'),
                    'authenticated' => true,
                    'info' => Craft::t('commerce', 'Adds “{plural}” and “{singular}” queries.', [
                        'plural' => 'stores',
                        'singular' => 'store',
                    ]),
                ],
            ];

            $orderComponents = [];
            $orderMutations = [];
            foreach (Plugin::getInstance()->getStores()->getAllStores() as $store) {
                $storeName = $store->getName();
                $orderComponents["orders.$store->uid:read"] = [
                    'label' => Craft::t('commerce', 'Query for orders in the “{store}” store', ['store' => $storeName]),
                    // Customers can query their own orders; see the order resolver
                    'authenticated' => true,
                ];
                $orderMutations["orders.$store->uid:edit"] = [
                    'label' => Craft::t('commerce', 'Edit orders in the “{store}” store', ['store' => $storeName]),
                    'authenticated' => fn(UserElement $user) => $user->can('commerce-editOrders') || $user->can('commerce-deleteOrders'),
                    'nested' => [
                        "orders.$store->uid:create" => [
                            'label' => Craft::t('commerce', 'Create orders in the “{store}” store', ['store' => $storeName]),
                            'authenticated' => fn(UserElement $user) => $user->can('commerce-editOrders'),
                        ],
                        "orders.$store->uid:save" => [
                            'label' => Craft::t('commerce', 'Save orders in the “{store}” store', ['store' => $storeName]),
                            'authenticated' => fn(UserElement $user) => $user->can('commerce-editOrders'),
                        ],
                        "orders.$store->uid:delete" => [
                            'label' => Craft::t('commerce', 'Delete orders in the “{store}” store', ['store' => $storeName]),
                            'authenticated' => fn(UserElement $user) => $user->can('commerce-deleteOrders'),
                        ],
                    ],
                ];
            }
            $mutationComponents[Craft::t('commerce', 'Orders')] = $orderMutations;

            // The storefront’s cart API, meant for the public schema. Every signed-in customer can use their own carts.
            $cartComponents = [];
            $cartMutations = [];
            foreach (Plugin::getInstance()->getStores()->getAllStores() as $store) {
                $storeName = $store->getName();
                $cartComponents["carts.$store->uid:read"] = [
                    'label' => Craft::t('commerce', 'Query for carts in the “{store}” store', ['store' => $storeName]),
                    'authenticated' => true,
                    'info' => Craft::t('commerce', 'Guest carts can be used by anyone with their number. Carts that belong to a customer with an account can only be used by that customer.'),
                ];
                $cartMutations["carts.$store->uid:save"] = [
                    'label' => Craft::t('commerce', 'Edit carts in the “{store}” store', ['store' => $storeName]),
                    'authenticated' => true,
                ];
            }
            $queryComponents[Craft::t('commerce', 'Carts')] = $cartComponents;
            $mutationComponents[Craft::t('commerce', 'Carts')] = $cartMutations;

            $queryComponents[Craft::t('commerce', 'Orders')] = $orderComponents + [
                'settings.orderstatuses:read' => [
                    'label' => Craft::t('commerce', 'Query for order statuses'),
                    'authenticated' => true,
                    'info' => Craft::t('commerce', 'Adds “{plural}” and “{singular}” queries.', [
                        'plural' => 'orderStatuses',
                        'singular' => 'orderStatus',
                    ]),
                ],
            ];

            $label = Craft::t('commerce', 'Donations');
            $queryComponents[$label] = [
                'donations.all:read' => [
                    'label' => Craft::t('commerce', 'Query for the donation'),
                    'authenticated' => true,
                ],
            ];
            $mutationComponents[$label] = [
                'donations.all:save' => [
                    'label' => Craft::t('commerce', 'Save the donation'),
                    'authenticated' => fn(UserElement $user) => $user->can('commerce-manageDonationSettings'),
                ],
            ];

            $label = Craft::t('commerce', 'Inventory Transfers');
            $canManageTransfers = fn(UserElement $user) => $user->can('commerce-manageInventoryTransfers');
            $queryComponents[$label] = [
                'transfers.all:read' => [
                    'label' => Craft::t('commerce', 'Query for inventory transfers'),
                    'authenticated' => $canManageTransfers,
                ],
            ];
            $mutationComponents[$label] = [
                'transfers.all:edit' => [
                    'label' => Craft::t('commerce', 'Edit inventory transfers'),
                    'authenticated' => $canManageTransfers,
                    'nested' => [
                        'transfers.all:create' => [
                            'label' => Craft::t('commerce', 'Create inventory transfers'),
                            'authenticated' => $canManageTransfers,
                        ],
                        'transfers.all:save' => [
                            'label' => Craft::t('commerce', 'Save inventory transfers'),
                            'authenticated' => $canManageTransfers,
                        ],
                        'transfers.all:delete' => [
                            'label' => Craft::t('commerce', 'Delete inventory transfers'),
                            'authenticated' => $canManageTransfers,
                        ],
                    ],
                ],
            ];

            $event->queries = array_merge($event->queries, $queryComponents);
            $event->mutations = array_merge($event->mutations, $mutationComponents);
        });
    }

    private function _registerGqlEagerLoadableFields(): void
    {
        Event::on(ElementQueryConditionBuilder::class, ElementQueryConditionBuilder::EVENT_REGISTER_GQL_EAGERLOADABLE_FIELDS, function(RegisterGqlEagerLoadableFields $event) {
            $event->fieldList['variants'] = [ProductsField::class];
            $event->fieldList['product'] = [VariantsField::class];
        });
    }

    /**
     * Register the Gql argument handlers
     *
     * @since 5.6.0
     */
    private function _registerGqlArgumentHandlers(): void
    {
        Event::on(ArgumentManager::class, ArgumentManager::EVENT_DEFINE_GQL_ARGUMENT_HANDLERS, static function(RegisterGqlArgumentHandlersEvent $event) {
            $event->handlers['hasProduct'] = HasProduct::class;
            $event->handlers['hasVariant'] = HasVariant::class;
            $event->handlers['relatedToProducts'] = RelatedProducts::class;
            $event->handlers['relatedToVariants'] = RelatedVariants::class;
        });

        // Add relatedToProducts and relatedToVariants arguments to element queries
        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_QUERIES, static function(RegisterGqlQueriesEvent $event) {
            $relatedToProductsArg = [
                'name' => 'relatedToProducts',
                'type' => \GraphQL\Type\Definition\Type::listOf(ProductRelation::getType()),
                'description' => 'Narrows the query results to elements that relate to a product list defined with this argument.',
            ];
            $relatedToVariantsArg = [
                'name' => 'relatedToVariants',
                'type' => \GraphQL\Type\Definition\Type::listOf(VariantRelation::getType()),
                'description' => 'Narrows the query results to elements that relate to a variant list defined with this argument.',
            ];

            // Add the arguments to all relevant queries
            foreach ($event->queries as $queryName => &$queryConfig) {
                if (isset($queryConfig['args']) && is_array($queryConfig['args'])) {
                    $queryConfig['args']['relatedToProducts'] = $relatedToProductsArg;
                    $queryConfig['args']['relatedToVariants'] = $relatedToVariantsArg;
                }
            }
        });
    }

    /**
     * Register the cache types
     */
    private function _registerCacheTypes(): void
    {
        // create the directory if it doesn't exist

        $path = Craft::$app->getPath()->getRuntimePath() . DIRECTORY_SEPARATOR . 'commerce-order-exports';

        try {
            FileHelper::createDirectory($path);
        } catch (\Exception $e) {
            Craft::$app->getErrorHandler()->logException($e);
        }

        Event::on(ClearCaches::class, ClearCaches::EVENT_REGISTER_CACHE_OPTIONS, static function(RegisterCacheOptionsEvent $e) use ($path) {
            try {
                FileHelper::createDirectory($path);
            } catch (\Exception $e) {
                Craft::$app->getErrorHandler()->logException($e);
            }

            $e->options[] = [
                'key' => 'commerce-order-exports',
                'label' => Craft::t('commerce', 'Commerce order exports'),
                'action' => static function() use ($path) {
                    if (file_exists($path)) {
                        FileHelper::clearDirectory($path);
                    }
                },
            ];
        });
    }

    /**
     * Register the things that need to be garbage collected
     *
     * @since 2.2
     */
    private function _registerGarbageCollection(): void
    {
        Event::on(Gc::class, Gc::EVENT_RUN, function(Event $event) {
            // Deletes carts that meet the purge settings
            if (Craft::$app instanceof ConsoleApplication) {
                Console::stdout('    > purging inactive carts ... ');
            }
            Plugin::getInstance()->getCarts()->purgeIncompleteCarts();
            if (Craft::$app instanceof ConsoleApplication) {
                Console::stdout("done\n", Console::FG_GREEN);
            }

            // Delete orphaned variants
            Db::delete(Table::VARIANTS, ['primaryOwnerId' => null]);

            // Delete partial elements
            /** @var Gc $gc */
            $gc = $event->sender;
            $gc->deletePartialElements(Donation::class, Table::DONATIONS, 'id');
            $gc->deletePartialElements(Order::class, Table::ORDERS, 'id');
            $gc->deletePartialElements(Product::class, Table::PRODUCTS, 'id');
            $gc->deletePartialElements(Subscription::class, Table::SUBSCRIPTIONS, 'id');
            $gc->deletePartialElements(Variant::class, Table::VARIANTS, 'id');
            $gc->deletePartialElements(Transfer::class, Table::TRANSFERS, 'id');
        });
    }

    /**
     * Register the element exportables
     *
     * @since 2.2
     */
    private function _registerElementExports(): void
    {
        Event::on(Order::class, Order::EVENT_REGISTER_EXPORTERS, static function(RegisterElementExportersEvent $e) {
            $e->exporters[] = OrderExport::class;
            $e->exporters[] = LineItemExport::class;
        });
    }

    /**
     * Register Commerce related debug panels.
     *
     * @since 4.0
     */
    private function _registerDebugPanels(): void
    {
        Event::on(Application::class, Application::EVENT_BEFORE_REQUEST, static function() {
            /** @var Module|null $module */
            $module = Craft::$app->getModule('debug');
            $user = Craft::$app->getUser()->getIdentity();

            if (!$module || !$user || !Craft::$app->getConfig()->getGeneral()->devMode) {
                return;
            }

            $pref = Craft::$app->getRequest()->getIsCpRequest() ? 'enableDebugToolbarForCp' : 'enableDebugToolbarForSite';
            if (!$user->getPreference($pref)) {
                return;
            }

            $module->panels['commerce'] = new CommercePanel([
                'id' => 'commerce',
                'module' => $module,
            ]);
        });
    }

    /**
     * Registers additional standard fields for the product and variant field layout designers.
     *
     * @since 3.2.0
     */
    private function _defineFieldLayoutElements(): void
    {
        Event::on(FieldLayout::class, FieldLayout::EVENT_DEFINE_NATIVE_FIELDS, static function(DefineFieldLayoutFieldsEvent $e) {
            /** @var FieldLayout $fieldLayout */
            $fieldLayout = $e->sender;

            switch ($fieldLayout->type) {
                case Address::class:
                    $e->fields[] = UserAddressSettings::class;
                    break;
                case Product::class:
                    $e->fields[] = ProductTitleField::class;
                    $e->fields[] = VariantsLayoutElement::class;
                    break;
                case Transfer::class:
                    $e->fields[] = TransferManagementField::class;
                    break;
                case Variant::class:
                    $e->fields[] = VariantTitleField::class;
                    $e->fields[] = PurchasableSkuField::class;
                    $e->fields[] = PurchasablePriceField::class;
                    $e->fields[] = PurchasableStockField::class;
                    $e->fields[] = PurchasableAvailableForPurchaseField::class;
                    $e->fields[] = PurchasableAllowedQtyField::class;
                    $e->fields[] = PurchasableFreeShippingField::class;
                    $e->fields[] = PurchasablePromotableField::class;
                    $e->fields[] = PurchasableDimensionsField::class;
                    $e->fields[] = PurchasableWeightField::class;
            }
        });
    }

    /**
     * Defines the `resave/products`, `resave/variants`, `resave/carts` and `resave/orders` commands.
     */
    private function _defineResaveCommand(): void
    {
        Event::on(ResaveController::class, ConsoleController::EVENT_DEFINE_ACTIONS, static function(DefineConsoleActionsEvent $e) {
            $e->actions['products'] = [
                'action' => function(): int {
                    /** @var ResaveController $controller */
                    $controller = Craft::$app->controller;
                    $criteria = [];

                    if ($controller->type !== null) {
                        $criteria['type'] = explode(',', $controller->type);
                    }

                    if (!empty($controller->withFields)) {
                        $handles = Collection::make(self::getInstance()->getProductTypes()->getAllProductTypes())
                            ->filter(fn(ProductType $productType) => $controller->hasTheFields($productType->getProductFieldLayout()))
                            ->map(fn(ProductType $productType) => $productType->handle)
                            ->all();
                        if (isset($criteria['type'])) {
                            $criteria['type'] = array_intersect($criteria['type'], $handles);
                        } else {
                            $criteria['type'] = $handles;
                        }

                        if (empty($criteria['type'])) {
                            $controller->output($controller->markdownToAnsi('No product types satisfy `--with-fields`.'));
                            return ExitCode::UNSPECIFIED_ERROR;
                        }
                    }

                    return $controller->resaveElements(Product::class, $criteria);
                },
                'options' => array_filter(['type', (property_exists(ResaveController::class, 'withFields') ? 'withFields' : null)]),
                'helpSummary' => 'Re-saves Commerce products.',
                'optionsHelp' => [
                    'type' => 'The product type handle(s) of the products to resave.',
                ],
            ];

            $e->actions['variants'] = [
                'action' => function(): int {
                    /** @var ResaveController $controller */
                    $controller = Craft::$app->controller;
                    $criteria = [];

                    if ($controller->type !== null) {
                        $criteria['type'] = explode(',', $controller->type);
                    }
                    if (!empty($controller->withFields)) {
                        $handles = Collection::make(self::getInstance()->getProductTypes()->getAllProductTypes())
                            ->filter(fn(ProductType $productType) => $controller->hasTheFields($productType->getVariantFieldLayout()))
                            ->map(fn(ProductType $productType) => $productType->handle)
                            ->all();
                        if (isset($criteria['type'])) {
                            $criteria['type'] = array_intersect($criteria['type'], $handles);
                        } else {
                            $criteria['type'] = $handles;
                        }

                        if (empty($criteria['type'])) {
                            $controller->output($controller->markdownToAnsi('No variant types satisfy `--with-fields`.'));
                            return ExitCode::UNSPECIFIED_ERROR;
                        }
                    }

                    // Convert type handles to type IDs for the variant query
                    if (!empty($criteria['type'])) {
                        $criteria['typeId'] = (new Query())
                            ->select('id')
                            ->from(Table::PRODUCTTYPES)
                            ->where(['handle' => $criteria['type']])
                            ->column();

                        unset($criteria['type']);
                    }

                    return $controller->resaveElements(Variant::class, $criteria);
                },
                'options' => array_filter(['type', (property_exists(ResaveController::class, 'withFields') ? 'withFields' : null)]),
                'helpSummary' => 'Re-saves Commerce variants.',
                'optionsHelp' => [
                    'type' => 'The product type handle(s) of the variants to resave.',
                ],
            ];

            $e->actions['orders'] = [
                'action' => function(): int {
                    /** @var ResaveController $controller */
                    $controller = Craft::$app->controller;
                    // @TODO Remove this version_compare and property_exists guard once Commerce composer.json requires Craft 5.5+ (where ResaveController::$withFields is always available)
                    if (version_compare(Craft::$app->getInfo()->version, '5.5.0', '>=') && !empty($controller->withFields)) {
                        $fieldLayout = Craft::$app->getFields()->getLayoutByType(Order::class);
                        if (!$controller->hasTheFields($fieldLayout)) {
                            $controller->output($controller->markdownToAnsi('The order field layout doesn’t satisfy `--with-fields`.'));
                            return ExitCode::UNSPECIFIED_ERROR;
                        }
                    }

                    return $controller->resaveElements(Order::class, [
                        'isCompleted' => true,
                    ]);
                },
                'options' => array_filter([(property_exists(ResaveController::class, 'withFields') ? 'withFields' : null)]),
                'helpSummary' => 'Re-saves completed Commerce orders.',
            ];

            $e->actions['carts'] = [
                'action' => function(): int {
                    /** @var ResaveController $controller */
                    $controller = Craft::$app->controller;
                    // @TODO Remove this version_compare and property_exists guard once Commerce composer.json requires Craft 5.5+ (where ResaveController::$withFields is always available)
                    if (version_compare(Craft::$app->getInfo()->version, '5.5.0', '>=') && !empty($controller->withFields)) {
                        $fieldLayout = Craft::$app->getFields()->getLayoutByType(Order::class);
                        if (!$controller->hasTheFields($fieldLayout)) {
                            $controller->output($controller->markdownToAnsi('The order field layout doesn’t satisfy `--with-fields`.'));
                            return ExitCode::UNSPECIFIED_ERROR;
                        }
                    }

                    return $controller->resaveElements(Order::class, [
                        'isCompleted' => false,
                    ]);
                },
                'options' => array_filter([(property_exists(ResaveController::class, 'withFields') ? 'withFields' : null)]),
                'helpSummary' => 'Re-saves Commerce carts.',
            ];
        });
    }

    /**
     * Returns the default message body for the PDF download email.
     *
     * @return string
     */
    private function _getDefaultPdfDownloadMessage(): string
    {
        return "Hello,\n\n" .
            "You requested a PDF download for your order. Click the link below to download your PDF:\n\n" .
            "[Download PDF]({{ link }})\n\n" .
            "**Please note:** This link will expire for security purposes.\n\n" .
            "Thank you!";
    }

    /**
     * Returns the default message body for the cart recovery email.
     *
     * @return string
     */
    private function _getDefaultCartRecoveryMessage(): string
    {
        return "Hello,\n\n" .
            "You requested a link to recover your shopping cart. Click the link below to continue shopping:\n\n" .
            "[Recover My Cart]({{ link }})\n\n" .
            "**Please note:** This link will expire for security purposes.\n\n" .
            "Thank you!";
    }
}

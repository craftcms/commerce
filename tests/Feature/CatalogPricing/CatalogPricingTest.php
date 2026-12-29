<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Conditions\IdConditionRule;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Commerce\CatalogPricing\CatalogPricing;
use CraftCms\Commerce\CatalogPricing\CatalogPricingRules;
use CraftCms\Commerce\CatalogPricing\Data\CatalogPricingRule as CatalogPricingRuleData;
use CraftCms\Commerce\CatalogPricing\Jobs\CatalogPricingJob;
use CraftCms\Commerce\CatalogPricing\Models\CatalogPricingQueue as CatalogPricingQueueRecord;
use CraftCms\Commerce\CatalogPricing\Models\CatalogPricingRule as CatalogPricingRuleRecord;
use CraftCms\Commerce\Database\Table;
use CraftCms\Commerce\Payment\Currencies;
use CraftCms\Commerce\Product\Conditions\ProductTypeConditionRule;
use CraftCms\Commerce\Product\Variant\Elements\Variant;
use CraftCms\Commerce\Purchasable\Conditions\PurchasableTypeConditionRule;
use CraftCms\Commerce\Purchasable\Conditions\SkuConditionRule;
use CraftCms\Commerce\Purchasable\Purchasables;
use CraftCms\Commerce\Tests\Support\CatalogPricingFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

use function Pest\Laravel\actingAs;

/**
 * @param array<string, object> $conditionRules Keyed by condition property name
 *   ("purchasableCondition", "variantCondition", "productCondition"), each a single
 *   pre-configured condition rule instance to add to that condition.
 */
function createCatalogPricingRule(array $attributes, array $conditionRules = []): CatalogPricingRuleData
{
    $rule = new CatalogPricingRuleData($attributes);

    foreach ($conditionRules as $property => $conditionRule) {
        $getter = 'get' . ucfirst($property);
        $setter = 'set' . ucfirst($property);
        $condition = $rule->$getter();
        $condition->addConditionRule($conditionRule);
        $rule->$setter($condition);
    }

    if (!app(CatalogPricingRules::class)->saveCatalogPricingRule($rule)) {
        throw new RuntimeException('Could not save catalog pricing rule: ' . json_encode($rule->errors()->all()));
    }

    return $rule;
}

test('generateCatalogPrices with no rules copies each purchasable\'s own store base price into catalog pricing', function() {
    $fixture = CatalogPricingFixture::seed();

    app(CatalogPricing::class)->generateCatalogPrices();

    // 3 variants exist in every store (3 x 3), plus 1 UK-only variant that only exists in the UK store.
    expect(DB::table(Table::CATALOG_PRICING)->count())->toBe(10);

    foreach ([$fixture->radHood, $fixture->hctWhite, $fixture->hctBlue, $fixture->ddbRed] as $variant) {
        $price = DB::table(Table::CATALOG_PRICING)
            ->where('purchasableId', $variant->id)
            ->where('storeId', $variant->getStore()->id)
            ->value('price');

        expect((float) $price)->toBe($variant->basePrice);
    }
});

test('generateCatalogPrices applies a catalog pricing rule to matching variant prices', function(array $ruleAttributes, array $conditionRules, string $siteHandle, float $rate, ?array $impactedSkus) {
    $fixture = CatalogPricingFixture::seed();
    $sites = $fixture->stores;

    $siteId = match ($siteHandle) {
        'usSite' => $sites->usSite->id,
        'ukSite' => $sites->ukSite->id,
    };
    $storeId = match ($ruleAttributes['storeId']) {
        'primaryStore' => $sites->primaryStore->id,
        'ukStore' => $sites->ukStore->id,
    };
    $ruleAttributes['storeId'] = $storeId;

    $conditionRuleInstances = [];
    foreach ($conditionRules as $property => $factory) {
        $conditionRuleInstances[$property] = $factory($fixture);
    }

    $allSkus = ['rad-hood', 'hct-white', 'hct-blue', 'ddb-red'];
    $priceBySku = Variant::find()->siteId($siteId)->sku($allSkus)->collect()
        ->mapWithKeys(fn(Variant $variant) => [$variant->sku => $variant->getPrice()]);

    createCatalogPricingRule($ruleAttributes, $conditionRuleInstances);

    app(CatalogPricing::class)->generateCatalogPrices();

    $variants = Variant::find()->siteId($siteId)->sku($allSkus)->collect();

    $variants->each(function(Variant $variant) use ($priceBySku, $rate, $impactedSkus) {
        // Variants that don't exist for this site's store hold a `0.00` base price there — nothing
        // to assert against.
        if ($variant->getPrice() === 0.00) {
            return;
        }

        $originalPrice = $priceBySku[$variant->sku];

        if ($impactedSkus !== null && !in_array($variant->sku, $impactedSkus, true)) {
            $expectedPrice = $originalPrice;
        } else {
            $currency = $variant->getStore()->getCurrency();
            $expectedPrice = (float) app(Currencies::class)->getTeller($currency)->multiply($originalPrice, 1 + $rate);
        }

        expect($variant->getPrice())->toBe($expectedPrice);
    });
})->with([
    'rule with no conditions applies to every variant in the store' => [
        [
            'apply' => CatalogPricingRuleRecord::APPLY_BY_PERCENT,
            'name' => '10% off',
            'enabled' => true,
            'applyAmount' => -0.1,
            'applyPriceType' => CatalogPricingRuleRecord::APPLY_PRICE_TYPE_PRICE,
            'isPromotionalPrice' => false,
            'storeId' => 'primaryStore',
        ],
        [],
        'usSite',
        -0.1,
        null,
    ],
    'rule with a variant SKU condition only applies to matching variants' => [
        [
            'apply' => CatalogPricingRuleRecord::APPLY_BY_PERCENT,
            'name' => '30% off',
            'enabled' => true,
            'applyAmount' => -0.3,
            'applyPriceType' => CatalogPricingRuleRecord::APPLY_PRICE_TYPE_PRICE,
            'isPromotionalPrice' => false,
            'storeId' => 'primaryStore',
        ],
        [
            'variantCondition' => fn() => tap(new SkuConditionRule(), function(SkuConditionRule $rule) {
                $rule->operator = 'ew';
                $rule->value = 'hood';
            }),
        ],
        'usSite',
        -0.3,
        ['rad-hood'],
    ],
    'rule with a purchasable SKU condition only applies to matching purchasables' => [
        [
            'apply' => CatalogPricingRuleRecord::APPLY_BY_PERCENT,
            'name' => '20% off',
            'enabled' => true,
            'applyAmount' => -0.2,
            'applyPriceType' => CatalogPricingRuleRecord::APPLY_PRICE_TYPE_PRICE,
            'isPromotionalPrice' => false,
            'storeId' => 'primaryStore',
        ],
        [
            'purchasableCondition' => fn() => tap(new SkuConditionRule(), function(SkuConditionRule $rule) {
                $rule->operator = 'bw';
                $rule->value = 'rad';
            }),
        ],
        'usSite',
        -0.2,
        ['rad-hood'],
    ],
    'rule with a product type condition only applies to matching products' => [
        [
            'apply' => CatalogPricingRuleRecord::APPLY_BY_PERCENT,
            'name' => '10% off',
            'enabled' => true,
            'applyAmount' => -0.1,
            'applyPriceType' => CatalogPricingRuleRecord::APPLY_PRICE_TYPE_PRICE,
            'isPromotionalPrice' => false,
            'storeId' => 'primaryStore',
        ],
        [
            'productCondition' => fn(CatalogPricingFixture $fixture) => tap(new ProductTypeConditionRule(), function(ProductTypeConditionRule $rule) use ($fixture) {
                $rule->setValues([$fixture->tShirtsType->uid]);
            }),
        ],
        'usSite',
        -0.1,
        ['hct-white', 'hct-blue'],
    ],
    'rule scoped to a non-primary store still applies to that store\'s products' => [
        [
            'apply' => CatalogPricingRuleRecord::APPLY_BY_PERCENT,
            'name' => '10% off',
            'enabled' => true,
            'applyAmount' => -0.1,
            'applyPriceType' => CatalogPricingRuleRecord::APPLY_PRICE_TYPE_PRICE,
            'isPromotionalPrice' => false,
            'storeId' => 'ukStore',
        ],
        [
            'productCondition' => fn(CatalogPricingFixture $fixture) => tap(new ProductTypeConditionRule(), function(ProductTypeConditionRule $rule) use ($fixture) {
                $rule->setValues([$fixture->ukOnlyType->uid]);
            }),
        ],
        'ukSite',
        -0.1,
        ['ddb-red'],
    ],
]);

test('generateCatalogPrices handles base prices fetched from the database as strings', function() {
    $fixture = CatalogPricingFixture::seed();
    $variant = $fixture->radHood;

    $rule = createCatalogPricingRule([
        'apply' => CatalogPricingRuleRecord::APPLY_BY_PERCENT,
        'name' => '10% off',
        'enabled' => true,
        'applyAmount' => -0.1,
        'applyPriceType' => CatalogPricingRuleRecord::APPLY_PRICE_TYPE_PRICE,
        'isPromotionalPrice' => false,
        'storeId' => $variant->getStore()->id,
    ]);

    DB::connection()->getPdo()->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);

    try {
        app(CatalogPricing::class)->generateCatalogPrices();
    } finally {
        DB::connection()->getPdo()->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);
    }

    $price = DB::table(Table::CATALOG_PRICING)
        ->where('purchasableId', $variant->id)
        ->where('storeId', $variant->getStore()->id)
        ->where('catalogPricingRuleId', $rule->id)
        ->value('price');

    $currency = $variant->getStore()->getCurrency();
    $expectedPrice = (float) app(Currencies::class)->getTeller($currency)->multiply($variant->basePrice, 0.9);

    expect((float) $price)->toBe($expectedPrice);
});

test('generateCatalogPrices calculates the rule price for each apply type', function(string $apply, float $applyAmount, float $expectedPrice) {
    $fixture = CatalogPricingFixture::seed();
    $variant = $fixture->hctWhite;

    $rule = createCatalogPricingRule([
        'apply' => $apply,
        'name' => 'Rule',
        'enabled' => true,
        'applyAmount' => $applyAmount,
        'applyPriceType' => CatalogPricingRuleRecord::APPLY_PRICE_TYPE_PRICE,
        'isPromotionalPrice' => false,
        'storeId' => $variant->getStore()->id,
    ]);

    app(CatalogPricing::class)->generateCatalogPrices();

    $price = DB::table(Table::CATALOG_PRICING)
        ->where('purchasableId', $variant->id)
        ->where('storeId', $variant->getStore()->id)
        ->where('catalogPricingRuleId', $rule->id)
        ->value('price');

    expect($variant->basePrice)->toBe(19.99);
    expect((float) $price)->toBe($expectedPrice);
})->with([
    '10% off original price' => [CatalogPricingRuleRecord::APPLY_BY_PERCENT, -0.1, 17.99],
    '$5 off original price' => [CatalogPricingRuleRecord::APPLY_BY_FLAT, -5.0, 14.99],
    'flat amount off greater than the price floors at zero' => [CatalogPricingRuleRecord::APPLY_BY_FLAT, -25.0, 0.0],
    '80% of original price' => [CatalogPricingRuleRecord::APPLY_TO_PERCENT, -0.8, 15.99],
    '50% of original price rounds a half cent up' => [CatalogPricingRuleRecord::APPLY_TO_PERCENT, -0.5, 10.0],
    'new price of $12.50' => [CatalogPricingRuleRecord::APPLY_TO_FLAT, -12.5, 12.5],
]);

test('getPurchasableIds() with a purchasableCondition returns matching purchasable ids', function() {
    $fixture = CatalogPricingFixture::seed();

    $rule = createCatalogPricingRule([
        'apply' => CatalogPricingRuleRecord::APPLY_BY_PERCENT,
        'name' => '20% off',
        'enabled' => true,
        'applyAmount' => -0.2,
        'applyPriceType' => CatalogPricingRuleRecord::APPLY_PRICE_TYPE_PRICE,
        'isPromotionalPrice' => false,
        'storeId' => $fixture->stores->primaryStore->id,
    ], [
        'purchasableCondition' => tap(new SkuConditionRule(), function(SkuConditionRule $rule) {
            $rule->operator = 'bw';
            $rule->value = 'rad';
        }),
    ]);

    expect($rule->getPurchasableIds())->toBe([$fixture->radHood->id]);
});

test('getPurchasableIds() with a purchasableCondition and isPromotionalPrice excludes purchasables that are not promotable', function() {
    $fixture = CatalogPricingFixture::seed();

    Elements::saveElement(tap($fixture->radHood, function(Variant $variant) {
        $variant->promotable = false;
    }));

    $rule = createCatalogPricingRule([
        'apply' => CatalogPricingRuleRecord::APPLY_BY_PERCENT,
        'name' => '20% off',
        'enabled' => true,
        'applyAmount' => -0.2,
        'applyPriceType' => CatalogPricingRuleRecord::APPLY_PRICE_TYPE_PRICE,
        'isPromotionalPrice' => true,
        'storeId' => $fixture->stores->primaryStore->id,
    ], [
        'purchasableCondition' => tap(new PurchasableTypeConditionRule(), function(PurchasableTypeConditionRule $rule) {
            $rule->setValues([Variant::class]);
        }),
    ]);

    $purchasableIds = $rule->getPurchasableIds();

    expect($purchasableIds)->not->toContain($fixture->radHood->id)
        ->and($purchasableIds)->toContain($fixture->hctWhite->id);
});

function percentOffRuleAttributes(string $name, int $storeId): array
{
    return [
        'apply' => CatalogPricingRuleRecord::APPLY_BY_PERCENT,
        'name' => $name,
        'enabled' => true,
        'applyAmount' => -0.1,
        'applyPriceType' => CatalogPricingRuleRecord::APPLY_PRICE_TYPE_PRICE,
        'isPromotionalPrice' => false,
        'storeId' => $storeId,
    ];
}

function countRulePrices(int $catalogPricingRuleId): int
{
    return DB::table(Table::CATALOG_PRICING)->where('catalogPricingRuleId', $catalogPricingRuleId)->count();
}

function countAllRulePrices(): int
{
    return DB::table(Table::CATALOG_PRICING)->whereNotNull('catalogPricingRuleId')->count();
}

test('generateCatalogPrices with an empty set of rules does nothing', function() {
    $fixture = CatalogPricingFixture::seed();
    $storeId = $fixture->hctWhite->getStore()->id;

    createCatalogPricingRule(percentOffRuleAttributes('10% off', $storeId));
    app(CatalogPricing::class)->generateCatalogPrices();

    $totalCount = DB::table(Table::CATALOG_PRICING)->count();
    $rulePriceCount = countAllRulePrices();
    expect($rulePriceCount)->toBeGreaterThan(0);

    app(CatalogPricing::class)->generateCatalogPrices(null, []);

    expect(DB::table(Table::CATALOG_PRICING)->count())->toBe($totalCount)
        ->and(countAllRulePrices())->toBe($rulePriceCount);
});

test('a job for a deleted rule keeps the prices of other rules', function() {
    $fixture = CatalogPricingFixture::seed();
    $storeId = $fixture->hctWhite->getStore()->id;

    $keptRule = createCatalogPricingRule(percentOffRuleAttributes('10% off', $storeId));
    app(CatalogPricing::class)->generateCatalogPrices();

    Queue::fake();
    CatalogPricingQueueRecord::query()->delete();

    $keptRulePriceCount = countAllRulePrices();
    expect($keptRulePriceCount)->toBeGreaterThan(0);

    $deletedRule = createCatalogPricingRule(percentOffRuleAttributes('20% off', $storeId));
    app(CatalogPricingRules::class)->deleteCatalogPricingRuleById($deletedRule->id);
    expect(CatalogPricingQueueRecord::query()->count())->toBe(1);

    (new CatalogPricingJob())->handle();

    expect(countAllRulePrices())->toBe($keptRulePriceCount)
        ->and(countRulePrices($keptRule->id))->toBe($keptRulePriceCount)
        ->and(CatalogPricingQueueRecord::query()->count())->toBe(0);
});

test('a job for partially deleted rules regenerates the remaining rules', function() {
    $fixture = CatalogPricingFixture::seed();
    $storeId = $fixture->hctWhite->getStore()->id;

    $untouchedRule = createCatalogPricingRule(percentOffRuleAttributes('10% off', $storeId));
    app(CatalogPricing::class)->generateCatalogPrices();

    Queue::fake();
    CatalogPricingQueueRecord::query()->delete();

    $untouchedRulePriceCount = countRulePrices($untouchedRule->id);
    expect($untouchedRulePriceCount)->toBeGreaterThan(0);

    $remainingRule = createCatalogPricingRule(percentOffRuleAttributes('20% off', $storeId));
    $deletedRule = createCatalogPricingRule(percentOffRuleAttributes('30% off', $storeId));
    app(CatalogPricingRules::class)->deleteCatalogPricingRuleById($deletedRule->id);

    $queueRows = CatalogPricingQueueRecord::query()->get();
    expect($queueRows)->toHaveCount(1)
        ->and($queueRows[0]->type)->toBe(CatalogPricingQueueRecord::TYPE_RULE)
        ->and(countRulePrices($remainingRule->id))->toBe(0);

    (new CatalogPricingJob())->handle();

    expect(countRulePrices($remainingRule->id))->toBe($untouchedRulePriceCount)
        ->and(countRulePrices($untouchedRule->id))->toBe($untouchedRulePriceCount)
        ->and(countRulePrices($deletedRule->id))->toBe(0)
        ->and(CatalogPricingQueueRecord::query()->count())->toBe(0);
});

/**
 * @see https://github.com/craftcms/commerce/issues/4505
 */
test('a failed job rolls back its prices, releases its queue row, and reports progress outside its transaction', function() {
    $fixture = CatalogPricingFixture::seed();
    app(CatalogPricing::class)->generateCatalogPrices();

    Queue::fake();
    CatalogPricingQueueRecord::query()->delete();
    $catalogPriceCount = DB::table(Table::CATALOG_PRICING)->count();
    expect($catalogPriceCount)->toBeGreaterThan(0);

    app(CatalogPricing::class)->createCatalogPricingJob(['purchasableIds' => [$fixture->hctWhite->id]]);

    // Record the transaction level whenever the job reports progress
    $job = new class() extends CatalogPricingJob {
        public array $transactionLevels = [];

        public function setProgress(int $progress, ?string $label = null): void
        {
            $this->transactionLevels[] = DB::transactionLevel();
        }
    };

    // Fail after the job has deleted the purchasable's prices
    $failed = false;
    DB::listen(function(QueryExecuted $query) use (&$failed) {
        if (!$failed && preg_match('/^insert into ["`]?' . preg_quote(DB::getTablePrefix() . Table::CATALOG_PRICING, '/') . '["`]? /i', $query->sql)) {
            $failed = true;
            throw new RuntimeException('Insert failed.');
        }
    });

    $transactionLevel = DB::transactionLevel();
    expect(fn() => $job->handle())->toThrow(RuntimeException::class, 'Insert failed.');

    // Roll back a leaked transaction before asserting, so a regression fails instead of hanging on its locks
    $leakedLevel = DB::transactionLevel();
    while (DB::transactionLevel() > $transactionLevel) {
        DB::rollBack();
    }

    expect($leakedLevel)->toBe($transactionLevel, 'The job left a transaction open')
        ->and($job->transactionLevels)->not->toBeEmpty()
        ->and(array_values(array_unique($job->transactionLevels)))->toBe([$transactionLevel], 'The job reported progress inside its transaction')
        ->and(DB::table(Table::CATALOG_PRICING)->count())->toBe($catalogPriceCount)
        ->and(CatalogPricingQueueRecord::where('reserved', true)->count())->toBe(0);
});

/**
 * Makes the current request a web request, as the test process otherwise counts as a console request.
 */
function simulateWebRequest(bool $cpRequest = false): void
{
    (new ReflectionProperty(app(), 'isRunningInConsole'))->setValue(app(), false);
    request()->attributes->set('isCpRequest', $cpRequest);
}

function createPricingTestUser(string $username, bool $admin = false): User
{
    $user = new User();
    $user->username = $username;
    $user->email = "$username@crafttest.com";
    $user->active = true;
    $user->admin = $admin;
    if (!Elements::saveElement($user)) {
        throw new RuntimeException('Could not save user: ' . json_encode($user->errors()->all()));
    }

    return User::find()->id($user->id)->one();
}

/**
 * Creates a 40%-off rad-hood rule for the customer with the given ID.
 */
function createCustomerPricingRule(CatalogPricingFixture $fixture, int $customerId, array $attributes = []): CatalogPricingRuleData
{
    $customerRule = new IdConditionRule();
    $customerRule->value = (string)$customerId;

    $skuRule = new SkuConditionRule();
    $skuRule->operator = '=';
    $skuRule->value = 'rad-hood';

    return createCatalogPricingRule(
        [...percentOffRuleAttributes('Customer price', $fixture->radHood->getStore()->id), 'applyAmount' => -0.4, ...$attributes],
        ['variantCondition' => $skuRule, 'customerCondition' => $customerRule],
    );
}

function radHoodPriceFor(CatalogPricingFixture $fixture, int|false $customerId): float
{
    return Variant::find()->siteId($fixture->stores->usSite->id)->sku('rad-hood')->forCustomer($customerId)->one()->getPrice();
}

test('customer prices only apply to the signed-in customer when the rule requires login', function(bool $requireCustomerLogin) {
    $fixture = CatalogPricingFixture::seed();
    $member = createPricingTestUser('pricingMember');
    $admin = createPricingTestUser('pricingAdmin', admin: true);
    createCustomerPricingRule($fixture, $member->id, ['requireCustomerLogin' => $requireCustomerLogin]);
    app(CatalogPricing::class)->generateCatalogPrices();

    $basePrice = $fixture->radHood->basePrice;
    $customerPrice = round($basePrice * 0.6, 2);

    // Console requests, such as queue jobs, act for any customer
    expect(radHoodPriceFor($fixture, $member->id))->toBe($customerPrice);

    // A guest who entered the member’s email address, on a site URL and on a control panel URL
    simulateWebRequest();
    expect(radHoodPriceFor($fixture, $member->id))->toBe($requireCustomerLogin ? $basePrice : $customerPrice);
    simulateWebRequest(cpRequest: true);
    expect(radHoodPriceFor($fixture, $member->id))->toBe($requireCustomerLogin ? $basePrice : $customerPrice);

    // A store manager editing the member’s order in the control panel
    actingAs($admin, 'craft');
    expect(radHoodPriceFor($fixture, $member->id))->toBe($customerPrice);

    // The member themselves, on the front end
    simulateWebRequest();
    actingAs($member, 'craft');
    expect(radHoodPriceFor($fixture, $member->id))->toBe($customerPrice);
})->with([
    'login required' => [true],
    'login not required' => [false],
]);

test('rules with customer conditions that match nobody keep their prices from guests', function() {
    $fixture = CatalogPricingFixture::seed();
    $member = createPricingTestUser('pricingMember');
    $rule = createCustomerPricingRule($fixture, $member->id);
    app(CatalogPricing::class)->generateCatalogPrices();

    // The member stops matching, but the prices generated while they did remain until the next generation
    DB::table(Table::CATALOG_PRICING_RULES_USERS)->where('catalogPricingRuleId', $rule->id)->delete();
    expect(countRulePrices($rule->id))->toBeGreaterThan(0);

    expect(radHoodPriceFor($fixture, false))->toBe($fixture->radHood->basePrice);
});

test('generateCatalogPrices keeps the prices of rules that haven’t started yet', function() {
    $fixture = CatalogPricingFixture::seed();
    $storeId = $fixture->radHood->getStore()->id;

    $futureRule = createCatalogPricingRule([...percentOffRuleAttributes('Future', $storeId), 'dateFrom' => new DateTime('+1 day')]);
    $endedRule = createCatalogPricingRule([...percentOffRuleAttributes('Ended', $storeId), 'dateFrom' => new DateTime('-2 days'), 'dateTo' => new DateTime('-1 day')]);
    app(CatalogPricing::class)->generateCatalogPrices();

    expect(countRulePrices($futureRule->id))->toBeGreaterThan(0)
        ->and(countRulePrices($endedRule->id))->toBe(0)
        ->and(radHoodPriceFor($fixture, false))->toBe($fixture->radHood->basePrice);
});

test('getPurchasableById prices a purchasable for whoever is signed in when it’s fetched', function() {
    $fixture = CatalogPricingFixture::seed();
    $member = createPricingTestUser('pricingMember');
    createCustomerPricingRule($fixture, $member->id);
    app(CatalogPricing::class)->generateCatalogPrices();
    $purchasables = app(Purchasables::class);
    $siteId = $fixture->stores->usSite->id;

    expect($purchasables->getPurchasableById($fixture->radHood->id, $siteId)->getPrice())->toBe($fixture->radHood->basePrice);

    actingAs($member, 'craft');
    expect($purchasables->getPurchasableById($fixture->radHood->id, $siteId)->getPrice())->toBe(round($fixture->radHood->basePrice * 0.6, 2));
});

test('getPurchasableById doesn’t reuse guest prices once the customer logs in', function() {
    $fixture = CatalogPricingFixture::seed();
    $member = createPricingTestUser('pricingMember');
    createCustomerPricingRule($fixture, $member->id);
    app(CatalogPricing::class)->generateCatalogPrices();
    $purchasables = app(Purchasables::class);
    $siteId = $fixture->stores->usSite->id;

    // A guest who entered the member’s email address
    simulateWebRequest();
    expect($purchasables->getPurchasableById($fixture->radHood->id, $siteId, $member->id)->getPrice())->toBe($fixture->radHood->basePrice);

    actingAs($member, 'craft');
    expect($purchasables->getPurchasableById($fixture->radHood->id, $siteId, $member->id)->getPrice())->toBe(round($fixture->radHood->basePrice * 0.6, 2));
});

test('getCatalogPrice doesn’t reuse guest prices once the customer logs in', function() {
    $fixture = CatalogPricingFixture::seed();
    $member = createPricingTestUser('pricingMember');
    createCustomerPricingRule($fixture, $member->id);
    $catalogPricing = app(CatalogPricing::class);
    $catalogPricing->generateCatalogPrices();
    $storeId = $fixture->radHood->getStore()->id;

    // A guest who entered the member’s email address
    simulateWebRequest();
    expect($catalogPricing->getCatalogPrice($fixture->radHood->id, $storeId, $member->id))->toEqual($fixture->radHood->basePrice);

    actingAs($member, 'craft');
    expect($catalogPricing->getCatalogPrice($fixture->radHood->id, $storeId, $member->id))->toEqual(round($fixture->radHood->basePrice * 0.6, 2));
});

test('the requireCustomerLogin migration can run again', function() {
    Schema::table(Table::CATALOG_PRICING_RULES, fn(Blueprint $table) => $table->dropColumn('requireCustomerLogin'));
    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_12_03_000000_add_require_customer_login_to_catalog_pricing_rules.php';

    $migration->up();
    $migration->up();

    expect(Schema::hasColumn(Table::CATALOG_PRICING_RULES, 'requireCustomerLogin'))->toBeTrue();
});

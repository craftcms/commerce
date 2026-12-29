<?php

declare(strict_types=1);

use CraftCms\Commerce\Database\Table;
use CraftCms\Commerce\Product\Elements\Product;
use CraftCms\Commerce\Stats\TopProducts;
use CraftCms\Commerce\Tests\Support\OrdersFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function() {
    $this->fixture = OrdersFixture::seed();
});

test('getData', function(string $dateRange, string $type, DateTime $startDate, DateTime $endDate, int $count, ?Closure $productData) {
    $stat = new TopProducts($dateRange, $type, $startDate, $endDate, storeId: $this->fixture->storeId);
    $data = $stat->get();

    expect($data)->toBeArray();
    expect($data)->toHaveCount($count);

    if ($count !== 0) {
        $topProduct = array_shift($data);
        $expected = $productData($this->fixture);

        foreach (['id', 'title', 'qty', 'revenue'] as $key) {
            expect($topProduct)->toHaveKey($key);
            expect($topProduct[$key])->toBe($expected[$key]);
        }

        expect($topProduct['product'])->toBeInstanceOf(Product::class);
    }
})->with([
    [
        TopProducts::DATE_RANGE_TODAY,
        'revenue',
        new DateTime('now')->setTime(0, 0),
        new DateTime('now')->setTime(0, 0),
        1,
        fn(OrdersFixture $fixture) => [
            'id' => $fixture->product->id,
            'title' => 'Hypercolor T-Shirt',
            'qty' => 6,
            'revenue' => 127.94,
        ],
    ],
    [
        TopProducts::DATE_RANGE_CUSTOM,
        'revenue',
        new DateTime('7 days ago')->setTime(0, 0),
        new DateTime('5 days ago')->setTime(0, 0),
        0,
        null,
    ],
]);

test('custom revenue only counts adjustments from the stat’s orders', function() {
    $addDiscount = function(string $orderKey, float $amount) {
        $order = $this->fixture->orders[$orderKey];
        $now = new DateTime()->format('Y-m-d H:i:s');

        DB::table(Table::ORDERADJUSTMENTS)->insert([
            'orderId' => $order->id,
            'lineItemId' => $order->getLineItems()[0]->id,
            'type' => 'discount',
            'name' => 'Discount',
            'amount' => $amount,
            'included' => false,
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => Str::uuid()->toString(),
        ]);
    };

    $addDiscount('completed-new', -10);
    // Ordered yesterday, so outside today's range
    $addDiscount('completed-new-past', -20);

    $today = new DateTime('now')->setTime(0, 0);
    $stat = new TopProducts(
        TopProducts::DATE_RANGE_TODAY,
        TopProducts::TYPE_REVENUE,
        $today,
        clone $today,
        [TopProducts::REVENUE_OPTION_DISCOUNT, TopProducts::REVENUE_OPTION_TAX, TopProducts::REVENUE_OPTION_TAX_INCLUDED],
        $this->fixture->storeId,
    );
    $data = $stat->get();

    expect($data)->toHaveCount(1);
    expect((float)$data[0]['revenue_subtotal'])->toBe(127.94);
    expect((float)$data[0]['revenue_custom'])->toBe(117.94);
});

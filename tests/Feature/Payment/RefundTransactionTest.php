<?php

declare(strict_types=1);

use CraftCms\Commerce\Payment\Data\Transaction;
use CraftCms\Commerce\Payment\Exceptions\RefundException;
use CraftCms\Commerce\Payment\Gateway\Gateways;
use CraftCms\Commerce\Payment\Models\Transaction as TransactionRecord;
use CraftCms\Commerce\Payment\Payments;
use CraftCms\Commerce\Payment\Transactions;
use CraftCms\Commerce\Tests\Support\OrdersFixture;
use Illuminate\Support\Facades\Cache;

function refundTestPurchase(float $amount, ?Closure $configure = null): Transaction
{
    $order = OrdersFixture::seed()->orders['completed-new'];
    // Installing Commerce creates a Dummy gateway, which supports partial refunds.
    $order->gatewayId = app(Gateways::class)->getGatewayByHandle('dummy')->id;

    $transactions = app(Transactions::class);
    $transaction = $transactions->createTransaction($order, typeOverride: TransactionRecord::TYPE_PURCHASE);
    $transaction->status = TransactionRecord::STATUS_SUCCESS;
    $transaction->amount = $amount;
    $transaction->paymentAmount = $amount;
    $transaction->paymentRate = 1;
    if ($configure) {
        $configure($transaction);
    }
    expect($transactions->saveTransaction($transaction))->toBeTrue();

    return $transaction;
}

test('refunding a transaction rejects negative amounts and amounts over what remains', function(float $amount) {
    $transaction = refundTestPurchase(10);

    expect(fn() => app(Payments::class)->refundTransaction($transaction, $amount))->toThrow(RefundException::class)
        ->and($transaction->getRefundableAmount())->toEqual(10);
})->with([
    'negative' => [-5],
    'more than the payment' => [10.01],
    // Rounded for the gateway, this is 10.01
    'more than the payment once rounded' => [10.006],
    // refund() would treat this as a full refund once rounded to zero
    'less than a cent' => [0.004],
]);

test('a transaction can’t be refunded again once nothing is left', function() {
    $transaction = refundTestPurchase(10);

    $refund = app(Payments::class)->refundTransaction($transaction, 6);
    expect($refund->status)->toBe(TransactionRecord::STATUS_SUCCESS)
        ->and($transaction->getRefundableAmount())->toEqual(4);

    // More than the remaining 4
    expect(fn() => app(Payments::class)->refundTransaction($transaction, 5))->toThrow(RefundException::class);

    app(Payments::class)->refundTransaction($transaction, 4);

    expect(fn() => app(Payments::class)->refundTransaction($transaction))
        ->toThrow(RefundException::class, 'Can not refund amount greater than the remaining amount');
});

test('refunding a transaction releases its lock', function() {
    $transaction = refundTestPurchase(10);

    app(Payments::class)->refundTransaction($transaction, 1);
    expect(fn() => app(Payments::class)->refundTransaction($transaction, -1))->toThrow(RefundException::class);

    $lock = Cache::lock('commerceRefundTransaction:' . $transaction->id, 10);
    expect($lock->get())->toBeTrue();
    $lock->release();
});

test('refund amounts round in the payment currency, not the order currency', function() {
    // A yen order paid in dollars
    $transaction = refundTestPurchase(1050, function(Transaction $transaction) {
        $transaction->currency = 'JPY';
        $transaction->paymentCurrency = 'USD';
        $transaction->paymentAmount = 10.5;
        $transaction->paymentRate = 0.01;
    });

    $refund = app(Payments::class)->refundTransaction($transaction, 10.5);

    expect($refund->status)->toBe(TransactionRecord::STATUS_SUCCESS)
        ->and($refund->paymentAmount)->toEqual(10.5)
        ->and($transaction->getRefundableAmount())->toEqual(0);
});

<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\services;

use Codeception\Test\Unit;
use Craft;
use craft\commerce\errors\RefundException;
use craft\commerce\models\Transaction;
use craft\commerce\Plugin;
use craft\commerce\records\Transaction as TransactionRecord;
use UnitTester;

/**
 * PaymentsTest
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.7.10
 */
class PaymentsTest extends Unit
{
    /**
     * @var UnitTester
     */
    protected UnitTester $tester;

    /**
     * @dataProvider refundTransactionRejectsDataProvider
     */
    public function testRefundTransactionRejectsAmountsOverTheRemainingAmount(float $refundableAmount, ?float $amount): void
    {
        $this->tester->mockMethods(Plugin::getInstance(), 'transactions', [
            'refundableAmountForTransaction' => $refundableAmount,
        ]);

        $transaction = new Transaction([
            'id' => 999999,
            'type' => TransactionRecord::TYPE_PURCHASE,
            'status' => TransactionRecord::STATUS_SUCCESS,
            'paymentAmount' => 100,
        ]);

        try {
            Plugin::getInstance()->getPayments()->refundTransaction($transaction, $amount);
            self::fail('Expected a RefundException.');
        } catch (RefundException $exception) {
            // The remaining amount is checked before the gateway is reached
            self::assertSame(Craft::t('commerce', 'Can not refund amount greater than the remaining amount'), $exception->getMessage());
        }

        // The refund lock is released after a rejected refund
        self::assertFalse(Craft::$app->getMutex()->isAcquired('commerceRefundTransaction:999999'));
    }

    public function testRefundTransactionReadsTheRemainingAmountWhileHoldingTheLock(): void
    {
        $mutex = Craft::$app->getMutex();
        $lockHeldDuringCheck = null;

        // A concurrent refund only sees the first refund's saved balance if the balance is read after acquiring the lock
        $this->tester->mockMethods(Plugin::getInstance(), 'transactions', [
            'refundableAmountForTransaction' => function() use ($mutex, &$lockHeldDuringCheck) {
                $lockHeldDuringCheck = $mutex->isAcquired('commerceRefundTransaction:999999');
                return 0.0;
            },
        ]);

        try {
            Plugin::getInstance()->getPayments()->refundTransaction($this->_refundableTransaction(), 100.0);
            self::fail('Expected a RefundException.');
        } catch (RefundException $exception) {
            self::assertSame(Craft::t('commerce', 'Can not refund amount greater than the remaining amount'), $exception->getMessage());
        }

        self::assertTrue($lockHeldDuringCheck);
        self::assertFalse($mutex->isAcquired('commerceRefundTransaction:999999'));
    }

    public function testRefundTransactionFailsWhenAnotherRefundHoldsTheLock(): void
    {
        $remainingAmountChecked = false;

        $this->tester->mockMethods(Plugin::getInstance(), 'transactions', [
            'refundableAmountForTransaction' => function() use (&$remainingAmountChecked) {
                $remainingAmountChecked = true;
                return 100.0;
            },
        ]);

        // Simulate a refund of the same transaction already in progress
        $mutex = Craft::$app->getMutex();
        self::assertTrue($mutex->acquire('commerceRefundTransaction:999999'));

        try {
            Plugin::getInstance()->getPayments()->refundTransaction($this->_refundableTransaction(), 50.0);
            self::fail('Expected a RefundException.');
        } catch (RefundException $exception) {
            self::assertSame(Craft::t('commerce', 'Couldn’t refund transaction.'), $exception->getMessage());
        } finally {
            $mutex->release('commerceRefundTransaction:999999');
        }

        // Neither the remaining amount nor the gateway is reached without the lock
        self::assertFalse($remainingAmountChecked);
    }

    private function _refundableTransaction(): Transaction
    {
        return new Transaction([
            'id' => 999999,
            'type' => TransactionRecord::TYPE_PURCHASE,
            'status' => TransactionRecord::STATUS_SUCCESS,
            'paymentAmount' => 100,
        ]);
    }

    public function refundTransactionRejectsDataProvider(): array
    {
        return [
            'more than remaining' => [40.0, 40.01],
            'full amount after a partial refund' => [40.0, 100.0],
            'nothing remaining, explicit amount' => [0.0, 10.0],
            'nothing remaining, full refund' => [0.0, null],
            'over-refunded already' => [-100.0, null],
        ];
    }

    /**
     * @dataProvider refundTransactionRejectsNegativeAmountsDataProvider
     */
    public function testRefundTransactionRejectsNegativeAmounts(float $amount): void
    {
        $this->tester->mockMethods(Plugin::getInstance(), 'transactions', [
            'refundableAmountForTransaction' => 100.0,
        ]);

        $transaction = new Transaction([
            'id' => 999999,
            'type' => TransactionRecord::TYPE_PURCHASE,
            'status' => TransactionRecord::STATUS_SUCCESS,
            'paymentAmount' => 100,
        ]);

        try {
            Plugin::getInstance()->getPayments()->refundTransaction($transaction, $amount);
            self::fail('Expected a RefundException.');
        } catch (RefundException $exception) {
            // Rejected before the gateway is reached
            self::assertSame(Craft::t('commerce', 'Couldn’t refund transaction.'), $exception->getMessage());
        }

        // The refund lock is released after a rejected refund
        self::assertFalse(Craft::$app->getMutex()->isAcquired('commerceRefundTransaction:999999'));
    }

    public function refundTransactionRejectsNegativeAmountsDataProvider(): array
    {
        return [
            'just below zero' => [-0.01],
            'negative full amount' => [-100.0],
        ];
    }
}

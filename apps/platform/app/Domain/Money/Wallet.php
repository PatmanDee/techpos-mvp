<?php

namespace App\Domain\Money;

use Brick\Money\Exception\MoneyMismatchException;
use Brick\Money\Money;

/**
 * The store credit wallet (WAL-01 to WAL-03, ADR 0032). Mirrored by
 * `walletBalances`, `walletSpendable` and `refundToWallet` in @pos/core
 * and checked against test-vectors/wallet.json.
 *
 * A customer has one balance per currency: the exact sum of their entries
 * in that currency. Nothing is ever converted, so no stored amount or rate
 * is recomputed (ADR 0002). Spending in another currency is an ordinary
 * wallet tender in the wallet's currency, with its own stored rate.
 */
final class Wallet
{
    /**
     * WAL-01: each currency's balance, by currency code. A currency whose
     * entries net to zero is kept, at zero; a balance may be below zero
     * when two tills spent the same credit offline (ADR 0032 part 4).
     *
     * @param  iterable<Money>  $entries  Credits above zero, debits below.
     * @return list<Money>
     */
    public static function balances(iterable $entries): array
    {
        /** @var array<string, Money> $balances */
        $balances = [];

        foreach ($entries as $entry) {
            $currency = $entry->getCurrency()->getCurrencyCode();
            $balances[$currency] = isset($balances[$currency]) ? $balances[$currency]->plus($entry) : $entry;
        }

        ksort($balances, SORT_STRING);

        return array_values($balances);
    }

    /**
     * What a till may take from one currency of a wallet: the balance it
     * last synced, plus its own entries not uploaded yet (spends below
     * zero, credits above). Never below zero.
     *
     * @param  iterable<Money>  $pending
     */
    public static function spendable(Money $synced, iterable $pending): Money
    {
        $total = $synced;

        foreach ($pending as $entry) {
            $total = self::plus($total, $entry, 'A wallet is spent in one currency at a time.');
        }

        return $total->isNegative() ? Money::zero($total->getCurrency()) : $total;
    }

    /**
     * WAL-03, ADR 0032 part 3: how much of a refund goes back to the wallet
     * before any other way, so store credit is never turned into cash by
     * buying and refunding. It is what the wallet paid for the sale, less
     * what earlier refunds already put back, and never more than is owed
     * now. All in the sale currency, at the stored converted amounts.
     */
    public static function refundToWallet(Money $owed, Money $walletPaid, Money $walletRefunded): Money
    {
        if ($owed->isNegative()) {
            throw new MoneyRuleViolation('What is owed cannot be below zero.');
        }

        $left = self::plus($walletPaid, $walletRefunded->negated(), 'A refund goes back in the sale currency.');

        if ($left->isNegative()) {
            return Money::zero($owed->getCurrency());
        }

        self::plus($owed, $left, 'A refund goes back in the sale currency.');

        return $left->isLessThan($owed) ? $left : $owed;
    }

    private static function plus(Money $a, Money $b, string $mismatch): Money
    {
        try {
            return $a->plus($b);
        } catch (MoneyMismatchException) {
            throw new MoneyRuleViolation($mismatch);
        }
    }
}

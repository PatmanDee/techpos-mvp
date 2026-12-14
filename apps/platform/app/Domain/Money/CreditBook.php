<?php

namespace App\Domain\Money;

use Brick\Money\Exception\MoneyMismatchException;
use Brick\Money\Money;

/**
 * The credit book (CRD-01 to CRD-03, CRD-06, ADR 0033). Mirrored by
 * `creditBalance`, `creditAvailable`, `creditExceeds`, `creditAging` and
 * `refundToAccount` in @pos/core and checked against
 * test-vectors/credit-book.json.
 *
 * A customer's account has one currency. An entry in it is above zero when
 * it adds to what they owe (a sale on account, an opening balance) and
 * below zero when it takes away (a payment, a refund, a void). An amount in
 * another currency is converted once, when its entry is written, at the
 * stored rate (ADR 0002), never here.
 */
final class CreditBook
{
    /**
     * CRD-01: what the customer owes; below zero when they are in credit.
     *
     * @param  iterable<Money>  $entries
     */
    public static function balance(string $currency, iterable $entries): Money
    {
        $total = Money::zero($currency);

        foreach ($entries as $entry) {
            $total = self::plus($total, $entry);
        }

        return $total;
    }

    /**
     * CRD-02: how much more a till may put on the account without a
     * manager: the limit, less the balance it last synced and its own
     * entries still waiting to upload. Never below zero.
     *
     * @param  iterable<Money>  $pending
     */
    public static function available(Money $limit, Money $synced, iterable $pending): Money
    {
        $owed = self::plus($synced, self::balance($synced->getCurrency()->getCurrencyCode(), $pending));
        $left = self::plus($limit, $owed->negated());

        return $left->isNegative() ? Money::zero($limit->getCurrency()) : $left;
    }

    /**
     * CRD-02, ADR 0006: a balance over the limit is flagged, never refused.
     */
    public static function exceeds(Money $balance, Money $limit): bool
    {
        return self::plus($balance, $limit->negated())->isPositive();
    }

    /**
     * CRD-06: what is still owed by age. Payments and other credits clear
     * the oldest charges first, whatever their own dates; what is left of
     * each charge falls in 0–30, 31–60, 61–90 or 90+ days. Two charges of
     * the same age clear in the order given.
     *
     * @param  list<array{amount: Money, age_days: int, overdue: bool}>  $entries  Ages in whole Harare days.
     * @return array{days_0_30: Money, days_31_60: Money, days_61_90: Money, days_90_plus: Money, overdue: Money, unapplied: Money}
     */
    public static function aging(string $currency, array $entries): array
    {
        $zero = Money::zero($currency);
        $credit = $zero;
        $charges = [];

        foreach ($entries as $at => $entry) {
            self::plus($zero, $entry['amount']);

            if ($entry['amount']->isNegative()) {
                $credit = $credit->minus($entry['amount']);
            } elseif ($entry['amount']->isPositive()) {
                $charges[] = [...$entry, 'at' => $at];
            }
        }

        usort($charges, fn (array $a, array $b): int => [$b['age_days'], $a['at']] <=> [$a['age_days'], $b['at']]);

        $buckets = ['days_0_30' => $zero, 'days_31_60' => $zero, 'days_61_90' => $zero, 'days_90_plus' => $zero];
        $overdue = $zero;

        foreach ($charges as $charge) {
            $cleared = $credit->isLessThan($charge['amount']) ? $credit : $charge['amount'];
            $open = $charge['amount']->minus($cleared);
            $credit = $credit->minus($cleared);
            $bucket = match (true) {
                $charge['age_days'] > 90 => 'days_90_plus',
                $charge['age_days'] > 60 => 'days_61_90',
                $charge['age_days'] > 30 => 'days_31_60',
                default => 'days_0_30',
            };
            $buckets[$bucket] = $buckets[$bucket]->plus($open);
            $overdue = $charge['overdue'] ? $overdue->plus($open) : $overdue;
        }

        return [...$buckets, 'overdue' => $overdue, 'unapplied' => $credit];
    }

    /**
     * CRD-03, ADR 0033: how much of a refund goes back to the account
     * first: what the account paid for the sale, less what earlier refunds
     * put back, never more than is owed now. In the sale currency.
     */
    public static function refundToAccount(Money $owed, Money $accountPaid, Money $accountRefunded): Money
    {
        return ReturnFirst::amount($owed, $accountPaid, $accountRefunded);
    }

    private static function plus(Money $a, Money $b): Money
    {
        try {
            return $a->plus($b);
        } catch (MoneyMismatchException) {
            throw new MoneyRuleViolation('An account is kept in one currency.');
        }
    }
}

<?php

namespace App\Domain\Money;

use Brick\Money\Money;

/**
 * The sale balance invariant (ADR 0002), checked on the device and again on
 * the server when a sale is uploaded:
 *
 *   sum(tenders converted) - sum(change converted) = total + rounding
 *
 * All amounts are in the sale currency.
 */
final class Balance
{
    /**
     * @param  list<Money>  $tenders
     * @param  list<Money>  $change
     */
    public static function isBalanced(Money $total, array $tenders, array $change, Money $rounding): bool
    {
        $net = Money::zero($total->getCurrency());

        foreach ($tenders as $tender) {
            $net = $net->plus($tender);
        }

        foreach ($change as $part) {
            $net = $net->minus($part);
        }

        return $net->isEqualTo($total->plus($rounding));
    }

    /**
     * The refund invariant (ADR 0009, ADR 0026): what the customer was owed
     * equals the payouts converted plus the rounding line.
     *
     *   owed = sum(payouts converted) + rounding
     *
     * @param  list<Money>  $payouts
     */
    public static function isPaidOut(Money $owed, array $payouts, Money $rounding): bool
    {
        $paid = $rounding;

        foreach ($payouts as $payout) {
            $paid = $paid->plus($payout);
        }

        return $paid->isEqualTo($owed);
    }
}

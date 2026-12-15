<?php

namespace App\Domain\Money;

use Brick\Money\Exception\MoneyMismatchException;
use Brick\Money\Money;

/**
 * Cash-up for a till's shift (SHF-01, SHF-02, SHF-04 to SHF-07, SHF-09,
 * ADR 0034). Mirrored by `cashCounted`, `cashExpected`, `cashVariance`,
 * `overThreshold` and `byMethod` in @pos/core and checked against
 * test-vectors/cash-up.json.
 *
 * Every amount stays in its own currency: a drawer holds US dollars, ZiG
 * and rand side by side, and nothing is converted (ADR 0002). Lists come
 * back sorted by currency code.
 */
final class CashUp
{
    /**
     * SHF-05: what was counted per currency, each note or coin times how
     * many. A loose amount is one line of quantity 1. A currency counted
     * as none is kept, at zero.
     *
     * @param  iterable<array{0: Money, 1: int}>  $lines  Denomination and how many.
     * @return list<Money>
     */
    public static function counted(iterable $lines): array
    {
        $amounts = [];

        foreach ($lines as [$denomination, $quantity]) {
            if (! $denomination->isPositive()) {
                throw new MoneyRuleViolation('A note or coin is worth more than nothing.');
            }

            if ($quantity < 0) {
                throw new MoneyRuleViolation('A count is never below zero.');
            }

            $amounts[] = $denomination->multipliedBy($quantity);
        }

        return self::byCurrency($amounts);
    }

    /**
     * SHF-01, SHF-02, SHF-04: what should be in the drawer per currency:
     * the opening float plus every movement (sales and payments in,
     * refunds, pay-outs and drops out). It may be below zero; that is
     * shown, never hidden.
     *
     * @param  iterable<Money>  $float
     * @param  iterable<Money>  $movements  Into the drawer above zero, out below.
     * @return list<Money>
     */
    public static function expected(iterable $float, iterable $movements): array
    {
        $all = [];

        foreach ([$float, $movements] as $list) {
            foreach ($list as $amount) {
                $all[] = $amount;
            }
        }

        return self::byCurrency($all);
    }

    /**
     * SHF-06: counted less expected, per currency in either list. Short is
     * below zero, over is above.
     *
     * @param  iterable<Money>  $counted
     * @param  iterable<Money>  $expected
     * @return list<Money>
     */
    public static function variance(iterable $counted, iterable $expected): array
    {
        $all = [];

        foreach ($counted as $amount) {
            $all[] = $amount;
        }

        foreach ($expected as $amount) {
            $all[] = $amount->negated();
        }

        return self::byCurrency($all);
    }

    /**
     * SHF-07: whether a difference needs a manager's approval and a
     * reason: short or over by strictly more than the threshold.
     */
    public static function overThreshold(Money $variance, Money $threshold): bool
    {
        if ($threshold->isNegative()) {
            throw new MoneyRuleViolation('A variance threshold is never below zero.');
        }

        try {
            return $variance->abs()->isGreaterThan($threshold);
        } catch (MoneyMismatchException) {
            throw new MoneyRuleViolation('A variance is compared with the threshold of its own currency.');
        }
    }

    /**
     * SHF-09: totals of the other ways of paying, per method and currency,
     * sorted by method then currency. A method that nets to zero is kept.
     *
     * @param  iterable<array{0: string, 1: Money}>  $tenders  Method and amount; refunds below zero.
     * @return list<array{0: string, 1: Money}>
     */
    public static function byMethod(iterable $tenders): array
    {
        /** @var array<string, array{0: string, 1: Money}> $totals */
        $totals = [];

        foreach ($tenders as [$method, $amount]) {
            $key = $method."\0".$amount->getCurrency()->getCurrencyCode();
            $totals[$key] = [$method, isset($totals[$key]) ? $totals[$key][1]->plus($amount) : $amount];
        }

        ksort($totals, SORT_STRING);

        return array_values($totals);
    }

    /**
     * @param  list<Money>  $amounts
     * @return list<Money>
     */
    private static function byCurrency(array $amounts): array
    {
        /** @var array<string, Money> $totals */
        $totals = [];

        foreach ($amounts as $amount) {
            $code = $amount->getCurrency()->getCurrencyCode();
            $totals[$code] = isset($totals[$code]) ? $totals[$code]->plus($amount) : $amount;
        }

        ksort($totals, SORT_STRING);

        return array_values($totals);
    }
}

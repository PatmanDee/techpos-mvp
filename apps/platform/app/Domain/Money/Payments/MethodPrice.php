<?php

namespace App\Domain\Money\Payments;

use App\Domain\Money\Allocation;
use App\Domain\Money\Rounding;
use Brick\Money\Money;
use InvalidArgumentException;

/**
 * Price per payment method (CUR-09, ADR 0002).
 */
final class MethodPrice
{
    /**
     * The adjustment for the portion of the sale paid by one method:
     * positive for a surcharge, negative for a discount (never more than the
     * portion). It is stored as its own tax-inclusive sale line.
     */
    public static function adjustmentFor(Money $portion, MethodPriceRule $rule): Money
    {
        $fixed = $rule->fixed ?? Money::zero($portion->getCurrency());

        if (! $fixed->getCurrency()->isEqualTo($portion->getCurrency())) {
            throw new InvalidArgumentException('A fixed method price must be in the sale currency.');
        }

        $amount = Rounding::toMinor(
            Rounding::exact($portion)->multipliedBy($rule->percent)->dividedBy(100),
            $portion->getCurrency(),
        )->plus($fixed);

        if (! $rule->isDiscount) {
            return $amount;
        }

        return ($amount->isGreaterThan($portion) ? $portion : $amount)->negated();
    }

    /**
     * What one tender pays towards the balance, with its method price. The
     * portion is the largest part of the balance, up to all of it, whose
     * price with the adjustment does not exceed what was paid. A tender that
     * pays more (cash) pays all of the balance; the rest is change. A tender
     * that cannot cover even the smallest portion pays none and carries no
     * adjustment. Mirrors methodPortion in @pos/core.
     *
     * @param  Money  $paid  The tender in the sale currency.
     * @param  Money  $remaining  The balance before this tender, in the sale currency.
     */
    public static function portionPaidBy(Money $paid, Money $remaining, MethodPriceRule $rule): MethodPortion
    {
        if (! $paid->getCurrency()->isEqualTo($remaining->getCurrency())) {
            throw new InvalidArgumentException('A tender and the balance must be in the sale currency.');
        }

        $currency = $paid->getCurrency();
        $fits = fn (int $portion): bool => ! Money::ofMinor($portion, $currency)
            ->plus(self::adjustmentFor(Money::ofMinor($portion, $currency), $rule))
            ->isGreaterThan($paid);

        // The price of a portion never falls as the portion grows, so the
        // largest portion that fits is found by halving.
        $low = 0;
        $high = $remaining->getMinorAmount()->toInt();

        while ($low < $high) {
            // Rounding the middle up keeps the search moving; +2 would too.
            $middle = $low + intdiv($high - $low + 1, 2); // @pest-mutate-ignore: IncrementInteger

            if ($fits($middle)) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        $portion = Money::ofMinor($low, $currency);

        return new MethodPortion(
            $portion,
            $low === 0 ? Money::zero($currency) : self::adjustmentFor($portion, $rule),
        );
    }

    /**
     * A method discount as sale lines (CUR-09, ADR 0025): one negative,
     * tax-inclusive line per VAT category the sale has, sharing the discount
     * in proportion to what the customer pays in each (largest remainder,
     * ties to the first category sold). A category whose share is nothing
     * gets no line.
     *
     * @param  Money  $discount  The method's adjustment: zero or negative.
     * @param  list<array{0: string, 1: Money}>  $lines  Each item line's VAT category and total, in sale order.
     * @return list<array{0: string, 1: Money}>
     */
    public static function discountLines(Money $discount, array $lines): array
    {
        if ($discount->isPositive()) {
            throw new InvalidArgumentException('A method discount cannot be positive.');
        }

        if ($discount->isZero() || $lines === []) {
            return [];
        }

        /** @var array<string, Money> $totals */
        $totals = [];

        foreach ($lines as [$code, $total]) {
            if (! $total->getCurrency()->isEqualTo($discount->getCurrency())) {
                throw new InvalidArgumentException('A method discount and the lines must be in one currency.');
            }

            $totals[$code] = isset($totals[$code]) ? $totals[$code]->plus($total) : $total;
        }

        $codes = array_map(strval(...), array_keys($totals));
        $shares = Allocation::largestRemainder(
            $discount,
            array_map(fn (Money $m) => $m->getMinorAmount(), array_values($totals)),
        );

        $result = [];

        foreach ($codes as $i => $code) {
            if (! $shares[$i]->isZero()) {
                $result[] = [$code, $shares[$i]];
            }
        }

        return $result;
    }
}

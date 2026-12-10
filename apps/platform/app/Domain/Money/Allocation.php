<?php

namespace App\Domain\Money;

use Brick\Math\BigInteger;
use Brick\Math\BigNumber;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Brick\Money\Money;
use InvalidArgumentException;

/**
 * Splits an amount across parts so the parts always add up exactly
 * (ADR 0002): cart discounts across lines, category tax across lines.
 */
final class Allocation
{
    /**
     * Largest-remainder method: each part gets the floor of its exact share;
     * the leftover minor units go one each to the parts with the largest
     * fractional remainders (ties to the earliest part). Zero weights get
     * nothing unless every weight is zero, in which case the split is equal.
     * A weight may be negative (a method discount line in a tax group,
     * ADR 0025) and then gets a negative share, as long as the weights do
     * not add up to zero.
     *
     * @param  list<BigNumber|int|string>  $weights
     * @return list<Money> One part per weight, in the same order.
     */
    public static function largestRemainder(Money $total, array $weights): array
    {
        if ($weights === []) {
            throw new InvalidArgumentException('Cannot allocate across zero parts.');
        }

        $weights = array_map(fn (BigNumber|int|string $w): BigRational => BigRational::of($w), $weights);

        $sum = BigRational::sum(...$weights);
        $allZero = array_filter($weights, fn (BigRational $w): bool => ! $w->isZero()) === [];

        if ($allZero) {
            $weights = array_fill(0, count($weights), BigRational::one());
            $sum = BigRational::of(count($weights));
        } elseif ($sum->isZero()) {
            throw new InvalidArgumentException('Allocation weights with mixed signs must not add up to zero.');
        } elseif ($sum->isNegative()) {
            // Shares depend on weight / sum only, so flipping both changes nothing.
            $weights = array_map(fn (BigRational $w): BigRational => $w->negated(), $weights);
            $sum = $sum->negated();
        }

        $sign = $total->isNegative() ? -1 : 1;
        $totalMinor = $total->getMinorAmount()->toBigInteger()->abs();

        $shares = [];
        $remainders = [];

        foreach ($weights as $i => $weight) {
            $exact = $weight->multipliedBy($totalMinor)->dividedBy($sum);
            $floor = $exact->toScale(0, RoundingMode::Floor)->toBigInteger();
            $shares[$i] = $floor;
            $remainders[$i] = $exact->minus($floor);
        }

        $leftover = $totalMinor->minus(BigInteger::sum(...$shares))->toInt();

        $order = array_keys($remainders);
        usort($order, fn (int $a, int $b): int => $remainders[$b]->compareTo($remainders[$a]) ?: $a <=> $b);

        foreach (array_slice($order, 0, $leftover) as $i) {
            $shares[$i] = $shares[$i]->plus(1);
        }

        ksort($shares);

        return array_values(array_map(
            fn (BigInteger $minor): Money => Money::ofMinor($minor->multipliedBy($sign), $total->getCurrency()),
            $shares,
        ));
    }
}

<?php

namespace App\Domain\Money;

use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\Exception\MathException;
use Brick\Money\Money;

/**
 * What stock is worth at its unit cost (INV-07, ADR 0027): quantity times
 * cost, rounded half up once. Costs are kept in the base currency, so every
 * line must be in the currency asked for. Quantities are decimal strings in
 * base units and may be below zero (stock sold that was never recorded in).
 */
final class StockValue
{
    public static function of(string|BigDecimal $quantity, Money $unitCost): Money
    {
        return Rounding::toMinor(self::exact($quantity, $unitCost), $unitCost->getCurrency());
    }

    /**
     * The exact sum of every line, rounded once: an adjustment's value,
     * which is below zero when it takes stock out.
     *
     * @param  iterable<array{0: string|BigDecimal, 1: Money}>  $lines
     */
    public static function total(iterable $lines, string $currency): Money
    {
        return self::sum($lines, $currency, false);
    }

    /**
     * The value of the stock held: like total(), counting only quantities
     * above zero, so stock below zero never makes a shop look poorer.
     *
     * @param  iterable<array{0: string|BigDecimal, 1: Money}>  $lines
     */
    public static function onHand(iterable $lines, string $currency): Money
    {
        return self::sum($lines, $currency, true);
    }

    /**
     * A count's differences (CNT-06, ADR 0029): each line is a signed
     * difference in base units at its unit cost. Gains, losses and the net
     * are each the exact sum of their lines, rounded once.
     *
     * @param  iterable<array{0: string|BigDecimal, 1: Money}>  $lines
     */
    public static function variances(iterable $lines, string $currency): StockVariances
    {
        $gains = BigRational::zero();
        $losses = BigRational::zero();

        foreach ($lines as [$quantity, $unitCost]) {
            self::checkCurrency($unitCost, $currency);
            $value = self::exact($quantity, $unitCost);

            if ($value->isPositive()) {
                $gains = $gains->plus($value);
            } else {
                $losses = $losses->plus($value);
            }
        }

        return new StockVariances(
            Rounding::toMinor($gains, $currency),
            Rounding::toMinor($losses, $currency),
            Rounding::toMinor($gains->plus($losses), $currency),
        );
    }

    /**
     * @param  iterable<array{0: string|BigDecimal, 1: Money}>  $lines
     */
    private static function sum(iterable $lines, string $currency, bool $heldOnly): Money
    {
        $sum = BigRational::zero();

        foreach ($lines as [$quantity, $unitCost]) {
            self::checkCurrency($unitCost, $currency);

            $value = self::exact($quantity, $unitCost);

            if (! $heldOnly || $value->isPositive()) {
                $sum = $sum->plus($value);
            }
        }

        return Rounding::toMinor($sum, $currency);
    }

    private static function checkCurrency(Money $unitCost, string $currency): void
    {
        if ($unitCost->getCurrency()->getCurrencyCode() !== $currency) {
            throw new MoneyRuleViolation('Stock is valued in the currency its costs are kept in.');
        }
    }

    private static function exact(string|BigDecimal $quantity, Money $unitCost): BigRational
    {
        try {
            $units = BigDecimal::of($quantity);
        } catch (MathException) {
            throw new MoneyRuleViolation('A stock quantity must be a decimal number.');
        }

        return Rounding::exact($unitCost)->multipliedBy($units);
    }
}

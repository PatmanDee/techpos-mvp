<?php

namespace App\Domain\Money;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Money\Money;

/**
 * What a goods-received line cost (SUP-03, ADR 0028). The line total in the
 * supplier's currency is quantity x cost per purchase unit, rounded half up
 * once, as the invoice shows it; that total is converted to the base
 * currency through the stored rate, rounded once; the cost per base unit
 * (on the stock movement) is the base total over the units, rounded once.
 * Weighted average cost works from the base total, never the rounded unit
 * cost. Cases are in /test-vectors/purchase-costs.json.
 */
final class PurchaseCost
{
    public static function lineTotal(string|BigDecimal $quantity, Money $unitCost): Money
    {
        $quantity = self::quantity($quantity);

        if (! $quantity->isPositive()) {
            throw new MoneyRuleViolation('A received quantity must be above zero.');
        }

        if ($unitCost->isNegative()) {
            throw new MoneyRuleViolation('A cost cannot be below zero.');
        }

        return Rounding::toMinor(Rounding::exact($unitCost)->multipliedBy($quantity), $unitCost->getCurrency());
    }

    public static function inBase(Money $total, ExchangeRates $rates): Money
    {
        if (! $rates->supports($total->getCurrency())) {
            throw new MoneyRuleViolation('There is no rate for this currency.');
        }

        return $rates->convert($total, $rates->base);
    }

    public static function perUnit(Money $total, string|BigDecimal $units): Money
    {
        $units = self::quantity($units);

        if (! $units->isPositive()) {
            throw new MoneyRuleViolation('A cost per unit needs units above zero.');
        }

        return Rounding::toMinor(Rounding::exact($total)->dividedBy($units), $total->getCurrency());
    }

    /**
     * A receipt's total: the sum of its line totals, all in one currency.
     *
     * @param  iterable<Money>  $totals
     */
    public static function total(iterable $totals, string $currency): Money
    {
        $sum = Money::zero($currency);

        foreach ($totals as $total) {
            if ($total->getCurrency()->getCurrencyCode() !== $currency) {
                throw new MoneyRuleViolation('Every line of a receipt is in its currency.');
            }

            $sum = $sum->plus($total);
        }

        return $sum;
    }

    private static function quantity(string|BigDecimal $quantity): BigDecimal
    {
        try {
            return BigDecimal::of($quantity);
        } catch (MathException) {
            throw new MoneyRuleViolation('A stock quantity must be a decimal number.');
        }
    }
}

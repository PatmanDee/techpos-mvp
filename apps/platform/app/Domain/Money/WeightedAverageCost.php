<?php

namespace App\Domain\Money;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Money\Money;

/**
 * Inventory valuation at weighted average cost (INV-07, SUP-04, ADR 0028).
 * Costs are per base unit in the base currency. A received line comes in
 * as its total value, not a unit cost, so nothing is rounded before the
 * average: the new cost is rounded half up once. Cases are in
 * /test-vectors/weighted-average-cost.json.
 */
final class WeightedAverageCost
{
    /**
     * The unit cost after receiving stock:
     * (on hand x current cost + received value) / (on hand + received).
     * When nothing is on hand (or stock is below zero after offline
     * overselling), or no cost is known yet, the received value per unit
     * becomes the cost (ADR 0009).
     */
    public static function afterReceipt(
        string|BigDecimal $onHand,
        ?Money $currentUnitCost,
        string|BigDecimal $received,
        Money $receivedValue,
    ): Money {
        [$onHand, $received] = self::checked($onHand, $currentUnitCost, $received, $receivedValue);
        $currency = $receivedValue->getCurrency();

        if ($currentUnitCost === null || ! $onHand->isPositive()) {
            return Rounding::toMinor(Rounding::exact($receivedValue)->dividedBy($received), $currency);
        }

        $value = Rounding::exact($currentUnitCost)->multipliedBy($onHand)->plus(Rounding::exact($receivedValue));

        return Rounding::toMinor($value->dividedBy($onHand->plus($received)), $currency);
    }

    /**
     * The unit cost after a receipt's line is reversed, taking its value
     * back out of the average:
     * (on hand x current cost - reversed value) / (on hand - reversed).
     * The cost stays as it is when nothing would be left on hand, or when
     * what is left would be worth less than nothing (the cost was changed
     * by hand, or the stock sold, since). An unknown cost stays unknown.
     */
    public static function afterReversal(
        string|BigDecimal $onHand,
        ?Money $currentUnitCost,
        string|BigDecimal $reversed,
        Money $reversedValue,
    ): ?Money {
        [$onHand, $reversed] = self::checked($onHand, $currentUnitCost, $reversed, $reversedValue);

        if ($currentUnitCost === null) {
            return null;
        }

        $remaining = $onHand->minus($reversed);
        $value = Rounding::exact($currentUnitCost)->multipliedBy($onHand)->minus(Rounding::exact($reversedValue));

        if (! $remaining->isPositive() || $value->isNegative()) {
            return $currentUnitCost;
        }

        return Rounding::toMinor($value->dividedBy($remaining), $currentUnitCost->getCurrency());
    }

    /**
     * @return array{0: BigDecimal, 1: BigDecimal}
     */
    private static function checked(string|BigDecimal $onHand, ?Money $currentUnitCost, string|BigDecimal $moved, Money $movedValue): array
    {
        try {
            $onHand = BigDecimal::of($onHand);
            $moved = BigDecimal::of($moved);
        } catch (MathException) {
            throw new MoneyRuleViolation('A stock quantity must be a decimal number.');
        }

        if (! $moved->isPositive()) {
            throw new MoneyRuleViolation('The quantity received or reversed must be above zero.');
        }

        if ($movedValue->isNegative()) {
            throw new MoneyRuleViolation('A received value cannot be below zero.');
        }

        if ($currentUnitCost !== null && ! $currentUnitCost->getCurrency()->isEqualTo($movedValue->getCurrency())) {
            throw new MoneyRuleViolation('Costs must be in the same currency.');
        }

        return [$onHand, $moved];
    }
}

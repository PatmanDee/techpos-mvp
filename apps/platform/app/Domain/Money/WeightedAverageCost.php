<?php

namespace App\Domain\Money;

use Brick\Math\BigDecimal;
use Brick\Money\Money;
use InvalidArgumentException;

/**
 * Inventory valuation at weighted average cost (INV-07, SUP-04).
 */
final class WeightedAverageCost
{
    /**
     * The unit cost after receiving stock:
     * (on hand x current cost + received x received cost) / (on hand + received),
     * rounded half up. When nothing is on hand (or stock is negative after
     * offline overselling), the received cost becomes the new cost.
     */
    public static function afterReceipt(
        string|BigDecimal $onHand,
        Money $currentUnitCost,
        string|BigDecimal $received,
        Money $receivedUnitCost,
    ): Money {
        $onHand = BigDecimal::of($onHand);
        $received = BigDecimal::of($received);

        if (! $received->isPositive()) {
            throw new InvalidArgumentException('The received quantity must be positive.');
        }

        if (! $currentUnitCost->getCurrency()->isEqualTo($receivedUnitCost->getCurrency())) {
            throw new InvalidArgumentException('Costs must be in the same currency.');
        }

        if (! $onHand->isPositive()) {
            return $receivedUnitCost;
        }

        $value = Rounding::exact($currentUnitCost)->multipliedBy($onHand)
            ->plus(Rounding::exact($receivedUnitCost)->multipliedBy($received));

        return Rounding::toMinor($value->dividedBy($onHand->plus($received)), $receivedUnitCost->getCurrency());
    }
}

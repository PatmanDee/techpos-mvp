<?php

namespace App\Domain\Money\Payments;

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
}

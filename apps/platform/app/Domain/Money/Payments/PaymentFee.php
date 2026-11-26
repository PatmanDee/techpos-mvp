<?php

namespace App\Domain\Money\Payments;

use App\Domain\Money\Rounding;
use Brick\Money\Money;
use InvalidArgumentException;

/**
 * Payment fees (PAY-12): calculated and stored on each electronic tender,
 * in the tender's currency, and subtracted in the profit view (EXP-03).
 */
final class PaymentFee
{
    public static function for(Money $tender, FeeRule $rule): Money
    {
        $fixed = $rule->fixed ?? Money::zero($tender->getCurrency());

        if (! $fixed->getCurrency()->isEqualTo($tender->getCurrency())) {
            throw new InvalidArgumentException('A fixed fee must be in the tender currency.');
        }

        return Rounding::toMinor(
            Rounding::exact($tender)->multipliedBy($rule->percent)->dividedBy(100),
            $tender->getCurrency(),
        )->plus($fixed);
    }
}

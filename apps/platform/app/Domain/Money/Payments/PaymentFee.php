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

    /**
     * Several fees on one tender, such as IMTT and the provider's fee
     * (ADR 0019): each is worked out and rounded on its own, so each part
     * matches the line on its own statement, then they are added.
     *
     * @param  list<FeeRule>  $rules
     */
    public static function breakdown(Money $tender, array $rules): FeeBreakdown
    {
        $parts = array_map(fn (FeeRule $rule): Money => self::for($tender, $rule), $rules);
        $total = Money::zero($tender->getCurrency());

        foreach ($parts as $part) {
            $total = $total->plus($part);
        }

        return new FeeBreakdown($parts, $total);
    }
}

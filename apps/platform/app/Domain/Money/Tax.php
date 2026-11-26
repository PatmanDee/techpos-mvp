<?php

namespace App\Domain\Money;

use Brick\Math\BigDecimal;
use Brick\Money\Money;
use InvalidArgumentException;

/**
 * Tax arithmetic (TAX-04). Rates are percentages, e.g. "15.5" (TAX-06).
 *
 * Tax is calculated per tax category on the receipt total and then
 * allocated to lines (ADR 0002); see CartCalculator.
 */
final class Tax
{
    /**
     * Tax contained in a tax-inclusive amount: gross * r / (100 + r).
     */
    public static function includedIn(Money $gross, BigDecimal|string $ratePercent): Money
    {
        $rate = self::validRate($ratePercent);

        return Rounding::toMinor(
            Rounding::exact($gross)->multipliedBy($rate)->dividedBy($rate->plus(100)),
            $gross->getCurrency(),
        );
    }

    /**
     * Tax to add on top of a tax-exclusive amount: net * r / 100.
     */
    public static function addedTo(Money $net, BigDecimal|string $ratePercent): Money
    {
        $rate = self::validRate($ratePercent);

        return Rounding::toMinor(
            Rounding::exact($net)->multipliedBy($rate)->dividedBy(100),
            $net->getCurrency(),
        );
    }

    private static function validRate(BigDecimal|string $ratePercent): BigDecimal
    {
        $rate = BigDecimal::of($ratePercent);

        if ($rate->isNegative()) {
            throw new InvalidArgumentException('A tax rate cannot be negative.');
        }

        return $rate;
    }
}

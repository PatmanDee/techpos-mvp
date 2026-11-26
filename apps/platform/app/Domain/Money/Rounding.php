<?php

namespace App\Domain\Money;

use Brick\Math\BigNumber;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Brick\Money\Currency;
use Brick\Money\Money;
use InvalidArgumentException;

/**
 * The only place money is rounded (ADR 0002, CUR-05).
 *
 * Callers compute exact values (BigRational) and round once, here.
 */
final class Rounding
{
    /** Rounding for conversion, tax, fees and quantities: half up (away from zero on a tie). */
    public const RoundingMode MODE = RoundingMode::HalfUp;

    /**
     * Rounds an exact amount, in major units, to the currency's minor unit.
     */
    public static function toMinor(BigNumber $amount, Currency|string $currency): Money
    {
        $currency = is_string($currency) ? Currency::of($currency) : $currency;

        return Money::of(
            $amount->toBigRational()->toScale($currency->getDefaultFractionDigits(), self::MODE),
            $currency,
        );
    }

    /**
     * Rounds an exact amount, in major units of the increment's currency, to a
     * whole multiple of the increment: a smallest cash denomination for
     * change, or a price rounding step such as 0.05.
     */
    public static function toIncrement(BigNumber $amount, Money $increment, RoundingDirection $direction): Money
    {
        if (! $increment->isPositive()) {
            throw new InvalidArgumentException('A rounding increment must be positive.');
        }

        $steps = $amount->toBigRational()
            ->dividedBy($increment->getAmount())
            ->toScale(0, match ($direction) {
                RoundingDirection::Up => RoundingMode::Ceiling,
                RoundingDirection::Down => RoundingMode::Floor,
                RoundingDirection::Nearest => self::MODE,
            });

        return $increment->multipliedBy($steps);
    }

    /**
     * The exact value of a money amount, for calculations that round later.
     */
    public static function exact(Money $money): BigRational
    {
        return $money->getAmount()->toBigRational();
    }
}

<?php

namespace App\Domain\Money\Cart;

use App\Domain\Money\Rounding;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use InvalidArgumentException;

/**
 * A line or cart discount: a percentage or a fixed amount (POS-05).
 * Whether a discount is within a role's maximum is withinLimit.
 */
final readonly class Discount
{
    private function __construct(
        private ?BigDecimal $percent,
        private ?Money $fixed,
    ) {}

    public static function percent(string|BigDecimal $percent): self
    {
        $percent = BigDecimal::of($percent);

        if ($percent->isNegative() || $percent->isGreaterThan(100)) {
            throw new InvalidArgumentException('A discount percentage must be between 0 and 100.');
        }

        return new self($percent, null);
    }

    public static function fixed(Money $amount): self
    {
        if ($amount->isNegative()) {
            throw new InvalidArgumentException('A discount amount cannot be negative.');
        }

        return new self(null, $amount);
    }

    /**
     * The discount on a base amount: a percentage rounds half up; a fixed
     * amount is capped at the base so a total never goes negative.
     */
    public function amountOf(Money $base): Money
    {
        if ($this->percent !== null) {
            return Rounding::toMinor(
                Rounding::exact($base)->multipliedBy($this->percent)->dividedBy(100),
                $base->getCurrency(),
            );
        }

        $fixed = $this->fixed ?? Money::zero($base->getCurrency());

        if (! $fixed->getCurrency()->isEqualTo($base->getCurrency())) {
            throw new InvalidArgumentException('A fixed discount must be in the sale currency.');
        }

        return $fixed->isGreaterThan($base) ? $base : $fixed;
    }

    /**
     * Whether a discount is within a role's maximum (POS-05, EMP-05):
     * discount x 100 <= base x max percent, compared exactly. Above it, the
     * till asks for a manager PIN and the server flags a sale without one.
     */
    public static function withinLimit(Money $discount, Money $base, string|BigDecimal $maxPercent): bool
    {
        if (! $discount->getCurrency()->isEqualTo($base->getCurrency())) {
            throw new InvalidArgumentException('A discount and its base must be in one currency.');
        }

        return Rounding::exact($discount)->multipliedBy(100)
            ->isLessThanOrEqualTo(Rounding::exact($base)->multipliedBy(BigDecimal::of($maxPercent)));
    }
}

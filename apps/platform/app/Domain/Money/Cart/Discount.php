<?php

namespace App\Domain\Money\Cart;

use App\Domain\Money\Rounding;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use InvalidArgumentException;

/**
 * A line or cart discount: a percentage or a fixed amount (POS-05).
 * The per-role maximum is a permission check, not a money rule.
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
}

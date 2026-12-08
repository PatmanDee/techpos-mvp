<?php

namespace App\Domain\Money;

use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Money\Money;
use InvalidArgumentException;

/**
 * A bulk price change (PRD-14, ADR 0021): raise or lower a price by a
 * percentage or by an amount in its currency, rounded once to a step in a
 * direction. Cases in test-vectors/price-adjustments.json. Server only:
 * tills never bulk edit.
 */
final readonly class PriceAdjustment
{
    private function __construct(
        public ?BigDecimal $percent,
        public ?Money $amount,
    ) {}

    /**
     * A percentage up (5) or down (-5). Lowering by 100% or more is allowed
     * here and leaves every price unchanged (applyTo gives null).
     */
    public static function percent(string|BigDecimal $percent): self
    {
        return new self(BigDecimal::of($percent), null);
    }

    /**
     * An amount up (positive) or down (negative), in the price's currency.
     */
    public static function amount(Money $amount): self
    {
        return new self(null, $amount);
    }

    /**
     * The new price, rounded to the step in its direction. Null when the
     * change would take a price to zero or below: such a price is left as
     * it is. A free item stays free under a percentage, and a result above
     * zero never rounds to free: it is at least one step.
     */
    public function applyTo(Money $price, PriceStep $step): ?Money
    {
        if (! $price->getCurrency()->isEqualTo($step->step->getCurrency())) {
            throw new InvalidArgumentException('A price step must be in the price\'s currency.');
        }

        $exact = $this->exactResult($price);

        if ($price->isZero() && $this->percent !== null) {
            return $price;
        }

        if ($exact->isNegativeOrZero()) {
            return null;
        }

        $rounded = Rounding::toIncrement($exact, $step->step, $step->direction);

        return $rounded->isZero() ? $step->step : $rounded;
    }

    private function exactResult(Money $price): BigRational
    {
        $exact = Rounding::exact($price);

        if ($this->percent !== null) {
            return $exact->multipliedBy(BigDecimal::of(100)->plus($this->percent))->dividedBy(100);
        }

        if ($this->amount === null || ! $this->amount->getCurrency()->isEqualTo($price->getCurrency())) {
            throw new InvalidArgumentException('A price change by an amount must be in the price\'s currency.');
        }

        return $exact->plus(Rounding::exact($this->amount));
    }
}

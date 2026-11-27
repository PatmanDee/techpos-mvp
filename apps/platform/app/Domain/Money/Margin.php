<?php

namespace App\Domain\Money;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Brick\Money\Money;

/**
 * Profit and margin on one unit (ADR 0017): the shelf price less the VAT it
 * contains (VAT is not revenue), less the unit cost. The margin is the
 * profit as a share of that net price, to one decimal place, rounded half
 * up; there is none on a free item. Price and cost must be in one currency
 * (the base currency, where costs are kept).
 */
final readonly class Margin
{
    private function __construct(
        public Money $net,
        public Money $profit,
        public ?BigDecimal $percent,
    ) {}

    public static function of(Money $price, Money $cost, BigDecimal|string $taxRatePercent, bool $priceIncludesTax): self
    {
        if ($price->getCurrency()->getCurrencyCode() !== $cost->getCurrency()->getCurrencyCode()) {
            throw new MoneyRuleViolation('A margin compares a price and a cost in the same currency.');
        }

        $net = $priceIncludesTax ? $price->minus(Tax::includedIn($price, $taxRatePercent)) : $price;
        $profit = $net->minus($cost);

        $percent = $net->isZero()
            ? null
            : BigDecimal::of($profit->getMinorAmount())
                ->multipliedBy(100)
                ->dividedBy($net->getMinorAmount(), 1, RoundingMode::HalfUp);

        return new self($net, $profit, $percent);
    }

    public function isBelowCost(): bool
    {
        return $this->profit->isNegative();
    }
}

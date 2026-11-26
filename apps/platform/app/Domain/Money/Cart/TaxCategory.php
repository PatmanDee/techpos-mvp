<?php

namespace App\Domain\Money\Cart;

use Brick\Math\BigDecimal;
use InvalidArgumentException;

/**
 * A tax category and the rate in force for the sale (TAX-02, TAX-03).
 * Zero-rated and exempt categories carry rate 0; they stay separate
 * categories because reports and FDMS distinguish them.
 */
final readonly class TaxCategory
{
    private function __construct(
        public string $code,
        public BigDecimal $ratePercent,
    ) {}

    public static function of(string $code, string|BigDecimal $ratePercent): self
    {
        $rate = BigDecimal::of($ratePercent);

        if ($code === '' || $rate->isNegative()) {
            throw new InvalidArgumentException('A tax category needs a code and a non-negative rate.');
        }

        return new self($code, $rate);
    }
}

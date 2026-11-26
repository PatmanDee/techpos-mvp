<?php

namespace App\Domain\Money\Settlement;

use Brick\Math\BigDecimal;
use Brick\Money\Money;

/**
 * One part of change or of a refund, in any enabled currency. The rate and
 * the converted amount are stored and never recomputed.
 */
final readonly class PayoutPart
{
    public function __construct(
        public PayoutKind $kind,
        /** For electronic refunds: the method paid back to. */
        public ?string $method,
        public Money $amount,
        public BigDecimal $rate,
        public Money $inSaleCurrency,
    ) {}
}

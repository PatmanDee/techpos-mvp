<?php

namespace App\Domain\Money\Settlement;

use Brick\Math\BigDecimal;
use Brick\Money\Money;

/**
 * One payment towards a sale (sale_tenders). The rate and the converted
 * amount are stored and never recomputed (CUR-03).
 */
final readonly class Tender
{
    public function __construct(
        public TenderKind $kind,
        public string $method,
        /** In the tender's own currency. */
        public Money $amount,
        /** Units of the tender currency per 1 base unit, at the time of sale. */
        public BigDecimal $rate,
        public Money $inSaleCurrency,
        /** PAY-12 fee in the tender currency; null for cash. */
        public ?Money $fee,
    ) {}
}

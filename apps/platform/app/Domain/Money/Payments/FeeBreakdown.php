<?php

namespace App\Domain\Money\Payments;

use Brick\Money\Money;

/**
 * The fees on one tender (PAY-12, ADR 0019): one part per fee rule, in the
 * order the rules were given (IMTT first, then the provider's fee), each
 * rounded on its own, and their total. All in the tender currency.
 */
final readonly class FeeBreakdown
{
    /**
     * @param  list<Money>  $parts
     */
    public function __construct(
        public array $parts,
        public Money $total,
    ) {}
}

<?php

namespace App\Domain\Payments\Data;

use Brick\Money\Money;

/**
 * What the business pays on one tender (PAY-12, ADR 0019), in the tender
 * currency: IMTT when it bears it, the provider's fee, and their total. Each
 * part is rounded on its own. Stored on the tender at sale time (Stage 5).
 */
final readonly class TenderFees
{
    public function __construct(
        public Money $imtt,
        public Money $provider,
        public Money $total,
    ) {}
}

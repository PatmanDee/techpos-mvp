<?php

namespace App\Domain\Stock;

use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;

/**
 * One movement for StockLedger::move() (ADR 0026, ADR 0027). The quantity
 * is in base units, signed: below zero takes stock out. The source line is
 * unique per source type, so the same movement is never written twice.
 */
final readonly class StockMove
{
    public function __construct(
        public string $storeId,
        public string $variantId,
        public string|BigDecimal $quantity,
        public string $reason,
        public string $sourceType,
        public string $sourceId,
        public string $sourceLineId,
        public CarbonInterface $occurredAt,
        public ?string $membershipId = null,
        public ?int $unitCostMinor = null,
    ) {}
}

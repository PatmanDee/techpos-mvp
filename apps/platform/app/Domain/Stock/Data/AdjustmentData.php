<?php

namespace App\Domain\Stock\Data;

use App\Domain\Stock\AdjustmentReason;

/**
 * An adjustment as the form sends it (INV-03, ADR 0027). The id is made by
 * the sender (UUIDv7), so sending it again saves nothing twice.
 */
final readonly class AdjustmentData
{
    /**
     * @param  list<AdjustmentLineData>  $lines
     */
    public function __construct(
        public string $id,
        public string $storeId,
        public AdjustmentReason $reason,
        public ?string $note,
        public array $lines,
    ) {}
}

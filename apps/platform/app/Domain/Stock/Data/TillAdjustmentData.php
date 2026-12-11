<?php

namespace App\Domain\Stock\Data;

use App\Domain\Stock\AdjustmentReason;
use Carbon\CarbonImmutable;

/**
 * An adjustment as a till uploads it (ADR 0027 part 8): the till's own id
 * (UUIDv7), its shop and device from the device token, who made it and who
 * approved it as the till says, and when it happened by the till's clock.
 */
final readonly class TillAdjustmentData
{
    /**
     * @param  list<TillAdjustmentLineData>  $lines
     */
    public function __construct(
        public string $id,
        public string $storeId,
        public string $deviceId,
        public ?string $membershipId,
        public ?string $approvedById,
        public AdjustmentReason $reason,
        public ?string $note,
        public CarbonImmutable $occurredAt,
        public array $lines,
    ) {}
}

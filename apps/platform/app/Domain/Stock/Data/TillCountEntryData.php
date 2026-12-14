<?php

namespace App\Domain\Stock\Data;

use Carbon\CarbonImmutable;

/**
 * One count entry as a till uploads it (ADR 0029 part 4b, CNT-02): the
 * till's own id (UUIDv7), its shop and device from the device token, the
 * count, item and round the till counted in, a signed quantity in base
 * units, who counted as the till says, and when by the till's clock.
 */
final readonly class TillCountEntryData
{
    public function __construct(
        public string $id,
        public string $storeId,
        public string $deviceId,
        public string $countId,
        public string $variantId,
        public int $round,
        public string $quantity,
        public ?string $membershipId,
        public CarbonImmutable $occurredAt,
    ) {}
}

<?php

namespace App\Domain\Shifts\Data;

use Carbon\CarbonImmutable;

/**
 * What the Shifts list is filtered by (ADR 0034, ADR 0024). Days are whole
 * Harare days; null means any.
 */
final readonly class ShiftFilters
{
    public function __construct(
        public ?string $storeId = null,
        public ?string $deviceId = null,
        public ?string $membershipId = null,
        public ?CarbonImmutable $from = null,
        public ?CarbonImmutable $to = null,
        public ?string $status = null,
        public bool $overOnly = false,
    ) {}

    /**
     * @return array<string, string|null>
     */
    public function toQuery(): array
    {
        return [
            'store' => $this->storeId,
            'device' => $this->deviceId,
            'cashier' => $this->membershipId,
            'from' => $this->from?->format('Y-m-d'),
            'to' => $this->to?->format('Y-m-d'),
            'status' => $this->status,
            'over' => $this->overOnly ? '1' : null,
        ];
    }
}

<?php

namespace App\Domain\Payments\Data;

use App\Domain\Payments\CheckStatus;
use Carbon\CarbonImmutable;

/**
 * What the Payment checks list is filtered by (ADR 0036). Days are Harare
 * days; null means any.
 */
final readonly class PaymentCheckFilters
{
    public function __construct(
        public ?CheckStatus $status = null,
        public ?string $store = null,
        public ?string $cashier = null,
        public ?string $method = null,
        public ?CarbonImmutable $from = null,
        public ?CarbonImmutable $to = null,
    ) {}

    /**
     * @return array<string, string|null>
     */
    public function toQuery(): array
    {
        return [
            'status' => $this->status?->value,
            'store' => $this->store,
            'cashier' => $this->cashier,
            'method' => $this->method,
            'from' => $this->from?->format('Y-m-d'),
            'to' => $this->to?->format('Y-m-d'),
        ];
    }
}

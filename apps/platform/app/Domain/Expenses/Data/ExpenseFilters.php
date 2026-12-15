<?php

namespace App\Domain\Expenses\Data;

use App\Domain\Expenses\ExpenseCategory;
use Carbon\CarbonImmutable;

/**
 * What the Expenses list is filtered by (ADR 0035). Days are Harare days;
 * null means any. The shop WHOLE_BUSINESS is the expenses of no one shop.
 */
final readonly class ExpenseFilters
{
    public const string WHOLE_BUSINESS = 'business';

    public function __construct(
        public ?string $store = null,
        public ?ExpenseCategory $category = null,
        public ?CarbonImmutable $from = null,
        public ?CarbonImmutable $to = null,
    ) {}

    /**
     * @return array<string, string|null>
     */
    public function toQuery(): array
    {
        return [
            'store' => $this->store,
            'category' => $this->category?->value,
            'from' => $this->from?->format('Y-m-d'),
            'to' => $this->to?->format('Y-m-d'),
        ];
    }
}

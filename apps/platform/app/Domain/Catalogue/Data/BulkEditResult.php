<?php

namespace App\Domain\Catalogue\Data;

/**
 * What a bulk edit changed, or would change (PRD-14, ADR 0021). The rows
 * are the first 100 price changes, amounts as decimal strings.
 */
final readonly class BulkEditResult
{
    /**
     * @param  array{products: int, categories_changed: int, prices_changed: int, unchanged: int, no_price: int, would_be_free: int, shop_prices_kept: int, below_cost: int}  $counts
     * @param  list<array{product: string, variant: string|null, pack: string|null, old: string|null, new: string, below_cost: bool}>  $rows
     * @param  list<string>  $recategorised  The products whose category changed.
     */
    public function __construct(
        public array $counts,
        public array $rows,
        public array $recategorised = [],
    ) {}

    public function changedAnything(): bool
    {
        return $this->counts['categories_changed'] > 0 || $this->counts['prices_changed'] > 0;
    }

    /**
     * @return array{counts: array<string, int>, rows: list<array<string, string|bool|null>>}
     */
    public function toArray(): array
    {
        return ['counts' => $this->counts, 'rows' => $this->rows];
    }
}

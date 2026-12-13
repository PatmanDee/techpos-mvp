<?php

namespace App\Domain\Stock;

use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Stock\Models\StockCountItem;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use Carbon\CarbonImmutable;

/**
 * One item of a stock count as it stands (ADR 0029): what was counted in its
 * round and when, what the ledger held at that moment (CNT-05), the
 * difference, its value at the item's cost (CNT-06) and whether it is over
 * the count's recount threshold (CNT-07). Not counted yet: counted, the
 * difference and its value are null, and expected is the level now.
 */
final readonly class CountRow
{
    public function __construct(
        public StockCountItem $item,
        public ?ProductVariant $variant,
        public ?BigDecimal $counted,
        public ?CarbonImmutable $countedAt,
        public BigDecimal $expected,
        public ?BigDecimal $variance,
        public ?Money $unitCost,
        public ?Money $value,
        public bool $overThreshold,
    ) {}

    public function isCounted(): bool
    {
        return $this->counted !== null;
    }
}

<?php

namespace App\Domain\Stock;

use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Money\StockValue;
use App\Domain\Money\StockVariances;
use App\Domain\Stock\Models\StockCount;
use App\Domain\Stock\Models\StockCountEntry;
use App\Domain\Stock\Models\StockCountItem;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use Carbon\CarbonImmutable;

/**
 * A stock count's items as they stand (CNT-05, CNT-06, CNT-07, ADR 0029).
 * An item's count is the sum of its entries in its current round, from
 * everyone; it was counted at its last entry. What was expected is the
 * ledger as of that moment, so sales, deliveries and adjustments made while
 * counting land on the right side of it. Values are at each item's cost
 * now (its weighted average cost) in the base currency. Reads the current
 * business.
 */
final readonly class StockCountReport
{
    public function __construct(private StockLedger $ledger) {}

    /**
     * Every item of the count, by name.
     *
     * @return list<CountRow>
     */
    public function rows(StockCount $count, string $baseCurrency): array
    {
        $items = StockCountItem::query()->where('count_id', $count->id)->get();
        $variants = ProductVariant::query()->with('product')->whereIn('id', $items->pluck('variant_id'))->get()->keyBy('id');
        $rounds = $items->pluck('round', 'variant_id')->all();
        $totals = [];
        $moments = [];

        foreach (self::entries($count->id) as $entry) {
            if (($rounds[$entry->variant_id] ?? null) !== $entry->round) {
                continue;
            }

            $totals[$entry->variant_id] = ($totals[$entry->variant_id] ?? BigDecimal::zero())->plus($entry->quantity);
            $at = CarbonImmutable::instance($entry->occurred_at);
            $moments[$entry->variant_id] = isset($moments[$entry->variant_id]) && $moments[$entry->variant_id]->greaterThan($at) ? $moments[$entry->variant_id] : $at;
        }

        $now = CarbonImmutable::now();
        $asked = [];

        foreach ($items as $item) {
            $asked[$item->variant_id] = $moments[$item->variant_id] ?? $now;
        }

        $expected = $this->ledger->levelsAsOf($count->store_id, $asked);
        $rows = [];

        foreach ($items as $item) {
            $variant = $variants->get($item->variant_id);
            $counted = $totals[$item->variant_id] ?? null;
            $level = $expected[$item->variant_id] ?? BigDecimal::zero();
            $variance = $counted?->minus($level);
            $cost = $variant?->cost_minor === null ? null : Money::ofMinor($variant->cost_minor, $baseCurrency);
            $value = $variance === null || $cost === null ? null : StockValue::of($variance, $cost);

            $rows[] = new CountRow(
                item: $item,
                variant: $variant,
                counted: $counted,
                countedAt: $moments[$item->variant_id] ?? null,
                expected: $level,
                variance: $variance,
                unitCost: $cost,
                value: $value,
                overThreshold: self::over($count, $variance, $value),
            );
        }

        usort($rows, fn (CountRow $a, CountRow $b): int => strcasecmp(self::name($a), self::name($b)));

        return $rows;
    }

    /**
     * Gains, losses and net shrinkage of the counted items with a cost, and
     * how many counted items have no cost (CNT-06).
     *
     * @param  list<CountRow>  $rows
     * @return array{totals: StockVariances, uncosted: int}
     */
    public static function totals(array $rows, string $baseCurrency): array
    {
        $lines = [];
        $uncosted = 0;

        foreach ($rows as $row) {
            if ($row->variance === null) {
                continue;
            }

            if ($row->unitCost === null) {
                $uncosted++;
            } else {
                $lines[] = [$row->variance, $row->unitCost];
            }
        }

        return ['totals' => StockValue::variances($lines, $baseCurrency), 'uncosted' => $uncosted];
    }

    public static function name(CountRow $row): string
    {
        return $row->variant === null ? '' : StockItems::name($row->variant);
    }

    /**
     * CNT-07: a difference above the count's quantity threshold, or worth
     * more than its value threshold, either way.
     */
    private static function over(StockCount $count, ?BigDecimal $variance, ?Money $value): bool
    {
        if ($variance === null) {
            return false;
        }

        if ($count->recount_over_quantity !== null && $variance->abs()->isGreaterThan($count->recount_over_quantity)) {
            return true;
        }

        return $count->recount_over_value_minor !== null
            && $value !== null
            && $value->getMinorAmount()->abs()->isGreaterThan($count->recount_over_value_minor);
    }

    /**
     * The count's entries that count: those without a flag.
     *
     * @return iterable<StockCountEntry>
     */
    private static function entries(string $countId): iterable
    {
        return StockCountEntry::query()->where('count_id', $countId)->whereNull('flag')->cursor();
    }
}

<?php

namespace App\Domain\Sales;

use App\Domain\Sales\Models\Sale;
use App\Domain\Stock\Models\StockLevel;
use App\Domain\Stock\Models\StockMovement;
use App\Domain\Stock\NegativeStock;
use App\Domain\Tenancy\Models\Business;

/**
 * POS-09, ADR 0027 part 8: when the owner blocks sales below zero, a sale
 * whose movements leave an item below zero in its shop is flagged. The
 * till enforces the setting; this catches what it could not see (another
 * till's sales, or levels out of date). The sale is never refused.
 */
final readonly class CheckNegativeStock
{
    /**
     * @return array<string, array<string, mixed>> Flag reason => details
     */
    public function handle(Sale $sale): array
    {
        $business = Business::query()->find($sale->business_id);

        if ($business === null || $business->negative_stock !== NegativeStock::Block) {
            return [];
        }

        $variants = StockMovement::query()
            ->where('source_type', 'sale')
            ->where('source_id', $sale->id)
            ->pluck('variant_id')
            ->unique()
            ->values();

        $below = StockLevel::query()
            ->where('store_id', $sale->store_id)
            ->whereIn('variant_id', $variants)
            ->where('quantity', '<', 0)
            ->orderBy('variant_id')
            ->get();

        if ($below->isEmpty()) {
            return [];
        }

        return [SaleFlagReason::StockBelowZero->value => [
            'items' => array_values($below->map(fn (StockLevel $level): array => [
                'variant_id' => $level->variant_id,
                'level' => $level->quantity,
            ])->all()),
        ]];
    }
}

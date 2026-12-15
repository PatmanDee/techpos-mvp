<?php

use App\Domain\Currency\Models\ExchangeRate;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Tenancy\Models\Business;
use Carbon\CarbonImmutable;

/*
| Helpers for expenses and simple profit (ADR 0035).
*/

/**
 * A business rate in force from a moment: units per 1 base unit.
 */
function expenseRate(Business $business, string $currency, string $rate, string $from, ?string $storeId = null): void
{
    inBusiness($business, fn () => ExchangeRate::query()->forceCreate([
        'store_id' => $storeId,
        'currency' => $currency,
        'rate' => $rate,
        'effective_at' => CarbonImmutable::parse($from)->utc(),
    ]));
}

/**
 * Every expense row as [category, amount, currency, rate, day, reversal?],
 * oldest first.
 *
 * @return list<array{0: string, 1: int, 2: string, 3: string, 4: string, 5: bool}>
 */
function expenseRows(Business $business): array
{
    return inBusiness($business, fn () => array_values(Expense::query()->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (Expense $e): array => [$e->category->value, $e->amount_minor, $e->currency, $e->rate, $e->spent_on->format('Y-m-d'), $e->reverses_id !== null])->all()));
}

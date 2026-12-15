<?php

namespace App\Domain\Expenses;

use App\Domain\Currency\CurrentRates;
use App\Domain\Tax\TaxRates;
use Carbon\CarbonImmutable;

/**
 * The rate an expense stores (ADR 0002, ADR 0035): units of its currency
 * per 1 base unit, the one in force when it was paid, or today's for a
 * moment before the business had a rate. Null with none at all.
 */
final readonly class ExpenseRates
{
    public function __construct(private CurrentRates $rates) {}

    public function at(?string $storeId, string $currency, CarbonImmutable $at): ?string
    {
        foreach ([$at, CarbonImmutable::now()] as $moment) {
            $rates = $this->rates->for($storeId, $moment);

            if ($rates->supports($currency)) {
                return (string) $rates->rateFor($currency);
            }
        }

        return null;
    }

    /**
     * For a day typed in the office: the rate at its end, or now for today.
     */
    public function on(?string $storeId, string $currency, CarbonImmutable $day): ?string
    {
        $end = CarbonImmutable::parse($day->format('Y-m-d'), TaxRates::TIMEZONE)->endOfDay();

        return $this->at($storeId, $currency, $end->min(CarbonImmutable::now()));
    }
}

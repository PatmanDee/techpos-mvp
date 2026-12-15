<?php

namespace App\Domain\Shifts;

use App\Domain\Tenancy\Models\BusinessCurrency;

/**
 * The notes and coins a count lists, and the variance threshold, when the
 * business has not set its own (SHF-05, SHF-07, ADR 0034). Minor units.
 * Notes and coins below the currency's smallest cash denomination are left
 * out; anything else can be counted as a loose amount.
 */
final class CashDefaults
{
    /** @var array<string, list<int>> */
    private const array DENOMINATIONS = [
        'USD' => [10000, 5000, 2000, 1000, 500, 200, 100],
        'ZWG' => [20000, 10000, 5000, 2000, 1000, 500, 200, 100],
        'ZAR' => [20000, 10000, 5000, 2000, 1000, 500, 200, 100],
    ];

    /** @var array<string, int> About one US dollar in each. */
    private const array THRESHOLDS = [
        'USD' => 100,
        'ZWG' => 2500,
        'ZAR' => 2000,
    ];

    /**
     * Largest first.
     *
     * @return list<int>
     */
    public static function denominations(BusinessCurrency $currency): array
    {
        $chosen = $currency->cash_denominations ?? self::DENOMINATIONS[$currency->currency] ?? [];
        $smallest = $currency->smallest_cash_minor ?? 1;
        $kept = array_values(array_filter($chosen, fn (int $minor): bool => $minor >= $smallest));
        rsort($kept);

        return $kept;
    }

    public static function threshold(BusinessCurrency $currency): int
    {
        return $currency->variance_threshold_minor ?? self::THRESHOLDS[$currency->currency] ?? 0;
    }

    /**
     * For a currency the business does not use (a count in it still counts).
     */
    public static function thresholdFor(string $currency): int
    {
        return self::THRESHOLDS[$currency] ?? 0;
    }
}

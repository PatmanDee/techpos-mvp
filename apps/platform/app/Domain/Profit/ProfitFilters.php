<?php

namespace App\Domain\Profit;

use App\Domain\Tax\TaxRates;
use Carbon\CarbonImmutable;

/**
 * The period and shop of a profit statement (EXP-03, ADR 0035): whole
 * Harare days, both included; a null shop is all of them.
 */
final readonly class ProfitFilters
{
    private function __construct(public CarbonImmutable $from, public CarbonImmutable $to, public ?string $storeId) {}

    /**
     * @param  string  $from  Y-m-d in Harare
     * @param  string  $to  Y-m-d in Harare
     */
    public static function days(string $from, string $to, ?string $storeId = null): self
    {
        return new self(
            CarbonImmutable::parse($from, TaxRates::TIMEZONE)->startOfDay(),
            CarbonImmutable::parse($to, TaxRates::TIMEZONE)->startOfDay(),
            $storeId,
        );
    }

    /**
     * The first moment, in UTC: the database reads times without their offset.
     */
    public function start(): CarbonImmutable
    {
        return $this->from->utc();
    }

    /**
     * The first moment after the period, in UTC.
     */
    public function end(): CarbonImmutable
    {
        return $this->to->addDay()->utc();
    }

    /**
     * The quick choices on the page. Weeks start on Monday.
     *
     * @return list<array{key: string, from: string, to: string}>
     */
    public static function presets(): array
    {
        $today = CarbonImmutable::now(TaxRates::TIMEZONE)->startOfDay();
        $lastMonth = $today->startOfMonth()->subDay();
        $row = fn (string $key, CarbonImmutable $from, CarbonImmutable $to): array => ['key' => $key, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')];

        return [
            $row('today', $today, $today),
            $row('yesterday', $today->subDay(), $today->subDay()),
            $row('this_week', $today->startOfWeek(CarbonImmutable::MONDAY), $today),
            $row('this_month', $today->startOfMonth(), $today),
            $row('last_month', $lastMonth->startOfMonth(), $lastMonth),
        ];
    }
}

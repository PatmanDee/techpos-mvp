<?php

namespace App\Domain\Payments;

use App\Domain\Payments\Models\ImttRate;
use App\Domain\Tax\TaxRates;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * The national IMTT rate in force on a Harare day (PAY-12, ADR 0019), or
 * null when none applies to the currency (ZAR, or before the first rate).
 */
final readonly class ImttRates
{
    /** The currencies operators may set a rate for. */
    public const array CURRENCIES = ['USD', 'ZWG', 'ZAR'];

    public function rateOn(string $currency, CarbonImmutable $at): ?BigDecimal
    {
        $rate = ImttRate::query()
            ->where('currency', $currency)
            ->where('effective_from', '<=', $at->setTimezone(TaxRates::TIMEZONE)->toDateString())
            ->orderByDesc('effective_from')
            ->first();

        return $rate === null ? null : BigDecimal::of($rate->rate_percent)->strippedOfTrailingZeros();
    }

    public function today(string $currency): ?BigDecimal
    {
        return $this->rateOn($currency, CarbonImmutable::now());
    }
}

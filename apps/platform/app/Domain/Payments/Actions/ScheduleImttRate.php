<?php

namespace App\Domain\Payments\Actions;

use App\Domain\Payments\ImttRates;
use App\Domain\Payments\Models\ImttRate;
use App\Domain\Platform\PlatformAudit;
use App\Domain\Tax\TaxRates;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR 0019: an operator schedules a new national IMTT rate from a day that
 * has not yet started, so no tender already taken is affected. Audited in
 * the operators' log.
 */
final readonly class ScheduleImttRate
{
    public function __construct(private PlatformAudit $audit) {}

    public function handle(User $operator, string $currency, BigDecimal $rate, CarbonImmutable $effectiveFrom): ImttRate
    {
        if (! in_array($currency, ImttRates::CURRENCIES, true)) {
            throw ValidationException::withMessages(['currency' => __('Choose USD, ZWG or ZAR.')]);
        }

        if ($rate->isNegative() || $rate->isGreaterThan(100)) {
            throw ValidationException::withMessages(['rate' => __('Enter a percentage from 0 to 100 with up to four decimals, for example 2.5.')]);
        }

        $day = $effectiveFrom->setTimezone(TaxRates::TIMEZONE)->toDateString();

        if ($day <= CarbonImmutable::now(TaxRates::TIMEZONE)->toDateString()) {
            throw ValidationException::withMessages(['effective_from' => __('A new rate starts tomorrow or later, so no payment already taken changes.')]);
        }

        if (ImttRate::query()->where('currency', $currency)->where('effective_from', $day)->exists()) {
            throw ValidationException::withMessages(['effective_from' => __('A rate already starts on this day.')]);
        }

        return DB::transaction(function () use ($operator, $currency, $rate, $day): ImttRate {
            $row = ImttRate::query()->create([
                'currency' => $currency,
                'rate_percent' => (string) $rate,
                'effective_from' => $day,
            ]);

            $this->audit->record($operator, 'imtt_rate.scheduled', after: [
                'currency' => $currency,
                'rate' => (string) $rate->strippedOfTrailingZeros(),
                'effective_from' => $day,
            ]);

            return $row;
        });
    }
}

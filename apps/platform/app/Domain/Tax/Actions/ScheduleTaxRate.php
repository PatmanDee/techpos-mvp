<?php

namespace App\Domain\Tax\Actions;

use App\Domain\Platform\PlatformAudit;
use App\Domain\Tax\Models\TaxRate;
use App\Domain\Tax\TaxCategory;
use App\Domain\Tax\TaxRates;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADR 0017: an operator schedules a new national VAT rate from a day that
 * has not yet started, so no sale already made is affected. Audited in the
 * operators' log.
 */
final readonly class ScheduleTaxRate
{
    public function __construct(private PlatformAudit $audit) {}

    public function handle(User $operator, TaxCategory $category, BigDecimal $rate, CarbonImmutable $effectiveFrom): TaxRate
    {
        if ($effectiveFrom->toDateString() <= CarbonImmutable::now(TaxRates::TIMEZONE)->toDateString()) {
            throw ValidationException::withMessages(['effective_from' => __('A new rate starts tomorrow or later, so no sale already made changes.')]);
        }

        if (TaxRate::query()->where('category', $category)->where('effective_from', $effectiveFrom->toDateString())->exists()) {
            throw ValidationException::withMessages(['effective_from' => __('A rate already starts on this day.')]);
        }

        return DB::transaction(function () use ($operator, $category, $rate, $effectiveFrom): TaxRate {
            $taxRate = TaxRate::query()->create([
                'category' => $category,
                'rate_percent' => (string) $rate,
                'effective_from' => $effectiveFrom->toDateString(),
            ]);

            $this->audit->record($operator, 'tax_rate.scheduled', after: [
                'category' => $category->value,
                'rate' => (string) $rate->strippedOfTrailingZeros(),
                'effective_from' => $effectiveFrom->toDateString(),
            ]);

            return $taxRate;
        });
    }
}

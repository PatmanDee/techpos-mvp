<?php

namespace App\Domain\Tax;

use App\Domain\Tax\Models\TaxRate;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * The VAT rate in force on a day (TAX-03, TAX-06, ADR 0017). Days are
 * counted in Harare. The fiscal device's configuration takes precedence
 * once the fiscal module exists (TAX-07).
 */
final readonly class TaxRates
{
    public const string TIMEZONE = 'Africa/Harare';

    public function rateOn(TaxCategory $category, CarbonImmutable $day): BigDecimal
    {
        $rate = TaxRate::query()
            ->where('category', $category)
            ->where('effective_from', '<=', $day->setTimezone(self::TIMEZONE)->toDateString())
            ->orderByDesc('effective_from')
            ->first();

        if ($rate === null) {
            throw new LogicException("No {$category->value} VAT rate in force on {$day->toDateString()}.");
        }

        return BigDecimal::of($rate->rate_percent);
    }

    public function today(TaxCategory $category): BigDecimal
    {
        return $this->rateOn($category, CarbonImmutable::now(self::TIMEZONE));
    }
}

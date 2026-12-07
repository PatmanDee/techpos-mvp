<?php

namespace App\Domain\Currency\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Currency\CurrentRates;
use App\Domain\Currency\Models\ExchangeRate;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CUR-02, ADR 0018: saves a new exchange rate for the business or one shop,
 * in force now or from a later time. Rates are never edited: a new rate is
 * a new row, and a shop goes back to the business rate with a row without
 * a rate. A rate far from the one it replaces needs a second confirmation,
 * because a slip of a decimal point would reprice every sale. Audited.
 */
final readonly class SetExchangeRate
{
    public const int MAX_DAYS_AHEAD = 90;

    /** A change above this share of the current rate is asked again. */
    public const string LARGE_CHANGE = '0.2';

    public function __construct(
        private Audit $audit,
        private CurrentRates $rates,
        private TenantContext $tenant,
    ) {}

    public function handle(
        Business $business,
        string $currency,
        ?Store $store,
        ?BigDecimal $rate,
        ?CarbonImmutable $effectiveAt,
        bool $confirmed,
    ): ExchangeRate {
        if (! in_array($currency, $this->rates->currencies(), true)) {
            throw ValidationException::withMessages(['currency' => __('Rates are set for the other currencies you accept, not for :base.', ['base' => $business->base_currency])]);
        }

        if ($rate === null && $store === null) {
            throw ValidationException::withMessages(['rate' => __('Enter the rate: how many :currency for 1 :base.', ['currency' => $currency, 'base' => $business->base_currency])]);
        }

        $now = CarbonImmutable::now();

        if ($effectiveAt !== null && ($effectiveAt->lessThanOrEqualTo($now) || $effectiveAt->greaterThan($now->addDays(self::MAX_DAYS_AHEAD)))) {
            throw ValidationException::withMessages(['effective_at' => __('Choose a time after now and within :days days.', ['days' => self::MAX_DAYS_AHEAD])]);
        }

        $from = $effectiveAt ?? $now;
        $current = $this->rates->inForce($store?->id, $from)[$currency] ?? null;

        if (! $confirmed && $rate !== null && $current?->rate !== null && self::isLargeChange(BigDecimal::of($current->rate), $rate)) {
            throw ValidationException::withMessages(['confirmed' => __('That is far from the current rate of :rate. Check it, then save again to confirm.', [
                'rate' => (string) CurrentRates::decimal($current->rate),
            ])]);
        }

        return DB::transaction(function () use ($currency, $store, $rate, $from, $effectiveAt): ExchangeRate {
            $row = ExchangeRate::query()->create([
                'store_id' => $store?->id,
                'currency' => $currency,
                'rate' => $rate === null ? null : (string) $rate,
                'effective_at' => $from,
                'set_by_user_id' => $this->tenant->userId(),
            ]);

            $this->audit->record('exchange_rate.set', $row, after: [
                'currency' => $currency,
                'shop' => $store?->code,
                'rate' => $rate === null ? null : (string) $rate->strippedOfTrailingZeros(),
                'effective_at' => $from->utc()->toIso8601String(),
                'scheduled' => $effectiveAt !== null,
            ]);

            return $row;
        });
    }

    public static function isLargeChange(BigDecimal $current, BigDecimal $new): bool
    {
        return $new->minus($current)->abs()
            ->dividedBy($current, 6, RoundingMode::Up)
            ->isGreaterThan(self::LARGE_CHANGE);
    }
}

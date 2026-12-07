<?php

namespace App\Domain\Currency;

use App\Domain\Currency\Models\ExchangeRate;
use App\Domain\Money\ExchangeRates;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\BusinessCurrency;
use App\Domain\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The exchange rates in force for the current business (CUR-02, ADR 0018),
 * worked out from the dated rows: no job flips them. For each currency the
 * latest row in force wins; a shop's own rate wins over the business's,
 * and a shop row without a rate hands the shop back to it. Rows saved for
 * the same time: the one saved last wins. Only currencies the business
 * accepts now, other than its base, have rates.
 */
final readonly class CurrentRates
{
    public function __construct(private TenantContext $tenant) {}

    /**
     * The rates a till in this shop (or the whole business, without one)
     * uses at a moment, for the money kernel.
     */
    public function for(?string $storeId, ?CarbonImmutable $at = null): ExchangeRates
    {
        $rates = [];

        foreach ($this->inForce($storeId, $at) as $currency => $row) {
            $rates[$currency] = self::decimal($row->rate ?? '');
        }

        return ExchangeRates::of($this->business()->base_currency, $rates);
    }

    /**
     * The row behind each currency's rate at a moment, keyed by ISO code.
     *
     * @return array<string, ExchangeRate>
     */
    public function inForce(?string $storeId, ?CarbonImmutable $at = null): array
    {
        // In UTC: the query sends the time without its offset, and the
        // database reads it in UTC.
        $latest = $this->latest(
            ExchangeRate::query()->where('effective_at', '<=', ($at ?? CarbonImmutable::now())->utc()),
            $storeId,
        );

        $result = [];

        foreach ($this->currencies() as $currency) {
            $own = $storeId === null ? null : $latest->first(fn (ExchangeRate $row): bool => $row->store_id === $storeId && $row->currency === $currency);
            $row = $own?->rate !== null
                ? $own
                : $latest->first(fn (ExchangeRate $row): bool => $row->store_id === null && $row->currency === $currency);

            if ($row !== null) {
                $result[$currency] = $row;
            }
        }

        return $result;
    }

    /**
     * Every business and shop rate in force now, for the rates page.
     *
     * @return Collection<int, ExchangeRate>
     */
    public function allInForce(): Collection
    {
        $currencies = $this->currencies();

        return $this->latest(ExchangeRate::query()->where('effective_at', '<=', CarbonImmutable::now()), null, allShops: true)
            ->filter(fn (ExchangeRate $row): bool => $row->rate !== null && in_array($row->currency, $currencies, true))
            ->values();
    }

    /**
     * Rates saved to start later, the last saved for each time.
     *
     * @return Collection<int, ExchangeRate>
     */
    public function scheduled(): Collection
    {
        $currencies = $this->currencies();

        return $this->latest(ExchangeRate::query()->where('effective_at', '>', CarbonImmutable::now()), null, perTime: true, allShops: true)
            ->filter(fn (ExchangeRate $row): bool => in_array($row->currency, $currencies, true))
            ->sortBy(fn (ExchangeRate $row): string => $row->effective_at->toIso8601String().$row->currency)
            ->values();
    }

    /**
     * The other currencies the business accepts now, in its order.
     *
     * @return list<string>
     */
    public function currencies(): array
    {
        $base = $this->business()->base_currency;

        return array_values(BusinessCurrency::query()
            ->whereNull('archived_at')
            ->where('currency', '!=', $base)
            ->orderBy('position')
            ->get()
            ->map(fn (BusinessCurrency $currency): string => $currency->currency)
            ->all());
    }

    public static function decimal(string $rate): BigDecimal
    {
        return BigDecimal::of($rate)->strippedOfTrailingZeros();
    }

    /**
     * The newest row per shop (or business) and currency, or per shop,
     * currency and start time (PostgreSQL DISTINCT ON); the business's own
     * rows always, and one shop's or every shop's.
     *
     * @param  Builder<ExchangeRate>  $query
     * @return Collection<int, ExchangeRate>
     */
    private function latest(Builder $query, ?string $storeId, bool $perTime = false, bool $allShops = false): Collection
    {
        $query->when(! $allShops, fn (Builder $q) => $q->where(fn (Builder $inner) => $inner
            ->whereNull('store_id')
            ->when($storeId !== null, fn (Builder $or) => $or->orWhere('store_id', $storeId))));

        $query->selectRaw($perTime
            ? 'distinct on (store_id, currency, effective_at) exchange_rates.*'
            : 'distinct on (store_id, currency) exchange_rates.*');

        return $query->orderBy('store_id')->orderBy('currency')->orderByDesc('effective_at')->orderByDesc('seq')->get();
    }

    private function business(): Business
    {
        return Business::query()->findOrFail($this->tenant->requireBusinessId());
    }
}

<?php

namespace App\Domain\Catalogue;

use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Currency\CurrentRates;
use App\Domain\Money\ExchangeRates;
use App\Domain\Money\PriceStep;
use App\Domain\Money\Pricing;
use App\Domain\Money\PricingMode;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\BusinessCurrency;

/**
 * CUR-04(b), CUR-05, ADR 0018: the prices worked out from the main currency
 * at the business's rate in force now, for the back office to show where no
 * price is typed. The tills work them out themselves with @pos/core, at the
 * rate of their shop; nothing worked out is stored. Reads the current
 * business.
 */
final readonly class DerivedPrices
{
    private ExchangeRates $rates;

    /** @var array<string, PriceStep> */
    private array $steps;

    /** @var list<string> */
    private array $currencies;

    public function __construct(private Business $business, CurrentRates $rates)
    {
        $this->rates = $rates->for(null);
        $steps = [];

        foreach (BusinessCurrency::query()->whereNull('archived_at')->get() as $currency) {
            $step = $currency->priceStep();

            if ($step !== null) {
                $steps[$currency->currency] = $step;
            }
        }

        $this->steps = $steps;
        $this->currencies = PricedCurrencies::of($business);
    }

    /**
     * The priced-in currencies that cannot be worked out, for want of a rate.
     *
     * @return list<string>
     */
    public function missingRates(): array
    {
        if ($this->business->pricing_mode !== PricingMode::Derived) {
            return [];
        }

        return array_values(array_filter(
            $this->currencies,
            fn (string $currency): bool => ! $this->rates->supports($currency),
        ));
    }

    /**
     * For each price level, each currency's worked-out price where none is
     * typed for that level and currency, as a decimal string.
     *
     * @param  iterable<PriceLevel>  $levels
     * @return array<string, array<string, string>>
     */
    public function forVariant(ProductVariant $variant, iterable $levels): array
    {
        if ($this->business->pricing_mode !== PricingMode::Derived) {
            return [];
        }

        $typed = [];

        foreach ($variant->prices as $price) {
            $typed[$price->price_level_id][$price->currency] = $price->price();
        }

        $retail = null;
        $all = [];

        foreach ($levels as $level) {
            $all[] = $level;
            $retail = $level->isRetail() ? $level->id : $retail;
        }

        $derived = [];

        foreach ($all as $level) {
            foreach ($this->currencies as $currency) {
                $found = Pricing::lookup($typed, $level->id, $currency, $retail ?? $level->id, PricingMode::Derived, $this->rates, $this->steps);

                if ($found !== null && $found->derived && $found->level === $level->id) {
                    $derived[$level->id][$currency] = (string) $found->price->getAmount();
                }
            }
        }

        return $derived;
    }
}

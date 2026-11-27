<?php

namespace App\Domain\Catalogue;

use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\BusinessCurrency;

/**
 * The currencies a business sets prices in (CUR-04): with fixed prices,
 * every enabled currency it may sell in, the base currency first; with
 * prices derived from the base currency, the base currency only. Reads the
 * current business.
 */
final class PricedCurrencies
{
    /**
     * @return list<string>
     */
    public static function of(Business $business): array
    {
        if ($business->pricing_mode === 'derived') {
            return [$business->base_currency];
        }

        $currencies = [$business->base_currency];

        $others = BusinessCurrency::query()
            ->whereNull('archived_at')
            ->where('is_transaction_currency', true)
            ->where('currency', '!=', $business->base_currency)
            ->orderBy('position')
            ->get();

        foreach ($others as $currency) {
            $currencies[] = $currency->currency;
        }

        return $currencies;
    }
}

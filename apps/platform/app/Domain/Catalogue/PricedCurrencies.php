<?php

namespace App\Domain\Catalogue;

use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\BusinessCurrency;

/**
 * The currencies a business may type prices in (CUR-04): every enabled
 * currency it may sell in, the base currency first. With prices worked out
 * from the base currency, a typed price in another currency overrides the
 * worked-out one (ADR 0018). Reads the current business.
 */
final class PricedCurrencies
{
    /**
     * @return list<string>
     */
    public static function of(Business $business): array
    {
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

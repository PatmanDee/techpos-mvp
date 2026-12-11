<?php

namespace App\Domain\Sales;

use App\Domain\Money\ExchangeRates;
use App\Domain\Sales\Models\Sale;
use Brick\Math\BigDecimal;
use Brick\Money\Exception\MoneyException;
use InvalidArgumentException;

/**
 * The exchange rates a sale stored (ADR 0002): its own currency's rate and
 * every tender's and change part's. A refund uses them again (RET-03).
 */
final class SaleRates
{
    /**
     * The rate table, or why it cannot be built: each currency must carry
     * one rate throughout the sale, and the base currency the rate 1.
     */
    public static function of(Sale $sale): ExchangeRates|string
    {
        $sale->loadMissing(['tenders', 'changeParts']);

        /** @var array<string, string> $rates */
        $rates = [$sale->currency => $sale->rate];
        $parts = [...$sale->tenders->all(), ...$sale->changeParts->all()];

        foreach ($parts as $part) {
            $known = $rates[$part->currency] ?? null;

            if ($known !== null && ! BigDecimal::of($known)->isEqualTo($part->rate)) {
                return "[{$part->currency}] has two rates in one sale: {$known} and {$part->rate}.";
            }

            $rates[$part->currency] = $part->rate;
        }

        try {
            return ExchangeRates::of($sale->base_currency, $rates);
        } catch (InvalidArgumentException|MoneyException $e) {
            return $e->getMessage();
        }
    }
}

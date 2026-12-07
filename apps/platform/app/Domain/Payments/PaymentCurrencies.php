<?php

namespace App\Domain\Payments;

use App\Domain\Tenancy\Models\BusinessCurrency;

/**
 * The currencies payment settings may name (ADR 0019), in the business's
 * order: every currency it accepts now (a method's currencies, fee rules),
 * and those it sells in (method prices, which apply to the sale currency).
 * Reads the current business.
 */
final readonly class PaymentCurrencies
{
    /**
     * @return list<string>
     */
    public function accepted(): array
    {
        return $this->codes(false);
    }

    /**
     * @return list<string>
     */
    public function sale(): array
    {
        return $this->codes(true);
    }

    /**
     * Keeps the given codes the business accepts, in its order.
     *
     * @param  list<string>  $codes
     * @return list<string>
     */
    public function ordered(array $codes): array
    {
        return array_values(array_filter($this->accepted(), fn (string $code): bool => in_array($code, $codes, true)));
    }

    /**
     * @return list<string>
     */
    private function codes(bool $saleOnly): array
    {
        return array_values(BusinessCurrency::query()
            ->whereNull('archived_at')
            ->when($saleOnly, fn ($query) => $query->where('is_transaction_currency', true))
            ->orderBy('position')
            ->get()
            ->map(fn (BusinessCurrency $currency): string => $currency->currency)
            ->all());
    }
}

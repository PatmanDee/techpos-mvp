<?php

namespace App\Domain\Tenancy\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Money\RoundingDirection;
use App\Domain\Tenancy\Data\NewBusiness;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\BusinessCurrency;
use Brick\Money\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * CUR-01, CUR-05, ADR 0002, ADR 0018: enables, disables or changes one of
 * the currencies on offer. The base currency stays enabled and priced in,
 * because every sale is totalled in it, and has no price step, because its
 * prices are always typed. Disabling archives the row, so stored sales and
 * the currency's settings are kept for when it is enabled again.
 */
final readonly class ConfigureCurrency
{
    public function __construct(private Audit $audit) {}

    /**
     * @param  Money|null  $smallestCash  The smallest cash denomination handled; null when no cash is taken in it.
     * @param  array{step: Money|null, rounding: RoundingDirection}|null  $priceStep  CUR-05; null keeps the current step.
     */
    public function handle(Business $business, string $code, bool $enabled, bool $pricedIn, ?Money $smallestCash, ?array $priceStep = null): ?BusinessCurrency
    {
        if (! in_array($code, NewBusiness::currencyCodes(), true)) {
            throw new InvalidArgumentException("[{$code}] is not a supported currency.");
        }

        foreach ([$smallestCash, $priceStep['step'] ?? null] as $amount) {
            if ($amount !== null && ($amount->getCurrency()->getCurrencyCode() !== $code || ! $amount->isPositive())) {
                throw new InvalidArgumentException('Amounts must be positive and in the same currency.');
            }
        }

        if ($code === $business->base_currency && (! $enabled || ! $pricedIn)) {
            throw ValidationException::withMessages([
                'currency' => __('The main currency is always accepted and used for prices.'),
            ]);
        }

        if ($code === $business->base_currency && ($priceStep['step'] ?? null) !== null) {
            throw ValidationException::withMessages([
                'price_step' => __('Prices in the main currency are always typed, so they are not rounded.'),
            ]);
        }

        $smallestMinor = $smallestCash?->getMinorAmount()->toInt();
        $row = BusinessCurrency::query()->where('currency', $code)->first();

        return DB::transaction(function () use ($row, $code, $enabled, $pricedIn, $smallestMinor, $priceStep): ?BusinessCurrency {
            if (! $enabled) {
                if ($row !== null && $row->archived_at === null) {
                    $row->forceFill(['archived_at' => now()])->save();
                    $this->audit->record('currency.disabled', $row, after: ['currency' => $code]);
                }

                return $row;
            }

            $stepMinor = $priceStep === null ? $row?->price_step_minor : $priceStep['step']?->getMinorAmount()->toInt();
            $rounding = $priceStep['rounding'] ?? $row->price_rounding ?? RoundingDirection::Nearest;

            $settings = [
                'priced_in' => $pricedIn,
                'smallest_cash_minor' => $smallestMinor,
                'price_step_minor' => $stepMinor,
                'price_rounding' => $rounding->value,
            ];
            $columns = [
                'is_transaction_currency' => $pricedIn,
                'smallest_cash_minor' => $smallestMinor,
                'price_step_minor' => $stepMinor,
                'price_rounding' => $rounding,
            ];

            if ($row === null || $row->archived_at !== null) {
                $row ??= new BusinessCurrency(['currency' => $code, 'position' => BusinessCurrency::query()->count()]);
                $row->forceFill([...$columns, 'archived_at' => null])->save();
                $this->audit->record('currency.enabled', $row, after: ['currency' => $code, ...$settings]);

                return $row;
            }

            $before = [
                'priced_in' => $row->is_transaction_currency,
                'smallest_cash_minor' => $row->smallest_cash_minor,
                'price_step_minor' => $row->price_step_minor,
                'price_rounding' => $row->price_rounding->value,
            ];

            if ($before !== $settings) {
                $row->forceFill($columns)->save();
                $this->audit->record('currency.updated', $row, before: $before, after: $settings);
            }

            return $row;
        });
    }
}

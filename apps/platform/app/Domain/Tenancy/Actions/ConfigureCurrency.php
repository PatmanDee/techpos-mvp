<?php

namespace App\Domain\Tenancy\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Tenancy\Data\NewBusiness;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\BusinessCurrency;
use Brick\Money\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * CUR-01, ADR 0002: enables, disables or changes one of the currencies on
 * offer. The base currency stays enabled and priced in, because every sale
 * is totalled in it. Disabling archives the row, so stored sales and the
 * currency's settings are kept for when it is enabled again.
 */
final readonly class ConfigureCurrency
{
    public function __construct(private Audit $audit) {}

    /**
     * @param  Money|null  $smallestCash  The smallest cash denomination handled; null when no cash is taken in it.
     */
    public function handle(Business $business, string $code, bool $enabled, bool $pricedIn, ?Money $smallestCash): ?BusinessCurrency
    {
        if (! in_array($code, NewBusiness::currencyCodes(), true)) {
            throw new InvalidArgumentException("[{$code}] is not a supported currency.");
        }

        if ($smallestCash !== null && ($smallestCash->getCurrency()->getCurrencyCode() !== $code || ! $smallestCash->isPositive())) {
            throw new InvalidArgumentException('The smallest cash denomination must be a positive amount in the same currency.');
        }

        if ($code === $business->base_currency && (! $enabled || ! $pricedIn)) {
            throw ValidationException::withMessages([
                'currency' => __('The main currency is always accepted and used for prices.'),
            ]);
        }

        $smallestMinor = $smallestCash?->getMinorAmount()->toInt();
        $row = BusinessCurrency::query()->where('currency', $code)->first();

        return DB::transaction(function () use ($row, $code, $enabled, $pricedIn, $smallestMinor): ?BusinessCurrency {
            if (! $enabled) {
                if ($row !== null && $row->archived_at === null) {
                    $row->forceFill(['archived_at' => now()])->save();
                    $this->audit->record('currency.disabled', $row, after: ['currency' => $code]);
                }

                return $row;
            }

            $settings = ['priced_in' => $pricedIn, 'smallest_cash_minor' => $smallestMinor];
            $columns = ['is_transaction_currency' => $pricedIn, 'smallest_cash_minor' => $smallestMinor];

            if ($row === null || $row->archived_at !== null) {
                $row ??= new BusinessCurrency(['currency' => $code, 'position' => BusinessCurrency::query()->count()]);
                $row->forceFill([...$columns, 'archived_at' => null])->save();
                $this->audit->record('currency.enabled', $row, after: ['currency' => $code, ...$settings]);

                return $row;
            }

            $before = ['priced_in' => $row->is_transaction_currency, 'smallest_cash_minor' => $row->smallest_cash_minor];

            if ($before !== $settings) {
                $row->forceFill($columns)->save();
                $this->audit->record('currency.updated', $row, before: $before, after: $settings);
            }

            return $row;
        });
    }
}

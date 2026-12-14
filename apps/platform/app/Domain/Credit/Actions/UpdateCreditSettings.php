<?php

namespace App\Domain\Credit\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Credit\AccountLedger;
use App\Domain\Credit\CreditTerms;
use App\Domain\Customers\Models\Customer;
use App\Support\Translation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CRD-01, ADR 0033: turns credit on for a customer with a limit and days to
 * pay in one account currency, changes them, or turns credit off (null).
 * The account keeps its currency when credit is off; the currency changes
 * only while nothing is owed either way. Audited with the terms only.
 */
final readonly class UpdateCreditSettings
{
    public function __construct(private AccountLedger $ledger, private Audit $audit) {}

    /**
     * @throws ValidationException
     */
    public function handle(Customer $customer, ?CreditTerms $terms, ?string $membershipId): void
    {
        if ($terms !== null && $customer->credit_currency !== null && $customer->credit_currency !== $terms->currency()) {
            $balance = $this->ledger->balanceOf($customer);

            if ($balance !== null && ! $balance->isZero()) {
                throw ValidationException::withMessages(['currency' => Translation::line('backoffice.credit.errors.currency_owed', [
                    'name' => $customer->name,
                    'amount' => $balance->getCurrency()->getCurrencyCode().' '.(string) $balance->abs()->getAmount(),
                ])]);
            }
        }

        $before = self::terms($customer);

        $customer->forceFill($terms === null ? ['credit_enabled' => false] : [
            'credit_enabled' => true,
            'credit_currency' => $terms->currency(),
            'credit_limit_minor' => $terms->limit->getMinorAmount()->toInt(),
            'credit_terms_days' => $terms->days,
        ]);

        if (! $customer->isDirty()) {
            return;
        }

        DB::transaction(function () use ($customer, $before): void {
            $customer->save();
            $this->audit->record('credit.settings_changed', $customer, $before['enabled'] === null ? null : $before, self::terms($customer));
        });
    }

    /**
     * @return array{enabled: bool|null, currency: string|null, limit_minor: int|null, terms_days: int|null}
     */
    private static function terms(Customer $customer): array
    {
        $never = $customer->credit_currency === null && ! $customer->credit_enabled;

        return [
            'enabled' => $never ? null : $customer->credit_enabled,
            'currency' => $customer->credit_currency,
            'limit_minor' => $customer->credit_limit_minor,
            'terms_days' => $customer->credit_terms_days,
        ];
    }
}

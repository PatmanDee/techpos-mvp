<?php

namespace App\Domain\Credit\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Credit\AccountEntryKind;
use App\Domain\Credit\AccountLedger;
use App\Domain\Credit\AccountPost;
use App\Domain\Credit\Models\AccountPayment;
use App\Domain\Currency\CurrentRates;
use App\Domain\Customers\Models\Customer;
use App\Support\Translation;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CRD-03, ADR 0033: a payment against a customer's account, in any
 * currency the business uses, in part or in full; paying more than is owed
 * leaves the customer in credit. Converted once, at the rate in force now
 * (ExchangeRates::convert), and kept with both rates; never recomputed
 * (ADR 0002). The key is the payment's id, so a repeated submit writes once.
 * Audited with the currency and amount only.
 */
final readonly class RecordAccountPayment
{
    public function __construct(private AccountLedger $ledger, private CurrentRates $rates, private Audit $audit) {}

    /**
     * @throws ValidationException
     */
    public function handle(Customer $customer, Money $paid, string $method, ?string $paymentMethodId, ?string $reference, ?string $membershipId, string $key): ?AccountPayment
    {
        $account = $customer->credit_currency
            ?? throw ValidationException::withMessages(['amount' => Translation::line('backoffice.credit.errors.not_enabled', ['name' => $customer->name])]);

        if (AccountPayment::query()->whereKey($key)->exists()) {
            return null;
        }

        $rates = $this->rates->for(null);
        $code = $paid->getCurrency()->getCurrencyCode();

        foreach ([$code, $account] as $currency) {
            if (! $rates->supports($currency)) {
                throw ValidationException::withMessages(['currency' => Translation::line('backoffice.credit.errors.no_rate', ['currency' => $currency])]);
            }
        }

        $amount = $rates->convert($paid, $account);

        if (! $amount->isPositive()) {
            throw ValidationException::withMessages(['amount' => Translation::line('backoffice.credit.errors.amount')]);
        }

        $now = CarbonImmutable::now();

        return DB::transaction(function () use ($customer, $paid, $amount, $rates, $method, $paymentMethodId, $reference, $membershipId, $key, $now, $code, $account): AccountPayment {
            $payment = new AccountPayment([
                'customer_id' => $customer->id,
                'membership_id' => $membershipId,
                'payment_method_id' => $paymentMethodId,
                'method' => $method,
                'currency' => $code,
                'amount_minor' => $paid->getMinorAmount()->toInt(),
                'rate' => (string) $rates->rateFor($code),
                'account_currency' => $account,
                'account_minor' => $amount->getMinorAmount()->toInt(),
                'account_rate' => (string) $rates->rateFor($account),
                'reference' => $reference,
                'occurred_at' => $now,
            ]);
            $payment->id = $key;
            $payment->save();

            $this->ledger->post(new AccountPost(
                customerId: $customer->id,
                amount: $amount->negated(),
                original: $paid->negated(),
                kind: AccountEntryKind::Payment,
                sourceType: 'payment',
                sourceId: $payment->id,
                sourceLineId: $payment->id,
                occurredAt: $now,
                originalRate: $code === $account ? null : $payment->rate,
                accountRate: $code === $account ? null : $payment->account_rate,
                membershipId: $membershipId,
            ));

            $this->audit->record('credit.payment_recorded', $customer, after: [
                'currency' => $code,
                'amount_minor' => $payment->amount_minor,
            ]);

            return $payment;
        });
    }
}

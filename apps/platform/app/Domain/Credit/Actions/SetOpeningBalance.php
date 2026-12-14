<?php

namespace App\Domain\Credit\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Credit\AccountEntryKind;
use App\Domain\Credit\AccountLedger;
use App\Domain\Credit\AccountPost;
use App\Domain\Credit\Models\AccountEntry;
use App\Domain\Customers\Models\Customer;
use App\Support\Translation;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CRD-07, MIG-07, ADR 0033: what the paper credit book says a customer
 * owes, brought in once, dated the day it was written in the book (start
 * of that Harare day) and due after the customer's terms. A second opening
 * balance is refused: a difference is an adjustment. Audited with the
 * currency and amount only.
 */
final readonly class SetOpeningBalance
{
    private const string ZONE = 'Africa/Harare';

    public function __construct(private AccountLedger $ledger, private Audit $audit) {}

    /**
     * @param  string  $amount  Owed, as a decimal in the account currency, above zero.
     * @param  string  $on  The book's date, Y-m-d.
     *
     * @throws ValidationException
     */
    public function handle(Customer $customer, string $amount, string $on, ?string $membershipId): AccountEntry
    {
        $currency = $customer->credit_currency
            ?? throw ValidationException::withMessages(['amount' => Translation::line('backoffice.credit.errors.not_enabled', ['name' => $customer->name])]);
        $amount = Money::of($amount, $currency);

        $at = CarbonImmutable::parse($on, self::ZONE)->startOfDay();

        return DB::transaction(function () use ($customer, $amount, $at, $membershipId): AccountEntry {
            $entry = $this->ledger->post(new AccountPost(
                customerId: $customer->id,
                amount: $amount,
                original: $amount,
                kind: AccountEntryKind::OpeningBalance,
                sourceType: 'opening',
                sourceId: $customer->id,
                sourceLineId: $customer->id,
                occurredAt: $at,
                dueAt: $at->addDays($customer->credit_terms_days ?? 0),
                membershipId: $membershipId,
            ));

            if ($entry === null) {
                throw ValidationException::withMessages(['amount' => Translation::line('backoffice.credit.errors.opening_twice', ['name' => $customer->name])]);
            }

            $this->audit->record('credit.opening_balance', $customer, after: [
                'currency' => $entry->currency,
                'amount_minor' => $entry->amount_minor,
            ]);

            return $entry;
        });
    }
}

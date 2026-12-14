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
 * ADR 0033: a correction to a customer's account in the back office, with a
 * note: above zero adds to what they owe, below zero takes away (a
 * write-off, a charge made twice). A reversing entry: nothing already
 * written changes (ADR 0004). Audited without the note (it may name the
 * customer). The key makes a repeated submit write once.
 */
final readonly class AdjustAccount
{
    public function __construct(private AccountLedger $ledger, private Audit $audit) {}

    /**
     * @param  string  $amount  Signed decimal in the account currency: above zero adds to what is owed.
     *
     * @throws ValidationException
     */
    public function handle(Customer $customer, string $amount, string $note, ?string $membershipId, string $key): ?AccountEntry
    {
        $currency = $customer->credit_currency
            ?? throw ValidationException::withMessages(['amount' => Translation::line('backoffice.credit.errors.not_enabled', ['name' => $customer->name])]);
        $amount = Money::of($amount, $currency);

        return DB::transaction(function () use ($customer, $amount, $note, $membershipId, $key): ?AccountEntry {
            $entry = $this->ledger->post(new AccountPost(
                customerId: $customer->id,
                amount: $amount,
                original: $amount,
                kind: AccountEntryKind::Adjustment,
                sourceType: 'adjustment',
                sourceId: $key,
                sourceLineId: $key,
                occurredAt: CarbonImmutable::now(),
                membershipId: $membershipId,
                note: $note,
            ));

            if ($entry !== null) {
                $this->audit->record('credit.adjusted', $customer, after: [
                    'currency' => $entry->currency,
                    'amount_minor' => $entry->amount_minor,
                ]);
            }

            return $entry;
        });
    }
}

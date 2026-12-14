<?php

namespace App\Domain\Wallet\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Customers\Models\Customer;
use App\Domain\Wallet\Models\WalletEntry;
use App\Domain\Wallet\WalletEntryKind;
use App\Domain\Wallet\WalletLedger;
use App\Domain\Wallet\WalletPost;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * ADR 0032 part 7: a credit or debit made in the back office, to put right
 * an overdraw or a mistake, or to give credit. A reversing entry: nothing
 * already written changes. `wallets.adjust`, with a note, audited without
 * the note (it may name the customer). The key makes a repeated submit
 * write once.
 */
final readonly class AdjustWallet
{
    public function __construct(private WalletLedger $ledger, private Audit $audit) {}

    public function handle(Customer $customer, Money $amount, string $note, ?string $membershipId, string $key): ?WalletEntry
    {
        return DB::transaction(function () use ($customer, $amount, $note, $membershipId, $key): ?WalletEntry {
            $entry = $this->ledger->post(new WalletPost(
                customerId: $customer->id,
                amount: $amount,
                kind: WalletEntryKind::Adjustment,
                sourceType: 'adjustment',
                sourceId: $key,
                sourceLineId: $key,
                occurredAt: CarbonImmutable::now(),
                membershipId: $membershipId,
                note: $note,
            ));

            if ($entry !== null) {
                $this->audit->record('wallet.adjusted', $customer, after: [
                    'currency' => $entry->currency,
                    'amount_minor' => $entry->amount_minor,
                ]);
            }

            return $entry;
        });
    }
}

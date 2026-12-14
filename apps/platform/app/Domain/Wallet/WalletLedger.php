<?php

namespace App\Domain\Wallet;

use App\Domain\Customers\Models\Customer;
use App\Domain\Money\MoneyRuleViolation;
use App\Domain\Money\Wallet as WalletRule;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Wallet\Models\WalletBalance;
use App\Domain\Wallet\Models\WalletEntry;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The store credit ledger (WAL-01, ADR 0032). The only writer of wallet
 * entries and balances: each entry adds its amount to its customer's
 * balance in that currency in the same transaction, in one statement, so
 * two writers at once never lose an update. Works in the current business.
 */
final readonly class WalletLedger
{
    public function __construct(private TenantContext $tenant) {}

    /**
     * Writes the entry and moves the balance. Returns null, and changes
     * nothing, when the entry for that source line was already written.
     */
    public function post(WalletPost $post): ?WalletEntry
    {
        if ($post->amount->isZero()) {
            throw new MoneyRuleViolation('A wallet entry cannot be zero.');
        }

        // Times are stored without their offset, so they go in as UTC.
        $occurredAt = CarbonImmutable::instance($post->occurredAt)->utc();
        $currency = $post->amount->getCurrency()->getCurrencyCode();
        $minor = $post->amount->getMinorAmount()->toInt();

        return DB::transaction(function () use ($post, $occurredAt, $currency, $minor): ?WalletEntry {
            $entry = WalletEntry::query()->firstOrCreate(
                ['source_type' => $post->sourceType, 'source_line_id' => $post->sourceLineId],
                [
                    'customer_id' => $post->customerId,
                    'currency' => $currency,
                    'amount_minor' => $minor,
                    'kind' => $post->kind,
                    'source_id' => $post->sourceId,
                    'store_id' => $post->storeId,
                    'device_id' => $post->deviceId,
                    'membership_id' => $post->membershipId,
                    'note' => $post->note,
                    'occurred_at' => $occurredAt,
                ],
            );

            if (! $entry->wasRecentlyCreated) {
                return null;
            }

            DB::insert(
                'insert into wallet_balances (id, business_id, customer_id, currency, balance_minor, last_entry_at, updated_at)
                 values (?, ?, ?, ?, ?, ?, now())
                 on conflict (business_id, customer_id, currency) do update
                 set balance_minor = wallet_balances.balance_minor + excluded.balance_minor,
                     last_entry_at = greatest(wallet_balances.last_entry_at, excluded.last_entry_at),
                     updated_at = now()',
                [(string) Str::uuid7(), $this->tenant->requireBusinessId(), $post->customerId, $currency, $minor, $occurredAt],
            );

            return $entry;
        });
    }

    /**
     * The customer's balance in each currency they have held, by code.
     *
     * @param  list<string>  $customerIds  The customer and any merged into them.
     * @return list<Money>
     */
    public function balances(array $customerIds): array
    {
        $rows = WalletBalance::query()->whereIn('customer_id', $customerIds)->get();

        return WalletRule::balances($rows->map(
            fn (WalletBalance $b): Money => Money::ofMinor($b->balance_minor, $b->currency),
        )->all());
    }

    /**
     * WAL-01, CUS-05: the customer's balances, counting everyone merged
     * into them, whose older entries may still name them.
     *
     * @return list<Money>
     */
    public function balancesOf(Customer $customer): array
    {
        return $this->balances($customer->ids());
    }

    /**
     * Rebuilds the current business's balances from its entries. Returns
     * how many balances it holds afterwards.
     */
    public function rebuild(): int
    {
        return DB::transaction(function (): int {
            DB::delete('delete from wallet_balances');

            return DB::affectingStatement(
                'insert into wallet_balances (id, business_id, customer_id, currency, balance_minor, last_entry_at, updated_at)
                 select gen_random_uuid(), business_id, customer_id, currency, sum(amount_minor), max(occurred_at), now()
                 from wallet_entries
                 group by business_id, customer_id, currency',
            );
        });
    }
}

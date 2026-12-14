<?php

namespace App\Domain\Credit;

use App\Domain\Credit\Models\AccountBalance;
use App\Domain\Credit\Models\AccountEntry;
use App\Domain\Customers\Models\Customer;
use App\Domain\Money\CreditBook;
use App\Domain\Money\MoneyRuleViolation;
use App\Domain\Tenancy\TenantContext;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The credit book ledger (CRD-01 to CRD-03, ADR 0033). The only writer of
 * account entries and balances: each entry adds its amount to its
 * customer's balance in the same transaction, in one statement, so two
 * writers at once never lose an update. Works in the current business.
 */
final readonly class AccountLedger
{
    public function __construct(private TenantContext $tenant) {}

    /**
     * Writes the entry and moves the balance. Returns null, and changes
     * nothing, when the entry for that source line was already written.
     */
    public function post(AccountPost $post): ?AccountEntry
    {
        if ($post->amount->isZero()) {
            throw new MoneyRuleViolation('An account entry cannot be zero.');
        }

        // Times are stored without their offset, so they go in as UTC.
        $occurredAt = CarbonImmutable::instance($post->occurredAt)->utc();
        $currency = $post->amount->getCurrency()->getCurrencyCode();
        $minor = $post->amount->getMinorAmount()->toInt();

        return DB::transaction(function () use ($post, $occurredAt, $currency, $minor): ?AccountEntry {
            $entry = AccountEntry::query()->firstOrCreate(
                ['source_type' => $post->sourceType, 'source_line_id' => $post->sourceLineId],
                [
                    'customer_id' => $post->customerId,
                    'currency' => $currency,
                    'amount_minor' => $minor,
                    'original_currency' => $post->original->getCurrency()->getCurrencyCode(),
                    'original_minor' => $post->original->getMinorAmount()->toInt(),
                    'original_rate' => $post->originalRate,
                    'account_rate' => $post->accountRate,
                    'kind' => $post->kind,
                    'source_id' => $post->sourceId,
                    'due_at' => $post->dueAt === null ? null : CarbonImmutable::instance($post->dueAt)->utc(),
                    'store_id' => $post->storeId,
                    'device_id' => $post->deviceId,
                    'membership_id' => $post->membershipId,
                    'approved_by_membership_id' => $post->approvedBy,
                    'note' => $post->note,
                    'occurred_at' => $occurredAt,
                ],
            );

            if (! $entry->wasRecentlyCreated) {
                return null;
            }

            DB::insert(
                'insert into account_balances (id, business_id, customer_id, currency, balance_minor, last_entry_at, updated_at)
                 values (?, ?, ?, ?, ?, ?, now())
                 on conflict (business_id, customer_id, currency) do update
                 set balance_minor = account_balances.balance_minor + excluded.balance_minor,
                     last_entry_at = greatest(account_balances.last_entry_at, excluded.last_entry_at),
                     updated_at = now()',
                [(string) Str::uuid7(), $this->tenant->requireBusinessId(), $post->customerId, $currency, $minor, $occurredAt],
            );

            return $entry;
        });
    }

    /**
     * What the customer owes in their account currency, counting everyone
     * merged into them; null when they never had credit.
     */
    public function balanceOf(Customer $customer): ?Money
    {
        if ($customer->credit_currency === null) {
            return null;
        }

        $rows = AccountBalance::query()->whereIn('customer_id', $customer->ids())->where('currency', $customer->credit_currency)->get();

        return CreditBook::balance($customer->credit_currency, $rows->map(
            fn (AccountBalance $b): Money => Money::ofMinor($b->balance_minor, $b->currency),
        )->all());
    }

    /**
     * Every non-zero balance of the customer and anyone merged into them,
     * in any currency, for CUS-05.
     *
     * @return list<Money>
     */
    public function openOf(Customer $customer): array
    {
        $open = [];

        foreach (AccountBalance::query()->whereIn('customer_id', $customer->ids())->where('balance_minor', '<>', 0)->orderBy('currency')->get() as $row) {
            $code = $row->currency;
            $open[$code] = isset($open[$code]) ? $open[$code]->plus(Money::ofMinor($row->balance_minor, $code)) : Money::ofMinor($row->balance_minor, $code);
        }

        return array_values(array_filter($open, fn (Money $m): bool => ! $m->isZero()));
    }

    /**
     * Rebuilds the current business's balances from its entries. Returns
     * how many balances it holds afterwards.
     */
    public function rebuild(): int
    {
        return DB::transaction(function (): int {
            DB::delete('delete from account_balances');

            return DB::affectingStatement(
                'insert into account_balances (id, business_id, customer_id, currency, balance_minor, last_entry_at, updated_at)
                 select gen_random_uuid(), business_id, customer_id, currency, sum(amount_minor), max(occurred_at), now()
                 from account_entries
                 group by business_id, customer_id, currency',
            );
        });
    }
}

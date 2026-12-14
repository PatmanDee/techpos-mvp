<?php

namespace App\Domain\Credit;

use App\Domain\Credit\Models\AccountEntry;
use App\Domain\Customers\Models\Customer;
use App\Domain\Money\CreditBook;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * CRD-06, ADR 0033 part 7: every customer's account as at the end of a
 * Harare day, from the entries that happened by then (by when they
 * happened, however late they synced), aged by CreditBook::aging. Entries
 * of a customer merged into another count for the one they were merged
 * into. Per account currency, never converted; settled accounts are left
 * out. Works in the current business.
 */
final class CreditAging
{
    public const string ZONE = 'Africa/Harare';

    /**
     * @return array{
     *     totals: list<array{currency: string, owed: Money, in_credit: Money, days_0_30: Money, days_31_60: Money, days_61_90: Money, days_90_plus: Money, overdue: Money, customers: int}>,
     *     customers: list<array{id: string, name: string, phone: string|null, currency: string, balance: Money, days_0_30: Money, days_31_60: Money, days_61_90: Money, days_90_plus: Money, overdue: Money, unapplied: Money, over_limit: bool}>
     * }
     */
    public function asAt(CarbonImmutable $day): array
    {
        $day = $day->setTimezone(self::ZONE)->startOfDay();
        $end = $day->addDay();

        $rows = DB::select(
            'select customer_id, currency, amount_minor, occurred_at, due_at
             from account_entries
             where occurred_at < ?
             order by occurred_at, id',
            [$end->utc()->format('Y-m-d H:i:sP')],
        );

        /** @var array<string, string> $survivors */
        $survivors = [];
        /** @var array<string, array{customer: string, currency: string, entries: list<array{amount: Money, age_days: int, overdue: bool}>}> $accounts */
        $accounts = [];

        foreach ($rows as $row) {
            if (! is_object($row) || ! is_string($row->customer_id ?? null) || ! is_string($row->currency ?? null) || ! is_numeric($row->amount_minor ?? null) || ! is_string($row->occurred_at ?? null)) {
                continue;
            }

            $owner = $survivors[$row->customer_id] ??= Customer::survivor($row->customer_id)->id ?? $row->customer_id;
            $key = $owner.'|'.$row->currency;
            $accounts[$key] ??= ['customer' => $owner, 'currency' => $row->currency, 'entries' => []];
            $accounts[$key]['entries'][] = self::aged(
                Money::ofMinor((int) $row->amount_minor, $row->currency),
                CarbonImmutable::parse($row->occurred_at, 'UTC'),
                is_string($row->due_at ?? null) ? CarbonImmutable::parse($row->due_at, 'UTC') : null,
                $day,
            );
        }

        $people = Customer::query()->whereIn('id', array_unique(array_column($accounts, 'customer')))
            ->get(['id', 'name', 'phone', 'erased_at', 'credit_currency', 'credit_limit_minor'])->keyBy('id');
        $customers = [];

        foreach ($accounts as $account) {
            $balance = CreditBook::balance($account['currency'], array_column($account['entries'], 'amount'));

            if ($balance->isZero()) {
                continue;
            }

            $person = $people->get($account['customer']);
            $limit = $person !== null && $person->credit_currency === $account['currency'] && $person->credit_limit_minor !== null
                ? Money::ofMinor($person->credit_limit_minor, $account['currency'])
                : null;
            $customers[] = [
                'id' => $account['customer'],
                'name' => $person === null || $person->erased_at !== null ? '' : $person->name,
                'phone' => $person?->erased_at === null ? $person?->phone : null,
                'currency' => $account['currency'],
                'balance' => $balance,
                ...CreditBook::aging($account['currency'], $account['entries']),
                'over_limit' => $limit !== null && CreditBook::exceeds($balance, $limit),
            ];
        }

        usort($customers, fn (array $a, array $b): int => [mb_strtolower($a['name']), $a['currency'], $a['id']] <=> [mb_strtolower($b['name']), $b['currency'], $b['id']]);

        return ['totals' => self::totals($customers), 'customers' => $customers];
    }

    /**
     * CRD-04: one customer's account, counting everyone merged into them,
     * aged as at the end of a Harare day, in their account currency.
     *
     * @return array{days_0_30: Money, days_31_60: Money, days_61_90: Money, days_90_plus: Money, overdue: Money, unapplied: Money}|null
     */
    public function ofCustomer(Customer $customer, CarbonImmutable $day): ?array
    {
        $currency = $customer->credit_currency;

        if ($currency === null) {
            return null;
        }

        $day = $day->setTimezone(self::ZONE)->startOfDay();
        $entries = AccountEntry::query()->whereIn('customer_id', $customer->ids())->where('currency', $currency)
            ->where('occurred_at', '<', $day->addDay()->utc())->orderBy('occurred_at')->orderBy('id')->get()
            ->map(fn (AccountEntry $entry): array => self::aged(
                Money::ofMinor($entry->amount_minor, $currency),
                CarbonImmutable::instance($entry->occurred_at),
                $entry->due_at === null ? null : CarbonImmutable::instance($entry->due_at),
                $day,
            ))->all();

        return CreditBook::aging($currency, array_values($entries));
    }

    /**
     * An entry as CreditBook::aging takes it: its age in whole Harare days
     * at the end of the day, and whether it was due before that day ended.
     *
     * @return array{amount: Money, age_days: int, overdue: bool}
     */
    private static function aged(Money $amount, CarbonImmutable $at, ?CarbonImmutable $due, CarbonImmutable $day): array
    {
        return [
            'amount' => $amount,
            'age_days' => (int) $at->setTimezone(self::ZONE)->startOfDay()->diffInDays($day),
            'overdue' => $due !== null && $due->lessThan($day->addDay()),
        ];
    }

    /**
     * @param  list<array{currency: string, balance: Money, days_0_30: Money, days_31_60: Money, days_61_90: Money, days_90_plus: Money, overdue: Money}>  $customers
     * @return list<array{currency: string, owed: Money, in_credit: Money, days_0_30: Money, days_31_60: Money, days_61_90: Money, days_90_plus: Money, overdue: Money, customers: int}>
     */
    private static function totals(array $customers): array
    {
        /** @var array<string, list<array{currency: string, balance: Money, days_0_30: Money, days_31_60: Money, days_61_90: Money, days_90_plus: Money, overdue: Money}>> $byCurrency */
        $byCurrency = [];

        foreach ($customers as $customer) {
            $byCurrency[$customer['currency']][] = $customer;
        }

        ksort($byCurrency, SORT_STRING);
        $totals = [];

        foreach ($byCurrency as $currency => $group) {
            $balances = array_column($group, 'balance');
            $totals[] = [
                'currency' => $currency,
                'owed' => CreditBook::balance($currency, array_filter($balances, fn (Money $m): bool => $m->isPositive())),
                'in_credit' => CreditBook::balance($currency, array_filter($balances, fn (Money $m): bool => $m->isNegative()))->negated(),
                'days_0_30' => CreditBook::balance($currency, array_map(fn (array $c): Money => $c['days_0_30'], $group)),
                'days_31_60' => CreditBook::balance($currency, array_map(fn (array $c): Money => $c['days_31_60'], $group)),
                'days_61_90' => CreditBook::balance($currency, array_map(fn (array $c): Money => $c['days_61_90'], $group)),
                'days_90_plus' => CreditBook::balance($currency, array_map(fn (array $c): Money => $c['days_90_plus'], $group)),
                'overdue' => CreditBook::balance($currency, array_map(fn (array $c): Money => $c['overdue'], $group)),
                'customers' => count($group),
            ];
        }

        return $totals;
    }
}

<?php

namespace App\Domain\Wallet;

use App\Domain\Customers\Models\Customer;
use App\Domain\Money\Wallet;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * WAL-05, ADR 0032 part 6: every customer's store credit as at the end of
 * a Harare day, from the entries that happened by then (by device time,
 * however late they synced). Per currency, never converted: what the shop
 * owes, what customers have overdrawn, and how many customers hold a
 * balance. Zero balances are left out. Works in the current business.
 */
final class WalletLiability
{
    public const string ZONE = 'Africa/Harare';

    /**
     * @return array{
     *     totals: list<array{currency: string, owed: Money, overdrawn: Money, customers: int}>,
     *     customers: list<array{id: string, name: string, phone: string|null, balances: list<Money>}>
     * }
     */
    public function asAt(CarbonImmutable $day): array
    {
        $end = $day->setTimezone(self::ZONE)->startOfDay()->addDay()->utc();

        $rows = DB::select(
            'select customer_id, currency, sum(amount_minor) as balance
             from wallet_entries
             where occurred_at < ?
             group by customer_id, currency
             having sum(amount_minor) <> 0',
            [$end->format('Y-m-d H:i:sP')],
        );

        /** @var array<string, list<Money>> $byCustomer */
        $byCustomer = [];
        /** @var array<string, array{owed: list<Money>, overdrawn: list<Money>, customers: int}> $byCurrency */
        $byCurrency = [];

        foreach ($rows as $row) {
            if (! is_object($row) || ! is_string($row->customer_id ?? null) || ! is_string($row->currency ?? null) || ! is_numeric($row->balance ?? null)) {
                continue;
            }

            $balance = Money::ofMinor((int) $row->balance, $row->currency);
            $byCustomer[$row->customer_id][] = $balance;
            $byCurrency[$row->currency] ??= ['owed' => [], 'overdrawn' => [], 'customers' => 0];
            $byCurrency[$row->currency][$balance->isNegative() ? 'overdrawn' : 'owed'][] = $balance;
            $byCurrency[$row->currency]['customers']++;
        }

        ksort($byCurrency, SORT_STRING);
        $totals = [];

        foreach ($byCurrency as $currency => $group) {
            $totals[] = [
                'currency' => $currency,
                'owed' => Wallet::balances($group['owed'])[0] ?? Money::zero($currency),
                'overdrawn' => Wallet::balances($group['overdrawn'])[0] ?? Money::zero($currency),
                'customers' => $group['customers'],
            ];
        }

        $people = Customer::query()->whereIn('id', array_keys($byCustomer))->get(['id', 'name', 'phone', 'erased_at'])->keyBy('id');
        $customers = [];

        foreach ($byCustomer as $id => $balances) {
            $person = $people->get($id);
            $customers[] = [
                'id' => $id,
                'name' => $person === null || $person->erased_at !== null ? '' : $person->name,
                'phone' => $person?->phone,
                'balances' => Wallet::balances($balances),
            ];
        }

        usort($customers, fn (array $a, array $b): int => [mb_strtolower($a['name']), $a['id']] <=> [mb_strtolower($b['name']), $b['id']]);

        return ['totals' => $totals, 'customers' => $customers];
    }
}

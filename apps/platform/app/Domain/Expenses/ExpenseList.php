<?php

namespace App\Domain\Expenses;

use App\Domain\Expenses\Data\ExpenseFilters;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Money\CustomerSpend;
use App\Domain\Shifts\CashEventKind;
use App\Domain\Shifts\CashEventReason;
use App\Domain\Shifts\Models\CashEvent;
use App\Domain\Tax\TaxRates;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The Expenses page (EXP-01, ADR 0035): each expense, newest day first,
 * with its reversal if any; the total in the base currency; and the till
 * pay-outs the office may still record as expenses. Reads the current
 * business.
 */
final class ExpenseList
{
    /**
     * Expenses without the reversing rows, which show on the expense they undo.
     *
     * @return Builder<Expense>
     */
    public function query(ExpenseFilters $filters): Builder
    {
        $reversal = fn (string $column): QueryBuilder => DB::table('expenses as r')->select($column)->whereColumn('r.reverses_id', 'expenses.id')->limit(1);

        return $this->filtered($filters)
            ->whereNull('expenses.reverses_id')
            ->select('expenses.*')
            ->selectSub(DB::table('stores')->select('name')->whereColumn('stores.id', 'expenses.store_id')->limit(1), 'store_name')
            ->selectSub(DB::table('memberships')->select('display_name')->whereColumn('memberships.id', 'expenses.membership_id')->limit(1), 'member_name')
            ->selectSub(DB::table('cash_events')->join('devices', 'devices.id', '=', 'cash_events.device_id')->select('devices.name')->whereColumn('cash_events.id', 'expenses.cash_event_id')->limit(1), 'till_name')
            ->selectSub($reversal('r.note'), 'reversed_note')
            ->selectSub($reversal('r.id'), 'reversed_id')
            ->orderByDesc('expenses.spent_on')
            ->orderByDesc('expenses.created_at')
            ->orderByDesc('expenses.id');
    }

    /**
     * The total in the base currency, each at its stored rate, rounded once.
     */
    public function total(ExpenseFilters $filters, string $base): Money
    {
        return CustomerSpend::of($this->amounts($filters), $base)->inBase;
    }

    /**
     * What was spent per currency and stored rate, reversals included, so a
     * reversed expense counts nothing.
     *
     * @return list<array{0: Money, 1: string}>
     */
    public function amounts(ExpenseFilters $filters): array
    {
        $amounts = [];

        foreach ($this->filtered($filters)->selectRaw('currency, rate, sum(amount_minor)::bigint as total')->groupBy('currency', 'rate')->toBase()->get() as $row) {
            $amounts[] = [Money::ofMinor(self::string($row->total), self::string($row->currency)), self::string($row->rate)];
        }

        return $amounts;
    }

    /**
     * Till pay-outs with a reason that may be an expense and none recorded.
     *
     * @return Builder<CashEvent>
     */
    public function payOuts(ExpenseFilters $filters): Builder
    {
        $reasons = array_values(array_filter(CashEventReason::cases(), fn (CashEventReason $r): bool => $r->mayBeExpense()));

        return CashEvent::query()
            ->where('cash_events.kind', CashEventKind::PayOut->value)
            ->whereIn('cash_events.reason', array_map(fn (CashEventReason $r): string => $r->value, $reasons))
            ->whereNotExists(fn (QueryBuilder $q) => $q->from('expenses')->whereColumn('expenses.cash_event_id', 'cash_events.id'))
            ->when($filters->store !== null && $filters->store !== ExpenseFilters::WHOLE_BUSINESS, fn (Builder $q) => $q->where('cash_events.store_id', $filters->store))
            ->when($filters->from !== null, fn (Builder $q) => $q->where('cash_events.device_created_at', '>=', $filters->from?->shiftTimezone(TaxRates::TIMEZONE)->startOfDay()->utc()))
            ->when($filters->to !== null, fn (Builder $q) => $q->where('cash_events.device_created_at', '<', $filters->to?->shiftTimezone(TaxRates::TIMEZONE)->startOfDay()->addDay()->utc()))
            ->select('cash_events.*')
            ->selectSub(DB::table('devices')->select('name')->whereColumn('devices.id', 'cash_events.device_id')->limit(1), 'till_name')
            ->selectSub(DB::table('memberships')->select('display_name')->whereColumn('memberships.id', 'cash_events.membership_id')->limit(1), 'member_name')
            ->orderByDesc('cash_events.device_created_at')
            ->orderByDesc('cash_events.id');
    }

    /**
     * @return Builder<Expense>
     */
    private function filtered(ExpenseFilters $filters): Builder
    {
        return Expense::query()
            ->when($filters->store === ExpenseFilters::WHOLE_BUSINESS, fn (Builder $q) => $q->whereNull('expenses.store_id'))
            ->when($filters->store !== null && $filters->store !== ExpenseFilters::WHOLE_BUSINESS, fn (Builder $q) => $q->where('expenses.store_id', $filters->store))
            ->when($filters->category !== null, fn (Builder $q) => $q->where('expenses.category', $filters->category?->value))
            ->when($filters->from !== null, fn (Builder $q) => $q->where('expenses.spent_on', '>=', $filters->from?->format('Y-m-d')))
            ->when($filters->to !== null, fn (Builder $q) => $q->where('expenses.spent_on', '<=', $filters->to?->format('Y-m-d')));
    }

    private static function string(mixed $value): string
    {
        return is_string($value) || is_int($value) ? (string) $value : '';
    }
}

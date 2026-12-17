<?php

namespace App\Domain\Payments;

use App\Domain\Payments\Data\PaymentCheckFilters;
use App\Domain\Payments\Models\CheckedTender;
use App\Domain\Tax\TaxRates;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Sales ▸ Payment checks (PAY-11, LPV-06, ADR 0036): the electronic
 * payments of checked methods, newest first, with totals per method and
 * currency, and the unverified amounts by cashier. Amounts are never
 * converted. Voided sales are listed but never counted in a total.
 */
final class PaymentCheckList
{
    /** After this many days an unverified payment is worth a notice. */
    public const int OLD_DAYS = 3;

    /**
     * @return Builder<CheckedTender>
     */
    public function query(PaymentCheckFilters $filters): Builder
    {
        $query = $this->inScope($filters);

        match ($filters->status) {
            null => null,
            CheckStatus::Unverified => $query->whereNull('checked_tenders.result')->where('checked_tenders.voided', false),
            CheckStatus::Accepted => $query->where('checked_tenders.result', CheckResult::Accepted->value)->where('checked_tenders.voided', false),
            CheckStatus::NotReceived => $query->where('checked_tenders.result', CheckResult::NotReceived->value)->where('checked_tenders.voided', false),
            CheckStatus::Reused => $query->where('checked_tenders.reused', true),
            CheckStatus::Voided => $query->where('checked_tenders.voided', true),
        };

        return $this->named($query)
            ->orderByDesc('checked_tenders.occurred_at')
            ->orderByDesc('checked_tenders.id');
    }

    /**
     * One payment, with its names.
     */
    public function find(string $tenderId): CheckedTender
    {
        return $this->named(CheckedTender::list())->where('checked_tenders.id', $tenderId)->firstOrFail();
    }

    /**
     * The other payments with the same reference, voided sales included, so
     * a person can see the whole story.
     *
     * @return list<CheckedTender>
     */
    public function sameReference(CheckedTender $tender): array
    {
        if ($tender->reference_key === null) {
            return [];
        }

        return array_values($this->named(CheckedTender::list())
            ->where('checked_tenders.payment_method_id', $tender->payment_method_id)
            ->where('checked_tenders.reference_key', $tender->reference_key)
            ->where('checked_tenders.id', '<>', $tender->id)
            ->orderBy('checked_tenders.occurred_at')
            ->limit(20)
            ->get()->all());
    }

    /**
     * Per method and currency, for every status whatever the list is
     * filtered to.
     *
     * @return list<array{payment_method_id: string, currency: string, taken: string, accepted: string, not_received: string, unverified: string, unverified_count: int}>
     */
    public function totals(PaymentCheckFilters $filters): array
    {
        $rows = $this->inScope($filters)->where('checked_tenders.voided', false)
            ->selectRaw('payment_method_id, method, currency, sum(amount_minor)::bigint as taken,
                coalesce(sum(amount_minor) filter (where result = ?), 0)::bigint as accepted,
                coalesce(sum(amount_minor) filter (where result = ?), 0)::bigint as not_received,
                coalesce(sum(amount_minor) filter (where result is null), 0)::bigint as unverified,
                count(*) filter (where result is null) as unverified_count', [CheckResult::Accepted->value, CheckResult::NotReceived->value])
            ->groupBy('payment_method_id', 'method', 'currency')->orderBy('method')->orderBy('currency')->toBase()->get();
        $totals = [];

        foreach ($rows as $row) {
            $currency = self::string($row->currency);
            $totals[] = [
                'payment_method_id' => self::string($row->payment_method_id),
                'currency' => $currency,
                'taken' => self::amount($row->taken, $currency),
                'accepted' => self::amount($row->accepted, $currency),
                'not_received' => self::amount($row->not_received, $currency),
                'unverified' => self::amount($row->unverified, $currency),
                'unverified_count' => self::int($row->unverified_count),
            ];
        }

        return $totals;
    }

    /**
     * LPV-06: the amounts nobody has checked, by who took them, largest
     * count first.
     *
     * @return list<array{name: string|null, currency: string, amount: string, count: int}>
     */
    public function unverifiedByCashier(PaymentCheckFilters $filters): array
    {
        $rows = $this->inScope($filters)->where('checked_tenders.voided', false)->whereNull('checked_tenders.result')
            ->selectRaw('member_id, currency, sum(amount_minor)::bigint as total, count(*) as payments,
                (select display_name from memberships where memberships.id = checked_tenders.member_id) as name')
            ->groupBy('member_id', 'currency')->orderByDesc('payments')->orderBy('name')->orderBy('currency')->toBase()->get();
        $cashiers = [];

        foreach ($rows as $row) {
            $currency = self::string($row->currency);
            $cashiers[] = [
                'name' => is_string($row->name) ? $row->name : null,
                'currency' => $currency,
                'amount' => self::amount($row->total, $currency),
                'count' => self::int($row->payments),
            ];
        }

        return $cashiers;
    }

    /**
     * SHF-09: what a shift took by each checked method, by result, keyed
     * "method|currency". A sale voided since is left out.
     *
     * @return array<string, array{accepted: string, not_received: string, unverified: string}>
     */
    public function ofShift(string $shiftId): array
    {
        $rows = CheckedTender::list()->where('checked_tenders.shift_id', $shiftId)->where('checked_tenders.voided', false)
            ->selectRaw('method, currency,
                coalesce(sum(amount_minor) filter (where result = ?), 0)::bigint as accepted,
                coalesce(sum(amount_minor) filter (where result = ?), 0)::bigint as not_received,
                coalesce(sum(amount_minor) filter (where result is null), 0)::bigint as unverified', [CheckResult::Accepted->value, CheckResult::NotReceived->value])
            ->groupBy('method', 'currency')->toBase()->get();
        $methods = [];

        foreach ($rows as $row) {
            $currency = self::string($row->currency);
            $methods[self::string($row->method).'|'.$currency] = [
                'accepted' => self::amount($row->accepted, $currency),
                'not_received' => self::amount($row->not_received, $currency),
                'unverified' => self::amount($row->unverified, $currency),
            ];
        }

        return $methods;
    }

    /**
     * For the bell: undecided payments older than OLD_DAYS, and undecided
     * ones whose reference was used more than once.
     *
     * @return array{old: int, reused: int}
     */
    public function attention(): array
    {
        $row = CheckedTender::list()->where('checked_tenders.voided', false)->whereNull('checked_tenders.result')
            ->selectRaw('count(*) filter (where occurred_at < ?) as old, count(*) filter (where reused) as reused', [now()->subDays(self::OLD_DAYS)])
            ->toBase()->first();

        return ['old' => self::int($row->old ?? 0), 'reused' => self::int($row->reused ?? 0)];
    }

    /**
     * @return Builder<CheckedTender>
     */
    private function inScope(PaymentCheckFilters $filters): Builder
    {
        $day = fn (?CarbonImmutable $day): ?CarbonImmutable => $day?->shiftTimezone(TaxRates::TIMEZONE)->startOfDay();

        return CheckedTender::list()
            ->when($filters->store !== null, fn (Builder $q) => $q->where('checked_tenders.store_id', $filters->store))
            ->when($filters->cashier !== null, fn (Builder $q) => $q->where('checked_tenders.member_id', $filters->cashier))
            ->when($filters->method !== null, fn (Builder $q) => $q->where('checked_tenders.payment_method_id', $filters->method))
            ->when($filters->from !== null, fn (Builder $q) => $q->where('checked_tenders.occurred_at', '>=', $day($filters->from)?->utc()))
            ->when($filters->to !== null, fn (Builder $q) => $q->where('checked_tenders.occurred_at', '<', $day($filters->to)?->addDay()->utc()));
    }

    /**
     * @param  Builder<CheckedTender>  $query
     * @return Builder<CheckedTender>
     */
    private function named(Builder $query): Builder
    {
        $check = DB::table('payment_checks')->whereColumn('payment_checks.id', 'checked_tenders.check_id')->limit(1);

        return $query->select('checked_tenders.*')
            ->selectSub(DB::table('stores')->select('name')->whereColumn('stores.id', 'checked_tenders.store_id')->limit(1), 'store_name')
            ->selectSub(DB::table('memberships')->select('display_name')->whereColumn('memberships.id', 'checked_tenders.member_id')->limit(1), 'member_name')
            ->selectSub((clone $check)->select('reason'), 'decided_reason')
            ->selectSub((clone $check)->join('memberships', 'memberships.id', '=', 'payment_checks.membership_id')->select('memberships.display_name'), 'decided_by');
    }

    private static function amount(mixed $minor, string $currency): string
    {
        return (string) Money::ofMinor(self::int($minor), $currency)->getAmount();
    }

    /** PostgreSQL bigint aggregates can arrive as numeric strings. */
    private static function int(mixed $value): int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : 0);
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}

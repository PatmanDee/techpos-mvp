<?php

namespace App\Domain\Shifts;

use App\Domain\Shifts\Data\ShiftFilters;
use App\Domain\Shifts\Models\Shift;
use App\Domain\Shifts\Models\ShiftResult;
use App\Domain\Tax\TaxRates;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Sales ▸ Shifts (ADR 0034, the Loyverse addition): every till shift of the
 * business, newest first, with its status and, once closed, per currency
 * what the server worked out (shift_results). Reads the current business.
 */
final class ShiftList
{
    /** An open shift is mentioned on the bell after this many hours. */
    public const int STALE_HOURS = 24;

    /**
     * @return Builder<Shift>
     */
    public function query(ShiftFilters $filters): Builder
    {
        $closing = fn (string $column): QueryBuilder => DB::table('shift_counts')
            ->select($column)
            ->whereColumn('shift_counts.shift_id', 'shifts.id')
            ->whereIn('shift_counts.kind', [CountKind::Close->value, CountKind::OfficeClose->value])
            ->orderBy('shift_counts.device_created_at')
            ->limit(1);

        $query = Shift::query()
            ->select('shifts.*')
            ->selectSub($closing('shift_counts.device_created_at'), 'closed_at')
            ->selectSub($closing('shift_counts.kind'), 'closed_kind')
            ->selectSub(DB::table('memberships')->select('display_name')->whereColumn('memberships.id', 'shifts.opened_by_membership_id')->limit(1), 'opened_by_name')
            ->selectSub(DB::table('devices')->select('name')->whereColumn('devices.id', 'shifts.device_id')->limit(1), 'device_name')
            ->selectSub(DB::table('stores')->select('name')->whereColumn('stores.id', 'shifts.store_id')->limit(1), 'store_name')
            ->orderByDesc('shifts.device_created_at')
            ->orderByDesc('shifts.id');

        if ($filters->storeId !== null) {
            $query->where('shifts.store_id', $filters->storeId);
        }

        if ($filters->deviceId !== null) {
            $query->where('shifts.device_id', $filters->deviceId);
        }

        if ($filters->membershipId !== null) {
            $member = $filters->membershipId;
            $query->where(fn (Builder $q) => $q->where('shifts.opened_by_membership_id', $member)
                ->orWhereExists(fn (QueryBuilder $s) => $s->from('sales')->whereColumn('sales.shift_id', 'shifts.id')->where('sales.cashier_membership_id', $member)));
        }

        if ($filters->from !== null) {
            $query->where('shifts.device_created_at', '>=', $filters->from->setTimezone(TaxRates::TIMEZONE)->startOfDay()->utc());
        }

        if ($filters->to !== null) {
            $query->where('shifts.device_created_at', '<', $filters->to->setTimezone(TaxRates::TIMEZONE)->startOfDay()->addDay()->utc());
        }

        $closed = fn (QueryBuilder $s) => $s->from('shift_counts')->whereColumn('shift_counts.shift_id', 'shifts.id')
            ->whereIn('shift_counts.kind', [CountKind::Close->value, CountKind::OfficeClose->value]);

        if ($filters->status === 'open') {
            $query->whereNotExists($closed);
        } elseif ($filters->status === 'closed') {
            $query->whereExists($closed);
        }

        if ($filters->overOnly) {
            $query->whereExists(fn (QueryBuilder $s) => $s->from('shift_results')->whereColumn('shift_results.shift_id', 'shifts.id')->where('over_threshold', true));
        }

        return $query;
    }

    /**
     * Each shift's results per currency, by shift id.
     *
     * @param  list<string>  $shiftIds
     * @return array<string, list<ShiftResult>>
     */
    public function results(array $shiftIds): array
    {
        $out = [];

        foreach (ShiftResult::query()->whereIn('shift_id', $shiftIds)->orderBy('currency')->get() as $result) {
            $out[$result->shift_id][] = $result;
        }

        return $out;
    }

    /**
     * Open shifts opened more than a day ago (the bell).
     */
    public function staleOpen(): int
    {
        return $this->query(new ShiftFilters(status: 'open'))
            ->where('shifts.device_created_at', '<', CarbonImmutable::now()->subHours(self::STALE_HOURS))
            ->count();
    }

    public static function status(Shift $shift): string
    {
        $kind = $shift->getAttribute('closed_kind');

        return match ($kind) {
            CountKind::Close->value => 'closed',
            CountKind::OfficeClose->value => 'closed_by_office',
            default => 'open',
        };
    }

    public static function amount(int $minor, string $currency): string
    {
        return (string) Money::ofMinor($minor, $currency)->getAmount();
    }
}

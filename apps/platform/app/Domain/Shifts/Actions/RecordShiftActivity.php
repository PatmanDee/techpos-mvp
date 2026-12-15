<?php

namespace App\Domain\Shifts\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Cash\Models\CashMovement;
use App\Domain\Expenses\Actions\RecordTillExpense;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Money\CashUp;
use App\Domain\Shifts\CashDefaults;
use App\Domain\Shifts\CashEventKind;
use App\Domain\Shifts\CountKind;
use App\Domain\Shifts\Models\CashEvent;
use App\Domain\Shifts\Models\Shift;
use App\Domain\Shifts\Models\ShiftCount;
use App\Domain\Shifts\Models\ShiftFlag;
use App\Domain\Shifts\Models\ShiftResult;
use App\Domain\Shifts\ShiftCash;
use App\Domain\Shifts\ShiftFlagReason;
use App\Domain\Tenancy\Models\BusinessCurrency;
use Brick\Money\Money;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * What the server does with a till's shift, count or cash event once it is
 * stored (SHF-01, SHF-02, SHF-04 to SHF-07, SHF-10, ADR 0034). Nothing is
 * refused (ADR 0006): each method returns the flags it wrote, and writes
 * each flag, movement and result once, so a re-check changes nothing.
 *
 * - A shift opened while the till's last shift is still open is flagged.
 * - An opening count is the float, audited.
 * - A close works out per currency the float, expected, counted and the
 *   variance (Money\CashUp), keeps them in shift_results, and checks the
 *   threshold and its approval (SHF-07). A second close is flagged.
 * - A pay-in, pay-out or drop writes its cash movement into the shift; a
 *   no-sale writes none. Each is audited and checked against the role. A
 *   pay-out for an expense also makes the expense (SHF-03, ADR 0035).
 *
 * Audit entries hold currencies, amounts and reason codes, never a note.
 */
final readonly class RecordShiftActivity
{
    public function __construct(private ShiftCash $cash, private RecordTillExpense $expense, private Audit $audit) {}

    /**
     * @return list<string>
     */
    public function afterShift(Shift $shift): array
    {
        $earlier = Shift::query()
            ->where('device_id', $shift->device_id)
            ->whereKeyNot($shift->id)
            ->where('device_created_at', '<=', $shift->device_created_at)
            ->whereNotExists(fn (QueryBuilder $q) => $q->from('shift_counts')
                ->whereColumn('shift_counts.shift_id', 'shifts.id')
                ->whereIn('kind', [CountKind::Close->value, CountKind::OfficeClose->value])
                ->where('shift_counts.device_created_at', '<=', $shift->device_created_at))
            ->orderByDesc('device_created_at')
            ->first();

        return $earlier === null ? [] : $this->flag($shift->id, 'shift', $shift->id, ShiftFlagReason::ShiftOverlap, ['open_shift_id' => $earlier->id]);
    }

    /**
     * @return list<string>
     */
    public function afterCount(ShiftCount $count): array
    {
        $shift = Shift::query()->find($count->shift_id);

        if ($shift === null) {
            return $this->flag($count->shift_id, 'shift_count', $count->id, ShiftFlagReason::ShiftMissing, []);
        }

        return match ($count->kind) {
            CountKind::Open => $this->opened($shift, $count),
            CountKind::Mid => [],
            CountKind::Close, CountKind::OfficeClose => $this->closed($shift, $count),
        };
    }

    /**
     * @return list<string>
     */
    public function afterCashEvent(CashEvent $event): array
    {
        $flags = [];

        if ($event->shift_id === null || ! Shift::query()->whereKey($event->shift_id)->exists()) {
            $flags = $this->flag($event->shift_id, 'cash_event', $event->id, ShiftFlagReason::ShiftMissing, []);
        }

        // SHF-02: the person had the right, or someone with it approved with their PIN.
        $approver = self::member($event->approved_by_membership_id);
        $approved = $approver?->can($event->kind->permission()) === true && $approver->can(Permission::ApproveOverrides);

        if (! $approved && self::member($event->membership_id)?->can($event->kind->permission()) !== true) {
            $flags = [...$flags, ...$this->flag($event->shift_id, 'cash_event', $event->id, ShiftFlagReason::CashNotAllowed, ['membership_id' => $event->membership_id])];
        }

        $direction = $event->kind->direction();

        if ($direction !== 0 && $event->currency !== null && $event->amount_minor !== null) {
            $amount = Money::ofMinor($event->amount_minor, $event->currency);

            CashMovement::query()->firstOrCreate(
                ['source_type' => 'cash_event', 'source_id' => $event->id, 'currency' => $event->currency],
                [
                    'store_id' => $event->store_id,
                    'device_id' => $event->device_id,
                    'shift_id' => $event->shift_id,
                    'amount_minor' => ($direction < 0 ? $amount->negated() : $amount)->getMinorAmount()->toInt(),
                    'reason' => $event->kind->movementReason(),
                    'occurred_at' => $event->device_created_at,
                ],
            );
        }

        foreach ($this->expense->handle($event) as $reason) {
            $flags = [...$flags, ...$this->flag($event->shift_id, 'cash_event', $event->id, $reason, [])];
        }

        $this->audit->record($event->kind->auditAction(), $event, after: match ($event->kind) {
            CashEventKind::PayIn, CashEventKind::PayOut => ['currency' => $event->currency, 'amount_minor' => $event->amount_minor, 'reason' => $event->reason?->value]
                + (RecordTillExpense::isExpense($event) ? ['category' => RecordTillExpense::category($event)->value] : []),
            CashEventKind::Drop => ['currency' => $event->currency, 'amount_minor' => $event->amount_minor],
            CashEventKind::NoSale => [],
        });

        return $flags;
    }

    /**
     * @return list<string>
     */
    private function opened(Shift $shift, ShiftCount $count): array
    {
        $this->audit->record('shift.opened', $shift, after: ['float' => self::byCode($this->cash->counted($count))]);

        return [];
    }

    /**
     * @return list<string>
     */
    private function closed(Shift $shift, ShiftCount $count): array
    {
        $earlier = ShiftCount::query()->where('shift_id', $shift->id)->whereKeyNot($count->id)
            ->whereIn('kind', [CountKind::Close->value, CountKind::OfficeClose->value])->exists();

        if ($earlier || ShiftResult::query()->where('shift_id', $shift->id)->exists()) {
            return $this->flag($shift->id, 'shift_count', $count->id, ShiftFlagReason::AlreadyClosed, []);
        }

        if ($count->kind === CountKind::OfficeClose) {
            $this->audit->record('shift.closed_by_office', $shift, after: []);

            return [];
        }

        $float = self::byCode($this->cash->float($shift->id));
        $expected = $this->cash->expected($shift->id);
        $counted = $this->cash->counted($count);
        $countedBy = self::byCode($counted);
        $expectedBy = self::byCode($expected);
        $thresholds = BusinessCurrency::query()->get()->keyBy('currency');
        $variances = CashUp::variance($counted, $expected);
        $over = [];

        foreach ($variances as $variance) {
            $code = $variance->getCurrency()->getCurrencyCode();
            $currency = $thresholds->get($code);
            $threshold = $currency instanceof BusinessCurrency ? CashDefaults::threshold($currency) : CashDefaults::thresholdFor($code);
            $isOver = CashUp::overThreshold($variance, Money::ofMinor($threshold, $code));

            ShiftResult::query()->create([
                'shift_id' => $shift->id,
                'count_id' => $count->id,
                'currency' => $code,
                'float_minor' => $float[$code] ?? 0,
                'expected_minor' => $expectedBy[$code] ?? 0,
                'counted_minor' => $countedBy[$code] ?? 0,
                'variance_minor' => $variance->getMinorAmount()->toInt(),
                'threshold_minor' => $threshold,
                'over_threshold' => $isOver,
            ]);

            if ($isOver) {
                $over[$code] = $variance->getMinorAmount()->toInt();
            }
        }

        $flags = [];

        if ($over !== []) {
            $approver = self::member($count->approved_by_membership_id);

            if ($approver?->can(Permission::ApproveOverrides) === true && trim((string) $count->reason) !== '') {
                $this->audit->record('shift.variance_approved', $shift, after: ['variance' => $over, 'approver' => $approver->display_name]);
            } else {
                $flags = $this->flag($shift->id, 'shift_count', $count->id, ShiftFlagReason::VarianceUnapproved, ['variance' => $over]);
            }
        }

        if ($count->expected !== null && self::differs($count->expected, $expectedBy)) {
            $flags = [...$flags, ...$this->flag($shift->id, 'shift_count', $count->id, ShiftFlagReason::ExpectedDiffers, ['till' => $count->expected, 'server' => $expectedBy])];
        }

        $this->audit->record('shift.closed', $shift, after: ['variance' => self::byCode($variances)]);

        return $flags;
    }

    /**
     * @param  array<string, int>  $till
     * @param  array<string, int>  $server
     */
    private static function differs(array $till, array $server): bool
    {
        foreach (array_unique([...array_keys($till), ...array_keys($server)]) as $code) {
            if (($till[$code] ?? 0) !== ($server[$code] ?? 0)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<Money>  $amounts
     * @return array<string, int>
     */
    private static function byCode(array $amounts): array
    {
        $out = [];

        foreach ($amounts as $amount) {
            $out[$amount->getCurrency()->getCurrencyCode()] = $amount->getMinorAmount()->toInt();
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $details
     * @return list<string>
     */
    private function flag(?string $shiftId, string $sourceType, string $sourceId, ShiftFlagReason $reason, array $details): array
    {
        ShiftFlag::query()->firstOrCreate(
            ['source_type' => $sourceType, 'source_id' => $sourceId, 'reason' => $reason->value],
            ['shift_id' => $shiftId, 'details' => $details],
        );

        return [$reason->value];
    }

    private static function member(?string $id): ?Membership
    {
        return $id === null ? null : Membership::query()->with('role')->find($id);
    }
}

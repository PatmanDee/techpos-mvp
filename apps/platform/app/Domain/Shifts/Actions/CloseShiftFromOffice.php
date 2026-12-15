<?php

namespace App\Domain\Shifts\Actions;

use App\Domain\Shifts\CountKind;
use App\Domain\Shifts\Models\Shift;
use App\Domain\Shifts\Models\ShiftCount;
use App\Support\Translation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ADR 0034: closes a till's shift from the back office with no count, for
 * a till that was lost, broken or wiped while its shift was open. Written
 * as a count of kind office_close with a reason, so nothing is changed
 * (ADR 0004). No cash is counted and no result is written; a close that
 * arrives from the till later is kept and flagged already_closed. Audited.
 */
final readonly class CloseShiftFromOffice
{
    public function __construct(private RecordShiftActivity $activity) {}

    /**
     * @throws ValidationException
     */
    public function handle(Shift $shift, string $reason, ?string $membershipId): ShiftCount
    {
        return DB::transaction(function () use ($shift, $reason, $membershipId): ShiftCount {
            Shift::query()->whereKey($shift->id)->lockForUpdate()->first();

            $closed = ShiftCount::query()->where('shift_id', $shift->id)
                ->whereIn('kind', [CountKind::Close->value, CountKind::OfficeClose->value])->exists();

            if ($closed) {
                throw ValidationException::withMessages(['reason' => Translation::line('backoffice.shifts.errors.closed')]);
            }

            $count = new ShiftCount;
            $count->forceFill([
                'id' => (string) Str::uuid7(),
                'shift_id' => $shift->id,
                'kind' => CountKind::OfficeClose,
                // No till, but the shop: its stream tells the till the shift is closed.
                'store_id' => $shift->store_id,
                'membership_id' => $membershipId,
                'reason' => $reason,
                'device_created_at' => CarbonImmutable::now(),
            ])->save();

            $this->activity->afterCount($count);

            return $count;
        });
    }
}

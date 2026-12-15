<?php

namespace App\Domain\Shifts;

use App\Domain\Cash\Models\CashMovement;
use App\Domain\Money\CashUp;
use App\Domain\Shifts\Models\ShiftCount;
use App\Domain\Shifts\Models\ShiftCountLine;
use Brick\Money\Money;

/**
 * A shift's cash as the server sees it (SHF-01, SHF-05, SHF-06, ADR 0034):
 * the opening float, the drawer's movements, what should be there and what
 * a count found. The arithmetic is Money\CashUp's.
 */
final class ShiftCash
{
    /**
     * SHF-01: the first opening count of the shift.
     *
     * @return list<Money>
     */
    public function float(string $shiftId): array
    {
        $open = ShiftCount::query()->where('shift_id', $shiftId)->where('kind', CountKind::Open->value)
            ->orderBy('device_created_at')->orderBy('id')->first();

        return $open === null ? [] : $this->counted($open);
    }

    /**
     * Every cash movement written into the shift: sales, refunds, voids,
     * pay-ins, pay-outs, drops and cash account payments.
     *
     * @return list<Money>
     */
    public function movements(string $shiftId): array
    {
        return array_values(CashMovement::query()->where('shift_id', $shiftId)->orderBy('occurred_at')->orderBy('id')->get(['currency', 'amount_minor'])
            ->map(fn (CashMovement $m): Money => Money::ofMinor($m->amount_minor, $m->currency))
            ->all());
    }

    /**
     * @return list<Money>
     */
    public function expected(string $shiftId): array
    {
        return CashUp::expected($this->float($shiftId), $this->movements($shiftId));
    }

    /**
     * @return list<Money>
     */
    public function counted(ShiftCount $count): array
    {
        return CashUp::counted($count->lines()->orderBy('position')->get()
            ->map(fn (ShiftCountLine $line): array => $line->asCountLine())->all());
    }
}

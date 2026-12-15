<?php

namespace App\Domain\Sales;

use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Money\Settlement\TenderKind;
use App\Domain\Sales\Models\Refund;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleTender;
use App\Domain\Sales\Models\SaleVoid;
use App\Domain\Shifts\CountKind;
use App\Domain\Shifts\Models\ShiftCount;
use App\Domain\Tax\TaxRates;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Checks an uploaded void (LPV-07, RET-06, ADR 0026) and reports what it
 * finds. A void always needs an approver who may void and give approvals.
 * A void belongs to the till that made the sale, in the sale's shift while
 * it is open (ADR 0034); a sale made before shifts keeps the same day in
 * Harare (ADR 0026). The first void of a sale counts; a
 * second one, or one after a refund, is flagged.
 */
final class CheckVoid
{
    /**
     * @return array<string, array<string, mixed>> Details keyed by ReversalFlagReason value.
     */
    public function handle(SaleVoid $void, ?Sale $sale): array
    {
        $problems = [];

        if ($sale === null) {
            $problems[ReversalFlagReason::OriginalMissing->value] = ['sale_id' => $void->sale_id];
        } else {
            if ($void->device_id !== $sale->device_id || ! $this->inWindow($void, $sale)) {
                $problems[ReversalFlagReason::VoidOutsideWindow->value] = [
                    'sale_device_id' => $sale->device_id,
                    'sale_at' => $sale->device_created_at->toIso8601String(),
                ];
            }

            if (SaleVoid::query()->where('sale_id', $sale->id)->storedBefore($void)->exists()) {
                $problems[ReversalFlagReason::AlreadyVoided->value] = ['sale_id' => $sale->id];
            }

            if (Refund::query()->where('sale_id', $sale->id)->exists()) {
                $problems[ReversalFlagReason::VoidAfterRefund->value] = ['sale_id' => $sale->id];
            }

            if (SaleTender::query()->where('sale_id', $sale->id)->where('kind', TenderKind::Exchange)->exists()) {
                $problems[ReversalFlagReason::VoidOfExchange->value] = ['sale_id' => $sale->id];
            }
        }

        $approver = $void->approved_by_membership_id === null
            ? null
            : Membership::query()->with('role')->find($void->approved_by_membership_id);

        if ($approver === null || ! $approver->can(Permission::VoidSale) || ! $approver->can(Permission::ApproveOverrides)) {
            $problems[ReversalFlagReason::ApprovalMissing->value] = ['approver' => $void->approved_by_membership_id];
        }

        return $problems;
    }

    private function inWindow(SaleVoid $void, Sale $sale): bool
    {
        if ($sale->shift_id === null) {
            return $this->sameDay($void, $sale);
        }

        return $void->shift_id === $sale->shift_id
            && ! ShiftCount::query()->where('shift_id', $sale->shift_id)
                ->whereIn('kind', [CountKind::Close->value, CountKind::OfficeClose->value])
                ->where('device_created_at', '<=', $void->device_created_at)
                ->exists();
    }

    private function sameDay(SaleVoid $void, Sale $sale): bool
    {
        $day = fn (DateTimeInterface $at): string => CarbonImmutable::instance($at)->setTimezone(TaxRates::TIMEZONE)->toDateString();

        return $day($void->device_created_at) === $day($sale->device_created_at);
    }
}

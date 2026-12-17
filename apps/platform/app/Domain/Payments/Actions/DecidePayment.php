<?php

namespace App\Domain\Payments\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Identity\Models\Membership;
use App\Domain\Payments\CheckResult;
use App\Domain\Payments\Models\CheckedTender;
use App\Domain\Payments\Models\PaymentCheck;
use App\Domain\Payments\Models\PaymentCheckState;
use App\Support\Translation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * PAY-10, ADR 0036: accepts an electronic payment, marks it not received,
 * or takes either back, always with a reason. The sale, its tender, the
 * cash-up and profit never change. When two people decide at once the first
 * is kept and the second is told; the same submit twice writes once.
 */
final readonly class DecidePayment
{
    public function __construct(private Audit $audit) {}

    /**
     * @throws ValidationException
     */
    public function accept(CheckedTender $tender, string $reason, Membership $by): void
    {
        $this->refuseOwn($tender, $by);
        $this->decide($tender, CheckResult::Accepted, $reason, $by);
    }

    /**
     * @throws ValidationException
     */
    public function notReceived(CheckedTender $tender, string $reason, Membership $by): void
    {
        $this->decide($tender, CheckResult::NotReceived, $reason, $by);
    }

    /**
     * @param  string  $checkId  The decision the person saw, so an old page cannot undo a newer one.
     *
     * @throws ValidationException
     */
    public function undo(CheckedTender $tender, string $checkId, string $reason, Membership $by): void
    {
        $this->refuseOwn($tender, $by);

        DB::transaction(function () use ($tender, $checkId, $reason, $by): void {
            $removed = PaymentCheckState::query()
                ->where('tender_type', $tender->tender_type)->where('tender_id', $tender->id)->where('check_id', $checkId)
                ->delete();

            if ($removed === 0) {
                $mine = PaymentCheck::query()->where('undoes_id', $checkId)->where('tender_id', $tender->id)->where('membership_id', $by->id)->exists();

                if ($mine) {
                    return;
                }

                throw self::problem('changed');
            }

            $this->write($tender, CheckResult::Undone, $reason, $by, (string) Str::uuid7(), $checkId);
        });
    }

    private function decide(CheckedTender $tender, CheckResult $result, string $reason, Membership $by): void
    {
        DB::transaction(function () use ($tender, $result, $reason, $by): void {
            $checkId = (string) Str::uuid7();
            // The unique tender makes a second person wait here, then see the first's decision.
            $state = PaymentCheckState::query()->createOrFirst(
                ['tender_type' => $tender->tender_type, 'tender_id' => $tender->id],
                ['result' => $result, 'check_id' => $checkId],
            );

            if ($state->wasRecentlyCreated) {
                $this->write($tender, $result, $reason, $by, $checkId);

                return;
            }

            $first = PaymentCheck::query()->findOrFail($state->check_id);

            if ($first->membership_id === $by->id && $first->result === $result && $first->reason === $reason) {
                return;
            }

            throw self::problem('decided', [
                'name' => Membership::query()->find($first->membership_id)->display_name ?? Translation::line('backoffice.payment_checks.someone'),
                'result' => $first->result->label(),
            ]);
        });
    }

    private function write(CheckedTender $tender, CheckResult $result, string $reason, Membership $by, string $id, ?string $undoes = null): void
    {
        $check = new PaymentCheck([
            'tender_type' => $tender->tender_type,
            'tender_id' => $tender->id,
            'result' => $result,
            'reason' => $reason,
            'undoes_id' => $undoes,
            'membership_id' => $by->id,
        ]);
        $check->id = $id;
        $check->save();

        $this->audit->record('payment_check.'.$result->value, $check, after: [
            'method' => $tender->method,
            'currency' => $tender->currency,
            'amount_minor' => $tender->amount_minor,
            'receipt' => $tender->receipt_number,
        ]);
    }

    /**
     * Nobody but an owner clears a payment they took themselves: not by
     * accepting it, and not by undoing someone's "not received".
     */
    private function refuseOwn(CheckedTender $tender, Membership $by): void
    {
        if ($tender->member_id === $by->id && ! $by->role->isOwner()) {
            throw self::problem('own');
        }
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function problem(string $key, array $replace = []): ValidationException
    {
        return ValidationException::withMessages(['reason' => Translation::line('backoffice.payment_checks.errors.'.$key, $replace)]);
    }
}

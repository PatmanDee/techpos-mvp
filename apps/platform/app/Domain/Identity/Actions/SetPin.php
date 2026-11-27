<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Identity\Pins\PinHasher;
use App\Domain\Identity\Pins\PinRules;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * EMP-03, ADR 0005: an owner or manager sets or resets a PIN. Only an owner
 * may set an owner's PIN. The PIN is unique within the business because it
 * identifies the employee at the till.
 */
final readonly class SetPin
{
    public function __construct(
        private PinHasher $hasher,
        private Audit $audit,
    ) {}

    public function handle(Membership $actor, Membership $target, string $pin): void
    {
        if (! $actor->can(Permission::ManageEmployees)) {
            throw new AuthorizationException(__('You may not set PINs.'));
        }

        if ($target->role->isOwner() && ! $actor->role->isOwner()) {
            throw new AuthorizationException(__('Only an owner may set an owner\'s PIN.'));
        }

        if (! $target->isActive()) {
            throw ValidationException::withMessages(['employee' => __('This person no longer works here.')]);
        }

        match (PinRules::problemWith($pin)) {
            'format' => throw ValidationException::withMessages(['pin' => __('A PIN is exactly 4 digits.')]),
            'obvious' => throw ValidationException::withMessages(['pin' => __('That PIN is too easy to guess. Choose another.')]),
            null => null,
        };

        $lookup = $this->hasher->lookup($target->business_id, $pin);

        $taken = Membership::query()
            ->where('pin_lookup', $lookup)
            ->whereKeyNot($target->getKey())
            ->exists();

        if ($taken) {
            throw self::inUse();
        }

        try {
            DB::transaction(function () use ($target, $lookup, $pin): void {
                $target->forceFill([
                    'pin_lookup' => $lookup,
                    'pin_hash' => $this->hasher->hash($pin),
                    'pin_set_at' => now(),
                ])->save();

                $this->audit->record('employee.pin_set', $target, after: ['pin_set_at' => $target->pin_set_at?->toIso8601String()]);
            });
        } catch (UniqueConstraintViolationException) {
            throw self::inUse();
        }
    }

    private static function inUse(): ValidationException
    {
        return ValidationException::withMessages(['pin' => __('That PIN is already in use by someone else here.')]);
    }
}

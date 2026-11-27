<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Identity\Models\Membership;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * EMP-01, ADR 0010: a person stops working here. Nothing is deleted, because
 * sales and the audit log refer to them. Their PIN is cleared at once, so
 * no till accepts it after the next sync and it can be given to someone
 * else, and they can no longer open the back office.
 */
final readonly class DeactivateEmployee
{
    public function __construct(private Audit $audit) {}

    public function handle(Membership $actor, Membership $employee): Membership
    {
        if ($employee->is($actor)) {
            throw ValidationException::withMessages(['employee' => __('You cannot deactivate yourself.')]);
        }

        if ($employee->role->isOwner() && ! $actor->role->isOwner()) {
            throw new AuthorizationException(__('Only an owner may deactivate an owner.'));
        }

        if (! $employee->isActive()) {
            return $employee;
        }

        return DB::transaction(function () use ($employee): Membership {
            $employee->forceFill([
                'deactivated_at' => now(),
                'pin_lookup' => null,
                'pin_hash' => null,
                'pin_set_at' => null,
            ])->save();

            $this->audit->record('employee.deactivated', $employee, after: ['user_id' => $employee->user_id, 'role' => $employee->role->name]);

            return $employee;
        });
    }
}

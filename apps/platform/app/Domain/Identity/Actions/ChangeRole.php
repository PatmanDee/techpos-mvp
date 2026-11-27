<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\SystemRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * EMP-01, EMP-02: gives a person another role. Only an owner may make or
 * unmake an owner, and the business always keeps an active owner.
 */
final readonly class ChangeRole
{
    public function __construct(private Audit $audit) {}

    public function handle(Membership $actor, Membership $employee, Role $role): Membership
    {
        if (! $employee->isActive()) {
            throw ValidationException::withMessages(['employee' => __('This person no longer works here.')]);
        }

        if ($role->archived_at !== null) {
            throw ValidationException::withMessages(['role_id' => __('Choose a role that is in use.')]);
        }

        $from = $employee->role;

        if ($from->is($role)) {
            return $employee;
        }

        if (($from->isOwner() || $role->isOwner()) && ! $actor->role->isOwner()) {
            throw new AuthorizationException(__('Only an owner may change who is an owner.'));
        }

        return DB::transaction(function () use ($employee, $from, $role): Membership {
            if ($from->isOwner() && ! self::anotherActiveOwner($employee)) {
                throw ValidationException::withMessages(['role_id' => __('The business needs at least one owner.')]);
            }

            $employee->forceFill(['role_id' => $role->id])->save();
            $employee->setRelation('role', $role);

            $this->audit->record('employee.role_changed', $employee, before: ['role' => $from->name], after: ['role' => $role->name]);

            return $employee;
        });
    }

    private static function anotherActiveOwner(Membership $employee): bool
    {
        return Membership::query()
            ->whereKeyNot($employee->id)
            ->whereNull('deactivated_at')
            ->whereHas('role', fn ($role) => $role->where('key', SystemRole::Owner))
            ->lockForUpdate()
            ->exists();
    }
}

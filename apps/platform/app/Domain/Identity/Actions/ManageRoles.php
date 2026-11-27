<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Identity\Data\RoleDefinition;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Models\Role;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * EMP-02, EMP-05: custom roles. System roles are never changed (ADR 0014):
 * an owner who wants a different cashier makes a custom role. A role still
 * held by someone is not archived. Every change to permissions is audited.
 */
final readonly class ManageRoles
{
    public function __construct(private Audit $audit) {}

    public function create(RoleDefinition $definition): Role
    {
        return $this->withUniqueName(fn (): Role => DB::transaction(function () use ($definition): Role {
            $role = Role::query()->create([
                'key' => null,
                'name' => $definition->name,
                'permissions' => $definition->permissionValues(),
                'limits' => $definition->limits(),
            ]);

            $this->audit->record('role.created', $role, after: self::snapshot($role));

            return $role;
        }));
    }

    public function update(Role $role, RoleDefinition $definition): Role
    {
        self::assertCustom($role);

        $before = self::snapshot($role);
        $after = ['name' => $definition->name, 'permissions' => $definition->permissionValues(), 'limits' => $definition->limits()];

        // Limits come back from jsonb with their keys reordered, so compare by key.
        $limits = $before['limits'];
        ksort($limits);
        $newLimits = $after['limits'];
        ksort($newLimits);

        if ([$before['name'], $before['permissions'], $limits] === [$after['name'], $after['permissions'], $newLimits]) {
            return $role;
        }

        return $this->withUniqueName(fn (): Role => DB::transaction(function () use ($role, $before, $after): Role {
            $role->forceFill($after)->save();
            $this->audit->record('role.updated', $role, before: $before, after: $after);

            return $role;
        }));
    }

    public function archive(Role $role): Role
    {
        self::assertCustom($role);

        if ($role->archived_at !== null) {
            return $role;
        }

        if (Membership::query()->where('role_id', $role->id)->whereNull('deactivated_at')->exists()) {
            throw ValidationException::withMessages(['role' => __('Give the people in this role another role first.')]);
        }

        return DB::transaction(function () use ($role): Role {
            $role->forceFill(['archived_at' => now()])->save();
            $this->audit->record('role.archived', $role, after: ['name' => $role->name]);

            return $role;
        });
    }

    /**
     * @return array{name: string, permissions: list<string>, limits: array{max_discount_percent: string, refund_limit_minor: int|null}}
     */
    private static function snapshot(Role $role): array
    {
        return ['name' => $role->name, 'permissions' => $role->permissions, 'limits' => $role->limits];
    }

    private static function assertCustom(Role $role): void
    {
        if ($role->key !== null) {
            throw new AuthorizationException(__('System roles cannot be changed.'));
        }
    }

    /**
     * @param  callable(): Role  $write
     */
    private function withUniqueName(callable $write): Role
    {
        try {
            return $write();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => __('Another role already has this name.')]);
        }
    }
}

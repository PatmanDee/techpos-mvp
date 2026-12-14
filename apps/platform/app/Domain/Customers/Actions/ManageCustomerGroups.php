<?php

namespace App\Domain\Customers\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Customers\Models\CustomerGroup;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CUS-04, ADR 0031: adds, changes, archives and restores customer groups.
 * Names are unique among active groups, whatever the case. A group's name
 * is not personal, so the audit entry carries it. Works in the current
 * business.
 */
final readonly class ManageCustomerGroups
{
    public function __construct(private Audit $audit) {}

    public function create(string $name, ?string $priceLevelId): CustomerGroup
    {
        return DB::transaction(function () use ($name, $priceLevelId): CustomerGroup {
            $this->ensureNameFree($name);

            $group = CustomerGroup::query()->create(['name' => $name, 'price_level_id' => $priceLevelId]);
            $this->audit->record('customer_group.created', $group, after: ['name' => $name]);

            return $group;
        });
    }

    public function update(CustomerGroup $group, string $name, ?string $priceLevelId): void
    {
        DB::transaction(function () use ($group, $name, $priceLevelId): void {
            if ($group->archived_at === null) {
                $this->ensureNameFree($name, $group->id);
            }

            $before = $group->name;
            $group->fill(['name' => $name, 'price_level_id' => $priceLevelId])->save();
            $this->audit->record('customer_group.updated', $group, before: ['name' => $before], after: ['name' => $name]);
        });
    }

    public function archive(CustomerGroup $group): void
    {
        if ($group->archived_at !== null) {
            return;
        }

        DB::transaction(function () use ($group): void {
            $group->forceFill(['archived_at' => now()])->save();
            $this->audit->record('customer_group.archived', $group, after: ['name' => $group->name]);
        });
    }

    public function restore(CustomerGroup $group): void
    {
        if ($group->archived_at === null) {
            return;
        }

        DB::transaction(function () use ($group): void {
            $this->ensureNameFree($group->name, $group->id);
            $group->forceFill(['archived_at' => null])->save();
            $this->audit->record('customer_group.restored', $group, after: ['name' => $group->name]);
        });
    }

    private function ensureNameFree(string $name, ?string $except = null): void
    {
        $taken = CustomerGroup::query()
            ->active()
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['name' => __('backoffice.customer_groups.errors.name_taken')]);
        }
    }
}

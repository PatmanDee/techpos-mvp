<?php

namespace App\Domain\Purchasing\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Purchasing\Data\SupplierData;
use App\Domain\Purchasing\Models\Supplier;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * SUP-01, ADR 0028: adds, changes, archives and restores suppliers. Names
 * are unique among active suppliers, whatever the case; archiving frees a
 * name, and restoring needs it free again. Every change is audited by name.
 * Works in the current business.
 */
final readonly class ManageSuppliers
{
    public function __construct(private Audit $audit) {}

    public function create(SupplierData $data): Supplier
    {
        return DB::transaction(function () use ($data): Supplier {
            $this->ensureNameFree($data->name);

            $supplier = Supplier::query()->create($data->toAttributes());
            $this->audit->record('supplier.created', $supplier, after: ['name' => $supplier->name]);

            return $supplier;
        });
    }

    public function update(Supplier $supplier, SupplierData $data): Supplier
    {
        return DB::transaction(function () use ($supplier, $data): Supplier {
            if ($supplier->archived_at === null) {
                $this->ensureNameFree($data->name, $supplier->id);
            }

            $before = $supplier->name;
            $supplier->fill($data->toAttributes())->save();
            $this->audit->record('supplier.updated', $supplier, before: ['name' => $before], after: ['name' => $supplier->name]);

            return $supplier;
        });
    }

    public function archive(Supplier $supplier): void
    {
        if ($supplier->archived_at !== null) {
            return;
        }

        DB::transaction(function () use ($supplier): void {
            $supplier->forceFill(['archived_at' => now()])->save();
            $this->audit->record('supplier.archived', $supplier, after: ['name' => $supplier->name]);
        });
    }

    public function restore(Supplier $supplier): void
    {
        if ($supplier->archived_at === null) {
            return;
        }

        DB::transaction(function () use ($supplier): void {
            $this->ensureNameFree($supplier->name, $supplier->id);
            $supplier->forceFill(['archived_at' => null])->save();
            $this->audit->record('supplier.restored', $supplier, after: ['name' => $supplier->name]);
        });
    }

    private function ensureNameFree(string $name, ?string $except = null): void
    {
        $taken = Supplier::query()
            ->active()
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['name' => __('You already have a supplier with this name.')]);
        }
    }
}

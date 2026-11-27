<?php

namespace App\Domain\Tenancy\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Devices\Models\Device;
use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\Limit;
use App\Domain\Tenancy\Models\Counter;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ONB-04, LOC-01: adds, renames and archives shops. A shop's code is the
 * first half of every receipt prefix (ADR 0010), so it is locked once any
 * device has been registered there, even a deactivated one (ADR 0014).
 * The plan limits how many active shops a business has (ADR 0016).
 */
final readonly class ManageStores
{
    public function __construct(
        private Audit $audit,
        private Entitlements $entitlements,
        private TenantContext $tenant,
    ) {}

    public function add(string $name, string $code, ?string $address): Store
    {
        return $this->withUniqueCode(fn (): Store => DB::transaction(function () use ($name, $code, $address): Store {
            $this->entitlements->ensureCanAdd($this->tenant->requireBusinessId(), Limit::Shops);

            $store = Store::query()->create(['name' => $name, 'code' => $code, 'address' => $address]);
            Counter::query()->create(['store_id' => $store->id, 'name' => __('Till 1')]);

            $this->audit->record('store.created', $store, after: ['name' => $name, 'code' => $code, 'address' => $address]);

            return $store;
        }));
    }

    public function update(Store $store, string $name, string $code, ?string $address): Store
    {
        if ($code !== $store->code && self::codeIsLocked($store)) {
            throw ValidationException::withMessages([
                'code' => __('Devices already print receipts with this code, so it cannot change.'),
            ]);
        }

        $before = ['name' => $store->name, 'code' => $store->code, 'address' => $store->address];
        $after = ['name' => $name, 'code' => $code, 'address' => $address];
        $changed = array_keys(array_diff_assoc(array_map('strval', $after), array_map('strval', $before)));

        if ($changed === []) {
            return $store;
        }

        return $this->withUniqueCode(fn (): Store => DB::transaction(function () use ($store, $before, $after, $changed): Store {
            $store->forceFill($after)->save();

            $keep = array_flip($changed);
            $this->audit->record('store.updated', $store, before: array_intersect_key($before, $keep), after: array_intersect_key($after, $keep));

            return $store;
        }));
    }

    public function archive(Store $store): Store
    {
        if ($store->archived_at !== null) {
            return $store;
        }

        if (! Store::query()->whereNull('archived_at')->whereKeyNot($store->id)->exists()) {
            throw ValidationException::withMessages(['shop' => __('A business needs at least one shop.')]);
        }

        if (Device::query()->where('store_id', $store->id)->where('status', Device::ACTIVE)->exists()) {
            throw ValidationException::withMessages(['shop' => __('Deactivate this shop\'s devices first.')]);
        }

        return DB::transaction(function () use ($store): Store {
            $store->forceFill(['archived_at' => now()])->save();
            $this->audit->record('store.archived', $store, after: ['code' => $store->code]);

            return $store;
        });
    }

    public static function codeIsLocked(Store $store): bool
    {
        return Device::query()->where('store_id', $store->id)->exists();
    }

    /**
     * @param  callable(): Store  $write
     */
    private function withUniqueCode(callable $write): Store
    {
        try {
            return $write();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => __('Another shop already uses this code.')]);
        }
    }
}

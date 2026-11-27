<?php

namespace App\Domain\Tenancy\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Devices\Models\Device;
use App\Domain\Tenancy\Models\Counter;
use App\Domain\Tenancy\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * DEV-04: till positions inside a shop, used for reporting. A counter an
 * active device stands at stays until that device is moved or deactivated.
 */
final readonly class ManageCounters
{
    public function __construct(private Audit $audit) {}

    public function add(Store $store, string $name): Counter
    {
        return DB::transaction(function () use ($store, $name): Counter {
            $counter = Counter::query()->create(['store_id' => $store->id, 'name' => $name]);
            $this->audit->record('counter.created', $counter, after: ['store_id' => $store->id, 'name' => $name]);

            return $counter;
        });
    }

    public function rename(Counter $counter, string $name): Counter
    {
        if ($counter->name === $name) {
            return $counter;
        }

        return DB::transaction(function () use ($counter, $name): Counter {
            $before = $counter->name;
            $counter->forceFill(['name' => $name])->save();
            $this->audit->record('counter.updated', $counter, before: ['name' => $before], after: ['name' => $name]);

            return $counter;
        });
    }

    public function archive(Counter $counter): Counter
    {
        if ($counter->archived_at !== null) {
            return $counter;
        }

        if (Device::query()->where('counter_id', $counter->id)->where('status', Device::ACTIVE)->exists()) {
            throw ValidationException::withMessages(['counter' => __('A device still uses this counter. Deactivate it first.')]);
        }

        return DB::transaction(function () use ($counter): Counter {
            $counter->forceFill(['archived_at' => now()])->save();
            $this->audit->record('counter.archived', $counter, after: ['name' => $counter->name]);

            return $counter;
        });
    }
}

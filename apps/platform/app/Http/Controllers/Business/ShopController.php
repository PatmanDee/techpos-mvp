<?php

namespace App\Http\Controllers\Business;

use App\Domain\Devices\Models\Device;
use App\Domain\Tenancy\Actions\ManageStores;
use App\Domain\Tenancy\Models\Counter;
use App\Domain\Tenancy\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Requests\Business\ShopRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * ONB-04, LOC-01: shops and their counters.
 */
class ShopController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('viewAny', Store::class);

        $activeDevices = Device::query()
            ->where('status', Device::ACTIVE)
            ->get(['store_id', 'counter_id']);
        $everRegistered = Device::query()->distinct()->pluck('store_id')->all();

        /** @var array<string, list<array{id: string, name: string, archived: bool, devices: int}>> $counters */
        $counters = [];

        foreach (Counter::query()->orderBy('created_at')->orderBy('name')->get() as $counter) {
            $counters[$counter->store_id][] = [
                'id' => $counter->id,
                'name' => $counter->name,
                'archived' => $counter->archived_at !== null,
                'devices' => $activeDevices->where('counter_id', $counter->id)->count(),
            ];
        }

        $shops = Store::query()
            ->orderByRaw('archived_at is not null')
            ->orderBy('created_at')
            ->orderBy('code')
            ->get()
            ->map(fn (Store $store): array => [
                'id' => $store->id,
                'name' => $store->name,
                'code' => $store->code,
                'address' => $store->address,
                'archived' => $store->archived_at !== null,
                'code_locked' => in_array($store->id, $everRegistered, true),
                'devices' => $activeDevices->where('store_id', $store->id)->count(),
                'counters' => $counters[$store->id] ?? [],
            ])
            ->all();

        return Inertia::render('business/shops/index', ['shops' => $shops]);
    }

    public function store(ShopRequest $request, ManageStores $stores): RedirectResponse
    {
        $stores->add($request->shopName(), $request->code(), $request->address());

        return $this->done(__('Shop added.'));
    }

    public function update(ShopRequest $request, Store $store, ManageStores $stores): RedirectResponse
    {
        $stores->update($store, $request->shopName(), $request->code(), $request->address());

        return $this->done(__('Shop saved.'));
    }

    public function archive(Store $store, ManageStores $stores): RedirectResponse
    {
        Gate::authorize('archive', $store);

        $stores->archive($store);

        return $this->done(__('Shop archived.'));
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('business.shops.index');
    }
}

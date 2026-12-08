<?php

namespace App\Http\Controllers\Business;

use App\Domain\Devices\Actions\DeactivateDevice;
use App\Domain\Devices\Models\Device;
use App\Domain\Tenancy\Models\Counter;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Models\User;
use App\Support\Http\Pagination;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * DEV-02, DEV-03: the registered devices, and remote deactivation from the
 * back office. The count of unsynced records needs the device to report it
 * (Stage 4).
 */
class DeviceController extends Controller
{
    public const int PER_PAGE = 25;

    public function index(): Response
    {
        Gate::authorize('viewAny', Device::class);

        $page = Pagination::query(Device::query()
            ->with('store')
            ->orderByRaw('status <> ?', [Device::ACTIVE])
            ->orderBy('code'), self::PER_PAGE);
        $devices = $page->getCollection();

        $counters = Counter::query()->whereIn('id', $devices->pluck('counter_id')->filter())->pluck('name', 'id');
        // People are global (not tenant data), so their names are read by id.
        $people = User::query()->whereIn('id', $devices->pluck('registered_by_user_id'))->pluck('name', 'id');

        return Inertia::render('business/devices/index', [
            'devices' => $devices->map(fn (Device $device): array => [
                'id' => $device->id,
                'name' => $device->name,
                'code' => $device->code,
                'receipt_prefix' => $device->receiptPrefix(),
                'shop' => $device->store->name,
                'counter' => $device->counter_id === null ? null : $counters->get($device->counter_id),
                'platform' => $device->platform,
                'app_version' => $device->app_version,
                'active' => $device->isActive(),
                'last_sync_at' => $device->last_sync_at?->toIso8601String(),
                'registered_by' => $people->get($device->registered_by_user_id),
                'registered_at' => $device->created_at?->toIso8601String(),
                'deactivated_at' => $device->deactivated_at?->toIso8601String(),
            ])->values()->all(),
            'pagination' => Pagination::props($page),
        ]);
    }

    public function deactivate(Request $request, Device $device, DeactivateDevice $deactivate): RedirectResponse
    {
        Gate::authorize('deactivate', $device);

        $deactivate->handle(SetTenantContext::requireMembership($request), $device);

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':device is deactivated. It can no longer sync or sell.', ['device' => $device->name])]);

        return to_route('business.devices.index');
    }
}

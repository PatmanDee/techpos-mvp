<?php

namespace App\Http\Controllers\Business;

use App\Domain\Devices\Actions\DeactivateDevice;
use App\Domain\Devices\Models\Device;
use App\Domain\Tenancy\Models\Counter;
use App\Domain\Tenancy\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Models\User;
use App\Support\Http\Pagination;
use App\Support\Http\Sorting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * DEV-02, DEV-03: the registered devices, and remote deactivation from the
 * back office. The count of unsynced records needs the device to report it
 * (Stage 4). The list sorts on the server and shows the devices in figures
 * above the table (ADR 0024).
 */
class DeviceController extends Controller
{
    public const int PER_PAGE = 25;

    /** The columns the list sorts by (ADR 0024). */
    private const array SORTS = ['code', 'name', 'shop', 'synced'];

    /** A till that has not synced for this long is counted as not synced. */
    private const int STALE_HOURS = 24;

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Device::class);

        $sorting = Sorting::from($request, self::SORTS, 'code');

        $page = Pagination::query(self::sorted(Device::query()
            ->with('store')
            // Deactivated devices stay at the end, whatever the order.
            ->orderByRaw('status <> ?', [Device::ACTIVE]), $sorting), Pagination::perPage($request, self::PER_PAGE));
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
            'sort' => $sorting->props(),
            'summary' => self::counts(),
        ]);
    }

    /**
     * @param  Builder<Device>  $query
     * @return Builder<Device>
     */
    private static function sorted(Builder $query, Sorting $sorting): Builder
    {
        $direction = $sorting->direction();

        match ($sorting->key) {
            'name' => $query->orderBy('name', $direction),
            'shop' => $query->orderBy(Store::query()->select('name')->whereColumn('stores.id', 'devices.store_id')->limit(1), $direction),
            // Never synced last, either way.
            'synced' => $query->orderByRaw($sorting->descending ? 'last_sync_at desc nulls last' : 'last_sync_at asc nulls last'),
            default => $query->orderBy('code', $direction),
        };

        return $query->orderBy('code')->orderBy('id');
    }

    /**
     * The devices in figures: active, active but not synced for a day
     * (or never), deactivated.
     *
     * @return array{active: int, not_synced: int, deactivated: int}
     */
    private static function counts(): array
    {
        $row = Device::query()->toBase()->selectRaw(
            'count(*) filter (where status = ?) as active,'
            .' count(*) filter (where status = ? and (last_sync_at is null or last_sync_at < ?)) as not_synced,'
            .' count(*) filter (where status <> ?) as deactivated',
            [Device::ACTIVE, Device::ACTIVE, now()->subHours(self::STALE_HOURS), Device::ACTIVE],
        )->first();

        $count = fn (string $column): int => is_object($row) && is_numeric($row->{$column} ?? null) ? (int) $row->{$column} : 0;

        return ['active' => $count('active'), 'not_synced' => $count('not_synced'), 'deactivated' => $count('deactivated')];
    }

    public function deactivate(Request $request, Device $device, DeactivateDevice $deactivate): RedirectResponse
    {
        Gate::authorize('deactivate', $device);

        $deactivate->handle(SetTenantContext::requireMembership($request), $device);

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':device is deactivated. It can no longer sync or sell.', ['device' => $device->name])]);

        return to_route('business.devices.index');
    }
}

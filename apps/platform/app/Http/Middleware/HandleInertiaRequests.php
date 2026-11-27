<?php

namespace App\Http\Middleware;

use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $membership = SetTenantContext::membership($request);

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $user,
                // The business this request works in (ADR 0011), if any.
                'business' => $membership === null ? null : [
                    'id' => $membership->business_id,
                    'name' => $membership->business->trading_name ?? $membership->business->name,
                    'role' => $membership->role->name,
                    'is_owner' => $membership->role->isOwner(),
                ],
                // For showing only what the person may use; the server checks again.
                'permissions' => $membership === null ? [] : self::permissions($membership),
            ],
            // React strings come from lang/<locale>/*.php (ADR 0014). Sent once
            // per visit, not on every page.
            'translations' => Inertia::once(fn (): array => [
                'backoffice' => trans('backoffice'),
                'admin' => trans('admin'),
            ]),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    /**
     * @return list<string>
     */
    private static function permissions(Membership $membership): array
    {
        $granted = [];

        foreach (Permission::cases() as $permission) {
            if ($membership->can($permission)) {
                $granted[] = $permission->value;
            }
        }

        return $granted;
    }
}

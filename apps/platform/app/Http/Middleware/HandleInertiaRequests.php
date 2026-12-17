<?php

namespace App\Http\Middleware;

use App\Domain\Catalogue\Shared\SuggestionReview;
use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\LicenceStatus;
use App\Domain\Licensing\Module;
use App\Domain\Payments\PaymentChecking;
use App\Domain\Stock\Models\StockLevel;
use App\Domain\Stock\StockSearch;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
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
                // The business's modules and licence (ADR 0016), for the
                // navigation and the grace or suspension banner.
                'modules' => $membership === null ? [] : Module::keys(app(Entitlements::class)->modules($membership->business_id)),
                // Back-office features that are on for the business but not for every
                // one (Pennant); a page behind one shows only when it is listed.
                'features' => $membership === null ? [] : self::features($membership),
                'licence' => $membership === null ? null : self::licence($membership->business_id),
            ],
            // React strings come from lang/<locale>/*.php (ADR 0014). Sent once
            // per visit, not on every page.
            'translations' => Inertia::once(fn (): array => [
                'backoffice' => trans('backoffice'),
                'admin' => trans('admin'),
            ]),
            // ADR 0024: the sidebar's count badges; null where the person may not see one.
            'navCounts' => fn (): array => self::navCounts($user instanceof User ? $user : null, $membership),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    /**
     * @return list<string>
     */
    private static function features(Membership $membership): array
    {
        return app(PaymentChecking::class)->isOn($membership->business) ? ['payment_checks'] : [];
    }

    /**
     * @return array{status: string, plan: string, ends_on: string|null, days_left: int|null, grace_days_left: int|null, read_only: bool}
     */
    private static function licence(string $businessId): array
    {
        $state = app(Entitlements::class)->state($businessId);

        return [
            'status' => $state->status->value,
            'plan' => $state->plan->name,
            'ends_on' => $state->licence->ends_on?->toDateString(),
            'days_left' => $state->daysLeft,
            'grace_days_left' => $state->graceDaysLeft,
            'read_only' => $state->status === LicenceStatus::Suspended,
        ];
    }

    /**
     * One cheap count per badge: active staff without a till PIN, tills not
     * synced for a day (Device's notSynced rule), items below zero or low in
     * stock (ADR 0027), and for operators the
     * catalogue barcodes waiting for review across every business.
     *
     * @return array{employees_without_pin: int|null, devices_not_synced: int|null, stock_attention: int|null, catalogue_suggestions: int|null}
     */
    private static function navCounts(?User $user, ?Membership $membership): array
    {
        $inBusiness = $user !== null && $membership !== null;

        return [
            'employees_without_pin' => $inBusiness && Gate::forUser($user)->allows('viewAny', Membership::class)
                ? Membership::query()->whereNull('deactivated_at')->whereNull('pin_hash')->count()
                : null,
            'devices_not_synced' => $inBusiness && Gate::forUser($user)->allows('viewAny', Device::class)
                ? Device::query()->notSynced()->count()
                : null,
            'stock_attention' => $inBusiness && Gate::forUser($user)->allows('viewAny', StockLevel::class)
                ? array_sum(StockSearch::attention())
                : null,
            'catalogue_suggestions' => $user?->is_platform_operator === true
                ? app(TenantContext::class)->asPlatformOperator(fn (): int => app(SuggestionReview::class)->waitingCount())
                : null,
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

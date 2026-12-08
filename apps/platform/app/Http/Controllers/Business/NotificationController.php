<?php

namespace App\Http\Controllers\Business;

use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductImport;
use App\Domain\Devices\Models\Device;
use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\LicenceStatus;
use App\Domain\Tenancy\Models\Business;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * ADR 0024: the navbar bell. Notices are what needs attention now, worked
 * out when the bell asks (nothing is stored, so there is nothing to mark
 * read): the licence ending, in grace or suspended (ADR 0016); active tills
 * that have not synced for a day (DEV-02); imports checked but not imported
 * (ADR 0022). Each shows only to people who may act on it.
 */
class NotificationController extends Controller
{
    /** A licence ending within this many days is mentioned. */
    private const int ENDING_DAYS = 7;

    /** A till that has not synced for this long is mentioned. */
    private const int STALE_HOURS = 24;

    /** At most this many waiting imports are listed. */
    private const int IMPORTS = 3;

    public function __invoke(Request $request, Entitlements $entitlements): JsonResponse
    {
        $business = SetTenantContext::requireMembership($request)->business;

        $notices = array_values(array_filter([
            $this->licence($business, $entitlements),
            $this->devices(),
            ...$this->imports(),
        ]));

        return response()->json(['notices' => $notices])
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * @return array{key: string, tone: string, title: string, body: string, href: string|null, at: string|null}|null
     */
    private function licence(Business $business, Entitlements $entitlements): ?array
    {
        $state = $entitlements->state($business->id);
        $href = Gate::allows('viewPlan', $business) ? route('business.plan') : null;

        $notice = match (true) {
            $state->status === LicenceStatus::Suspended => [
                'tone' => 'danger',
                'title' => __('Your licence is suspended'),
                'body' => __('The back office is read-only until the licence is renewed.'),
            ],
            $state->status === LicenceStatus::Grace => [
                'tone' => 'warning',
                'title' => __('Your licence has ended'),
                'body' => trans_choice('{0} Today is the last day of grace. Renew to keep making changes.|{1} 1 day of grace is left. Renew to keep making changes.|[2,*] :count days of grace are left. Renew to keep making changes.', $state->graceDaysLeft ?? 0),
            ],
            $state->daysLeft !== null && $state->daysLeft >= 0 && $state->daysLeft <= self::ENDING_DAYS => [
                'tone' => 'info',
                'title' => $state->status === LicenceStatus::Trial
                    ? trans_choice('{0} Your trial ends today|{1} Your trial ends tomorrow|[2,*] Your trial ends in :count days', $state->daysLeft)
                    : trans_choice('{0} Your licence ends today|{1} Your licence ends tomorrow|[2,*] Your licence ends in :count days', $state->daysLeft),
                'body' => __('Renew in time to keep selling without a break.'),
            ],
            default => null,
        };

        return $notice === null ? null : ['key' => 'licence', ...$notice, 'href' => $href, 'at' => null];
    }

    /**
     * Active tills whose last sync, or registration if they never synced,
     * is more than a day ago.
     *
     * @return array{key: string, tone: string, title: string, body: string, href: string|null, at: string|null}|null
     */
    private function devices(): ?array
    {
        if (! Gate::allows('viewAny', Device::class)) {
            return null;
        }

        $cutoff = now()->subHours(self::STALE_HOURS);
        $stale = Device::query()
            ->where('status', Device::ACTIVE)
            ->where(fn ($query) => $query
                ->where('last_sync_at', '<', $cutoff)
                ->orWhere(fn ($never) => $never->whereNull('last_sync_at')->where('created_at', '<', $cutoff)))
            ->count();

        if ($stale === 0) {
            return null;
        }

        return [
            'key' => 'devices',
            'tone' => 'warning',
            'title' => trans_choice('{1} 1 till has not synced for a day|[2,*] :count tills have not synced for a day', $stale),
            'body' => __('Sales made offline reach the back office only when a till syncs. Check it is on and connected.'),
            'href' => route('business.devices.index'),
            'at' => null,
        ];
    }

    /**
     * @return list<array{key: string, tone: string, title: string, body: string, href: string|null, at: string|null}>
     */
    private function imports(): array
    {
        if (! Gate::allows('create', Product::class) || ! Gate::allows('update', Product::class)) {
            return [];
        }

        return array_values(ProductImport::query()
            ->where('status', ProductImport::PREVIEWED)
            ->latest('created_at')
            ->latest('id')
            ->limit(self::IMPORTS)
            ->get()
            ->map(fn (ProductImport $import): array => [
                'key' => 'import-'.$import->id,
                'tone' => 'info',
                'title' => __('An import is waiting'),
                'body' => __(':file was checked but not imported. Uploads expire after a week.', ['file' => $import->file_name]),
                'href' => route('business.products.import.show', $import),
                'at' => $import->created_at?->toIso8601String(),
            ])
            ->all());
    }
}

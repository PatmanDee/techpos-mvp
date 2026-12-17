<?php

namespace App\Http\Controllers\Business;

use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductImport;
use App\Domain\Devices\Models\Device;
use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\LicenceStatus;
use App\Domain\Payments\CheckStatus;
use App\Domain\Payments\Models\PaymentCheck;
use App\Domain\Payments\PaymentCheckList;
use App\Domain\Shifts\Models\Shift;
use App\Domain\Shifts\ShiftList;
use App\Domain\Stock\Models\StockLevel;
use App\Domain\Stock\StockSearch;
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
 * (ADR 0022); items below zero or running low in stock (INV-05, INV-06,
 * ADR 0027); shifts left open for more than a day (ADR 0034); electronic
 * payments not checked for days, or with a reference used more than once
 * (PAY-11, ADR 0036). Each shows only to people who may act on it.
 */
class NotificationController extends Controller
{
    /** A licence ending within this many days is mentioned. */
    private const int ENDING_DAYS = 7;

    /** At most this many waiting imports are listed. */
    private const int IMPORTS = 3;

    public function __invoke(Request $request, Entitlements $entitlements, ShiftList $shifts, PaymentCheckList $payments): JsonResponse
    {
        $business = SetTenantContext::requireMembership($request)->business;

        $notices = array_values(array_filter([
            $this->licence($business, $entitlements),
            $this->devices(),
            $this->shifts($shifts),
            ...$this->payments($payments),
            ...$this->stock(),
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

        $stale = Device::query()->notSynced()->count();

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
     * ADR 0034: shifts open for more than a day, most often a till that was
     * lost or never closed.
     *
     * @return array{key: string, tone: string, title: string, body: string, href: string|null, at: string|null}|null
     */
    private function shifts(ShiftList $shifts): ?array
    {
        if (! Gate::allows('viewAny', Shift::class)) {
            return null;
        }

        $stale = $shifts->staleOpen();

        if ($stale === 0) {
            return null;
        }

        return [
            'key' => 'shifts',
            'tone' => 'warning',
            'title' => trans_choice('backoffice.shifts.stale', $stale, ['count' => $stale]),
            'body' => __('backoffice.shifts.stale_body'),
            'href' => route('business.shifts.index', ['status' => 'open']),
            'at' => null,
        ];
    }

    /**
     * PAY-11, ADR 0036: payments nobody has checked for days, and undecided
     * ones whose reference was used more than once.
     *
     * @return list<array{key: string, tone: string, title: string, body: string, href: string|null, at: string|null}>
     */
    private function payments(PaymentCheckList $payments): array
    {
        if (! Gate::allows('viewAny', PaymentCheck::class)) {
            return [];
        }

        $attention = $payments->attention();
        $notices = [];

        foreach (['old' => ['info', CheckStatus::Unverified], 'reused' => ['warning', CheckStatus::Reused]] as $key => [$tone, $status]) {
            if ($attention[$key] > 0) {
                $notices[] = [
                    'key' => 'payments-'.$key,
                    'tone' => $tone,
                    'title' => trans_choice('backoffice.payment_checks.notices.'.$key, $attention[$key], ['count' => $attention[$key], 'days' => PaymentCheckList::OLD_DAYS]),
                    'body' => __('backoffice.payment_checks.notices.'.$key.'_body'),
                    'href' => route('business.payment-checks.index', ['status' => $status->value]),
                    'at' => null,
                ];
            }
        }

        return $notices;
    }

    /**
     * Items below zero in any shop, and items at or below their low-stock
     * level (counted once each, whatever the number of shops).
     *
     * @return list<array{key: string, tone: string, title: string, body: string, href: string|null, at: string|null}>
     */
    private function stock(): array
    {
        if (! Gate::allows('viewAny', StockLevel::class)) {
            return [];
        }

        $attention = StockSearch::attention();
        $notices = [];

        if ($attention['below_zero'] > 0) {
            $notices[] = [
                'key' => 'stock-below-zero',
                'tone' => 'danger',
                'title' => trans_choice('{1} 1 item is below zero in stock|[2,*] :count items are below zero in stock', $attention['below_zero']),
                'body' => __('More was sold than the stock records show. Count it, or record the stock that came in.'),
                'href' => route('business.stock.index', ['status' => 'below_zero']),
                'at' => null,
            ];
        }

        if ($attention['low'] > 0) {
            $notices[] = [
                'key' => 'stock-low',
                'tone' => 'warning',
                'title' => trans_choice('{1} 1 item is running low|[2,*] :count items are running low', $attention['low']),
                'body' => __('They are at or below the low-stock level set on the product. Time to order more.'),
                'href' => route('business.stock.index', ['status' => 'low']),
                'at' => null,
            ];
        }

        return $notices;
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

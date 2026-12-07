<?php

namespace App\Http\Controllers\Business;

use App\Domain\Currency\Actions\SetExchangeRate;
use App\Domain\Currency\CurrentRates;
use App\Domain\Currency\Models\ExchangeRate;
use App\Domain\Tenancy\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Http\Requests\Business\SetExchangeRateRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * CUR-02, ADR 0018: the shop's exchange rates: those in force, those
 * scheduled, and the latest saved, with who saved them.
 */
class ExchangeRateController extends Controller
{
    public function index(Request $request, CurrentRates $rates): Response
    {
        Gate::authorize('viewAny', ExchangeRate::class);

        $business = SetTenantContext::requireMembership($request)->business;
        $currencies = $rates->currencies();
        $order = fn (ExchangeRate $row): string => ($row->store_id === null ? '0' : '1'.$row->store_id).str_pad((string) array_search($row->currency, $currencies, true), 3, '0', STR_PAD_LEFT);

        $history = ExchangeRate::query()->orderByDesc('seq')->limit(50)->get();
        $people = User::query()->whereIn('id', $history->pluck('set_by_user_id')->filter()->unique()->values())->pluck('name', 'id');

        return Inertia::render('business/exchange-rates', [
            'baseCurrency' => $business->base_currency,
            'currencies' => $currencies,
            'shops' => array_values(Store::query()->whereNull('archived_at')->orderBy('code')->get()
                ->map(fn (Store $store): array => ['id' => $store->id, 'name' => $store->name, 'code' => $store->code])->all()),
            'current' => array_values($rates->allInForce()->sortBy($order)->map(fn (ExchangeRate $row): array => [
                'currency' => $row->currency,
                'shop_id' => $row->store_id,
                'rate' => self::rate($row),
                'since' => $row->effective_at->utc()->toIso8601String(),
            ])->all()),
            'scheduled' => array_values($rates->scheduled()->map(fn (ExchangeRate $row): array => [
                'currency' => $row->currency,
                'shop_id' => $row->store_id,
                'rate' => self::rate($row),
                'at' => $row->effective_at->utc()->toIso8601String(),
            ])->all()),
            'history' => array_values($history->map(fn (ExchangeRate $row): array => [
                'currency' => $row->currency,
                'shop_id' => $row->store_id,
                'rate' => self::rate($row),
                'effective_at' => $row->effective_at->utc()->toIso8601String(),
                'saved_at' => $row->created_at->utc()->toIso8601String(),
                'by' => self::text($people->get($row->set_by_user_id ?? '')),
            ])->all()),
        ]);
    }

    public function store(SetExchangeRateRequest $request, SetExchangeRate $set): RedirectResponse
    {
        $set->handle(
            SetTenantContext::requireMembership($request)->business,
            $request->currency(),
            $request->store(),
            $request->rate(),
            $request->effectiveAt(),
            $request->boolean('confirmed'),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':currency rate saved.', ['currency' => $request->currency()])]);

        return to_route('business.exchange-rates.index');
    }

    private static function rate(ExchangeRate $row): ?string
    {
        return $row->rate === null ? null : (string) CurrentRates::decimal($row->rate);
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}

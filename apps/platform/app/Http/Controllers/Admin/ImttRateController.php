<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Payments\Actions\ScheduleImttRate;
use App\Domain\Payments\ImttRates;
use App\Domain\Payments\Models\ImttRate;
use App\Domain\Tax\TaxRates;
use App\Http\Controllers\Admin\Concerns\ActsAsOperator;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ImttRateRequest;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * PAY-12, spec 6.5, ADR 0019: the national IMTT rates, kept by ZimOrbit for
 * every business. A change is scheduled from a future day.
 */
class ImttRateController extends Controller
{
    use ActsAsOperator;

    public function index(ImttRates $rates): Response
    {
        $today = CarbonImmutable::now(TaxRates::TIMEZONE)->toDateString();
        $byCurrency = [];

        foreach (ImttRates::CURRENCIES as $currency) {
            $history = ImttRate::query()->where('currency', $currency)->orderByDesc('effective_from')->get();
            $inForce = $history->first(fn (ImttRate $rate): bool => $rate->effective_from->toDateString() <= $today);
            $current = $rates->today($currency);

            $byCurrency[$currency] = [
                'current' => $current === null ? null : (string) $current,
                'history' => array_values($history->map(fn (ImttRate $rate): array => [
                    'rate' => (string) BigDecimal::of($rate->rate_percent)->strippedOfTrailingZeros(),
                    'effective_from' => $rate->effective_from->toDateString(),
                    'in_force' => $inForce !== null && $rate->is($inForce),
                ])->all()),
            ];
        }

        return Inertia::render('admin/imtt-rates/index', [
            'currencies' => ImttRates::CURRENCIES,
            'rates' => $byCurrency,
        ]);
    }

    public function store(ImttRateRequest $request, ScheduleImttRate $schedule): RedirectResponse
    {
        $schedule->handle($this->operator($request), $request->currency(), $request->rate(), $request->effectiveFrom());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('IMTT rate scheduled.')]);

        return to_route('admin.imtt-rates.index');
    }
}

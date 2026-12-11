<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Tax\Actions\ScheduleTaxRate;
use App\Domain\Tax\Models\TaxRate;
use App\Domain\Tax\TaxCategory;
use App\Domain\Tax\TaxRates;
use App\Http\Controllers\Admin\Concerns\ActsAsOperator;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\TaxRateRequest;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * TAX-03, TAX-06, ADR 0017: the national VAT rates, kept by ZimOrbit for
 * every business. A change is scheduled from a future day.
 */
class TaxRateController extends Controller
{
    use ActsAsOperator;

    public function index(TaxRates $rates): Response
    {
        $today = CarbonImmutable::now(TaxRates::TIMEZONE)->toDateString();

        return Inertia::render('admin/tax-rates/index', [
            'categories' => array_map(function (TaxCategory $category) use ($rates, $today): array {
                $history = TaxRate::query()->where('category', $category)->orderByDesc('effective_from')->get();
                $inForce = $history->first(fn (TaxRate $rate): bool => $rate->effective_from->toDateString() <= $today);

                return [
                    'key' => $category->value,
                    'label' => $category->label(),
                    'current' => (string) $rates->today($category)->strippedOfTrailingZeros(),
                    'rates' => array_values($history->map(fn (TaxRate $rate): array => [
                        'rate' => (string) BigDecimal::of($rate->rate_percent)->strippedOfTrailingZeros(),
                        'effective_from' => $rate->effective_from->toDateString(),
                        'in_force' => $inForce !== null && $rate->is($inForce),
                    ])->all()),
                ];
            }, TaxCategory::cases()),
        ]);
    }

    public function store(TaxRateRequest $request, ScheduleTaxRate $schedule): RedirectResponse
    {
        $schedule->handle($this->operator($request), $request->category(), $request->rate(), $request->effectiveFrom());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('VAT rate scheduled.')]);

        return to_route('admin.tax-rates.index');
    }
}

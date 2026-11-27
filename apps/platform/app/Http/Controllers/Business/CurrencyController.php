<?php

namespace App\Http\Controllers\Business;

use App\Domain\Tenancy\Actions\ConfigureCurrency;
use App\Domain\Tenancy\Data\NewBusiness;
use App\Domain\Tenancy\Models\BusinessCurrency;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Http\Requests\Business\UpdateCurrencyRequest;
use Brick\Money\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * CUR-01: the currencies on offer and how each is set up. Shop exchange
 * rates (CUR-02) come with Stage 3 (ADR 0014).
 */
class CurrencyController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', BusinessCurrency::class);

        $business = SetTenantContext::requireMembership($request)->business;
        $rows = BusinessCurrency::query()->get()->keyBy('currency');

        $enabled = [];
        $disabled = [];

        foreach (NewBusiness::currencyCodes() as $code) {
            $row = $rows->get($code);
            $isEnabled = $row !== null && $row->archived_at === null;
            $entry = [
                'code' => $code,
                'enabled' => $isEnabled,
                'is_base' => $code === $business->base_currency,
                'priced_in' => $isEnabled && $row->is_transaction_currency,
                'smallest_cash' => self::decimal($row === null ? NewBusiness::DEFAULT_CURRENCIES[$code]['smallest_cash_minor'] : $row->smallest_cash_minor, $code),
                'position' => $row->position ?? PHP_INT_MAX,
            ];

            $isEnabled ? $enabled[] = $entry : $disabled[] = $entry;
        }

        usort($enabled, fn (array $a, array $b): int => $a['position'] <=> $b['position']);

        return Inertia::render('business/currencies', [
            'currencies' => array_map(function (array $entry): array {
                unset($entry['position']);

                return $entry;
            }, [...$enabled, ...$disabled]),
        ]);
    }

    public function update(UpdateCurrencyRequest $request, ConfigureCurrency $configure): RedirectResponse
    {
        $configure->handle(
            SetTenantContext::requireMembership($request)->business,
            $request->code(),
            $request->boolean('enabled'),
            $request->boolean('priced_in'),
            $request->smallestCash(),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':currency saved.', ['currency' => $request->code()])]);

        return to_route('business.currencies.index');
    }

    private static function decimal(?int $minor, string $code): ?string
    {
        return $minor === null ? null : (string) Money::ofMinor($minor, $code)->getAmount();
    }
}

<?php

namespace App\Http\Controllers\Business;

use App\Domain\Currency\Actions\SetPricingMode;
use App\Domain\Money\RoundingDirection;
use App\Domain\Shifts\CashDefaults;
use App\Domain\Tenancy\Actions\ConfigureCurrency;
use App\Domain\Tenancy\Data\NewBusiness;
use App\Domain\Tenancy\Models\BusinessCurrency;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Http\Requests\Business\UpdateCurrencyRequest;
use App\Http\Requests\Business\UpdatePricingModeRequest;
use Brick\Money\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * CUR-01, CUR-04, CUR-05: the currencies on offer, how each is set up, the
 * step worked-out prices are rounded to, and the pricing mode (ADR 0018).
 * Exchange rates have their own page.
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
                'price_step' => self::decimal($row?->price_step_minor, $code),
                'price_rounding' => ($row->price_rounding ?? RoundingDirection::Nearest)->value,
                'position' => $row->position ?? PHP_INT_MAX,
                // SHF-04, ADR 0034: what a cash-up counts, and when a difference needs approval.
                'denominations' => array_map(
                    fn (int $minor): string => (string) self::decimal($minor, $code),
                    CashDefaults::denominations($row ?? new BusinessCurrency(['currency' => $code, 'smallest_cash_minor' => NewBusiness::DEFAULT_CURRENCIES[$code]['smallest_cash_minor']])),
                ),
                'variance_threshold' => self::decimal($row === null ? CashDefaults::thresholdFor($code) : CashDefaults::threshold($row), $code),
            ];

            $isEnabled ? $enabled[] = $entry : $disabled[] = $entry;
        }

        usort($enabled, fn (array $a, array $b): int => $a['position'] <=> $b['position']);

        return Inertia::render('business/currencies', [
            'pricingMode' => $business->pricing_mode->value,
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
            $request->priceStep(),
            $request->cashCount(),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':currency saved.', ['currency' => $request->code()])]);

        return to_route('business.currencies.index');
    }

    public function pricing(UpdatePricingModeRequest $request, SetPricingMode $set): RedirectResponse
    {
        $set->handle(SetTenantContext::requireMembership($request)->business, $request->mode());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Pricing saved.')]);

        return to_route('business.currencies.index');
    }

    private static function decimal(?int $minor, string $code): ?string
    {
        return $minor === null ? null : (string) Money::ofMinor($minor, $code)->getAmount();
    }
}

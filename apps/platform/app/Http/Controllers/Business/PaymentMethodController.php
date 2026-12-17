<?php

namespace App\Http\Controllers\Business;

use App\Domain\Payments\Actions\ManagePaymentMethods;
use App\Domain\Payments\Actions\SetFeeRule;
use App\Domain\Payments\Actions\SetMethodPrice;
use App\Domain\Payments\ImttRates;
use App\Domain\Payments\Models\PaymentFeeRule;
use App\Domain\Payments\Models\PaymentMethod;
use App\Domain\Payments\Models\PaymentMethodPrice;
use App\Domain\Payments\PaymentCurrencies;
use App\Domain\Payments\PaymentRules;
use App\Http\Controllers\Controller;
use App\Http\Requests\Business\FeeRuleRequest;
use App\Http\Requests\Business\MethodPriceRequest;
use App\Http\Requests\Business\PaymentMethodRequest;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * PAY-01 to PAY-12, CUR-09, ADR 0019: the payment methods a business takes,
 * the price per method (surcharge or discount) and the fees it pays on
 * electronic tenders. Rules are dated and never edited.
 */
class PaymentMethodController extends Controller
{
    public function __construct(
        private readonly PaymentRules $rules,
        private readonly PaymentCurrencies $currencies,
    ) {}

    public function index(): Response
    {
        Gate::authorize('viewAny', PaymentMethod::class);

        $methods = PaymentMethod::query()->orderBy('position')->get();

        return Inertia::render('business/payment-methods/index', [
            'currencies' => $this->currencies->accepted(),
            'saleCurrencies' => $this->currencies->sale(),
            'methods' => array_values($methods->map(fn (PaymentMethod $method): array => [
                ...$this->method($method),
                'prices' => array_values(array_map(fn (PaymentMethodPrice $row): array => self::price($row), array_filter(
                    $this->rules->pricesInForce($method),
                    fn (PaymentMethodPrice $row): bool => ! self::isNothing($row->percent, $row->fixed_minor),
                ))),
                'fees' => array_values(array_map(fn (PaymentFeeRule $row): array => self::fee($row), array_filter(
                    $this->rules->feesInForce($method),
                    fn (PaymentFeeRule $row): bool => $row->business_bears_imtt || ! self::isNothing($row->percent, $row->fixed_minor),
                ))),
            ])->all()),
        ]);
    }

    public function store(PaymentMethodRequest $request, ManagePaymentMethods $methods): RedirectResponse
    {
        $method = $methods->create($request->settings());

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':name added.', ['name' => $method->displayName()])]);

        return to_route('business.payment-methods.show', $method);
    }

    public function show(PaymentMethod $paymentMethod, ImttRates $imtt): Response
    {
        Gate::authorize('view', $paymentMethod);

        $prices = array_filter(
            $this->rules->pricesInForce($paymentMethod),
            fn (PaymentMethodPrice $row): bool => ! self::isNothing($row->percent, $row->fixed_minor),
        );
        $fees = array_filter(
            $this->rules->feesInForce($paymentMethod),
            fn (PaymentFeeRule $row): bool => $row->business_bears_imtt || ! self::isNothing($row->percent, $row->fixed_minor),
        );

        $imttRates = [];
        if ($paymentMethod->hasFees()) {
            foreach ($this->currencies->ordered($paymentMethod->currencies) as $currency) {
                $rate = $imtt->today($currency);

                if ($rate !== null) {
                    $imttRates[$currency] = (string) $rate;
                }
            }
        }

        return Inertia::render('business/payment-methods/show', [
            'method' => $this->method($paymentMethod),
            'currencies' => $this->currencies->accepted(),
            'saleCurrencies' => $this->currencies->sale(),
            'imtt' => $imttRates,
            'prices' => array_values(array_map(fn (PaymentMethodPrice $row): array => [
                ...self::price($row),
                'since' => $row->effective_at->utc()->toIso8601String(),
            ], $prices)),
            'fees' => array_values(array_map(fn (PaymentFeeRule $row): array => [
                ...self::fee($row),
                'since' => $row->effective_at->utc()->toIso8601String(),
            ], $fees)),
            'scheduled' => [
                ...$this->rules->scheduledPrices($paymentMethod)->map(fn (PaymentMethodPrice $row): array => [
                    'rule' => 'price',
                    ...self::price($row),
                    'business_bears_imtt' => null,
                    'at' => $row->effective_at->utc()->toIso8601String(),
                ])->all(),
                ...$this->rules->scheduledFees($paymentMethod)->map(fn (PaymentFeeRule $row): array => [
                    'rule' => 'fee',
                    'currency' => $row->currency,
                    'type' => null,
                    'percent' => self::percent($row->percent),
                    'fixed' => (string) $row->fixed()->getAmount(),
                    'business_bears_imtt' => $row->business_bears_imtt,
                    'at' => $row->effective_at->utc()->toIso8601String(),
                ])->all(),
            ],
            'history' => $this->history($paymentMethod),
        ]);
    }

    public function update(PaymentMethodRequest $request, PaymentMethod $paymentMethod, ManagePaymentMethods $methods): RedirectResponse
    {
        $methods->update($paymentMethod, $request->settings());

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':name saved.', ['name' => $paymentMethod->displayName()])]);

        return back();
    }

    public function archive(PaymentMethod $paymentMethod, ManagePaymentMethods $methods): RedirectResponse
    {
        Gate::authorize('update', $paymentMethod);

        $methods->archive($paymentMethod);

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':name archived.', ['name' => $paymentMethod->displayName()])]);

        return to_route('business.payment-methods.index');
    }

    public function restore(PaymentMethod $paymentMethod, ManagePaymentMethods $methods): RedirectResponse
    {
        Gate::authorize('update', $paymentMethod);

        $methods->restore($paymentMethod);

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':name restored.', ['name' => $paymentMethod->displayName()])]);

        return back();
    }

    public function storePrice(MethodPriceRequest $request, PaymentMethod $paymentMethod, SetMethodPrice $set): RedirectResponse
    {
        $set->handle($paymentMethod, $request->type(), $request->percent(), $request->fixed(), $request->effectiveAt());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Price for :name saved.', ['name' => $paymentMethod->displayName()])]);

        return to_route('business.payment-methods.show', $paymentMethod);
    }

    public function storeFee(FeeRuleRequest $request, PaymentMethod $paymentMethod, SetFeeRule $set): RedirectResponse
    {
        $set->handle($paymentMethod, $request->percent(), $request->fixed(), $request->businessBearsImtt(), $request->effectiveAt());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Fee for :name saved.', ['name' => $paymentMethod->displayName()])]);

        return to_route('business.payment-methods.show', $paymentMethod);
    }

    /**
     * @return array{id: string, key: string|null, name: string, kind: string, enabled: bool, currencies: list<string>, needs_reference: bool, checked: bool, takes_reference: bool, gives_change: bool, has_fees: bool, archived: bool}
     */
    private function method(PaymentMethod $method): array
    {
        return [
            'id' => $method->id,
            'key' => $method->key?->value,
            'name' => $method->displayName(),
            'kind' => $method->kind()->value,
            'enabled' => $method->enabled,
            'currencies' => $this->currencies->ordered($method->currencies),
            'needs_reference' => $method->needs_reference,
            'checked' => $method->checked,
            'takes_reference' => $method->takesReference(),
            'gives_change' => $method->givesChange(),
            'has_fees' => $method->hasFees(),
            'archived' => $method->archived_at !== null,
        ];
    }

    /**
     * The latest 50 rules saved for the method, both kinds, newest first.
     *
     * @return list<array<string, string|bool|null>>
     */
    private function history(PaymentMethod $method): array
    {
        $prices = PaymentMethodPrice::query()->where('payment_method_id', $method->id)->orderByDesc('seq')->limit(50)->get();
        $fees = PaymentFeeRule::query()->where('payment_method_id', $method->id)->orderByDesc('seq')->limit(50)->get();
        $people = User::query()
            ->whereIn('id', $prices->pluck('set_by_user_id')->merge($fees->pluck('set_by_user_id'))->filter()->unique()->values())
            ->pluck('name', 'id');
        $by = fn (?string $id): ?string => is_string($name = $people->get($id ?? '')) ? $name : null;

        $rows = [
            ...$prices->map(fn (PaymentMethodPrice $row): array => [
                'rule' => 'price',
                ...self::price($row),
                'business_bears_imtt' => null,
                'effective_at' => $row->effective_at->utc()->toIso8601String(),
                'saved_at' => $row->created_at->utc()->toIso8601String(),
                'by' => $by($row->set_by_user_id),
                'order' => $row->created_at->format('Uu').'p'.str_pad((string) $row->seq, 12, '0', STR_PAD_LEFT),
            ])->all(),
            ...$fees->map(fn (PaymentFeeRule $row): array => [
                'rule' => 'fee',
                'currency' => $row->currency,
                'type' => null,
                'percent' => self::percent($row->percent),
                'fixed' => (string) $row->fixed()->getAmount(),
                'business_bears_imtt' => $row->business_bears_imtt,
                'effective_at' => $row->effective_at->utc()->toIso8601String(),
                'saved_at' => $row->created_at->utc()->toIso8601String(),
                'by' => $by($row->set_by_user_id),
                'order' => $row->created_at->format('Uu').'f'.str_pad((string) $row->seq, 12, '0', STR_PAD_LEFT),
            ])->all(),
        ];

        usort($rows, fn (array $a, array $b): int => strcmp($b['order'], $a['order']));

        return array_map(function (array $row): array {
            unset($row['order']);

            return $row;
        }, array_slice($rows, 0, 50));
    }

    /**
     * @return array{currency: string, type: string, percent: string, fixed: string}
     */
    private static function price(PaymentMethodPrice $row): array
    {
        return [
            'currency' => $row->currency,
            'type' => $row->type->value,
            'percent' => self::percent($row->percent),
            'fixed' => (string) $row->fixed()->getAmount(),
        ];
    }

    /**
     * @return array{currency: string, percent: string, fixed: string, business_bears_imtt: bool}
     */
    private static function fee(PaymentFeeRule $row): array
    {
        return [
            'currency' => $row->currency,
            'percent' => self::percent($row->percent),
            'fixed' => (string) $row->fixed()->getAmount(),
            'business_bears_imtt' => $row->business_bears_imtt,
        ];
    }

    private static function percent(string $percent): string
    {
        return (string) BigDecimal::of($percent)->strippedOfTrailingZeros();
    }

    private static function isNothing(string $percent, int $fixedMinor): bool
    {
        return BigDecimal::of($percent)->isZero() && $fixedMinor === 0;
    }
}

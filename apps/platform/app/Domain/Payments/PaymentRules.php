<?php

namespace App\Domain\Payments;

use App\Domain\Money\Payments\FeeRule;
use App\Domain\Money\Payments\MethodPrice;
use App\Domain\Money\Payments\PaymentFee;
use App\Domain\Payments\Data\TenderFees;
use App\Domain\Payments\Models\PaymentFeeRule;
use App\Domain\Payments\Models\PaymentMethod;
use App\Domain\Payments\Models\PaymentMethodPrice;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * The method prices (CUR-09) and fee rules (PAY-12) in force for the
 * current business (ADR 0019), worked out from the dated rows: no job flips
 * them. For each method and currency the latest row in force wins; of rows
 * for the same time, the one saved last. Method prices count only for
 * currencies the business sells in now, fee rules only for currencies the
 * method takes now; other rows are kept and ignored.
 */
final readonly class PaymentRules
{
    public function __construct(
        private ImttRates $imtt,
        private PaymentCurrencies $currencies,
    ) {}

    /**
     * The adjustment for the portion of a sale paid by the method: positive
     * for a surcharge, negative for a discount, zero without a rule.
     */
    public function adjustmentFor(PaymentMethod $method, Money $portion, ?CarbonImmutable $at = null): Money
    {
        $row = $this->pricesInForce($method, $at)[$portion->getCurrency()->getCurrencyCode()] ?? null;

        return $row === null ? Money::zero($portion->getCurrency()) : MethodPrice::adjustmentFor($portion, $row->rule());
    }

    /**
     * What the business pays on a tender by the method: IMTT (when the rule
     * says it bears it) and the provider's fee, each rounded on its own.
     * Nothing on cash, account or store credit, or without a rule.
     */
    public function feesFor(PaymentMethod $method, Money $tender, ?CarbonImmutable $at = null): TenderFees
    {
        $at ??= CarbonImmutable::now();
        $currency = $tender->getCurrency()->getCurrencyCode();
        $row = $method->hasFees() ? ($this->feesInForce($method, $at)[$currency] ?? null) : null;
        $imtt = $row !== null && $row->business_bears_imtt ? $this->imtt->rateOn($currency, $at) : null;

        $fees = PaymentFee::breakdown($tender, [
            FeeRule::of($imtt ?? '0'),
            $row?->providerRule() ?? FeeRule::of('0'),
        ]);

        return new TenderFees($fees->parts[0], $fees->parts[1], $fees->total);
    }

    /**
     * @return array<string, PaymentMethodPrice>
     */
    public function pricesInForce(PaymentMethod $method, ?CarbonImmutable $at = null): array
    {
        $rows = $this->latest(PaymentMethodPrice::query()->selectRaw('distinct on (currency) payment_method_prices.*'), $method, $at, scheduled: false)->get();

        return $this->byCurrency($rows, $this->currencies->sale());
    }

    /**
     * @return array<string, PaymentFeeRule>
     */
    public function feesInForce(PaymentMethod $method, ?CarbonImmutable $at = null): array
    {
        if (! $method->hasFees()) {
            return [];
        }

        $rows = $this->latest(PaymentFeeRule::query()->selectRaw('distinct on (currency) payment_fee_rules.*'), $method, $at, scheduled: false)->get();

        return $this->byCurrency($rows, $this->currencies->ordered($method->currencies));
    }

    /**
     * Method prices saved to start later, the last saved for each time.
     *
     * @return Collection<int, PaymentMethodPrice>
     */
    public function scheduledPrices(PaymentMethod $method): Collection
    {
        $currencies = $this->currencies->sale();

        return $this->latest(PaymentMethodPrice::query()->selectRaw('distinct on (currency, effective_at) payment_method_prices.*'), $method, null, scheduled: true)
            ->get()
            ->filter(fn (PaymentMethodPrice $row): bool => in_array($row->currency, $currencies, true))
            ->sortBy(fn (PaymentMethodPrice $row): string => $row->effective_at->toIso8601String().$row->currency)
            ->values()
            ->toBase();
    }

    /**
     * Fee rules saved to start later, the last saved for each time.
     *
     * @return Collection<int, PaymentFeeRule>
     */
    public function scheduledFees(PaymentMethod $method): Collection
    {
        if (! $method->hasFees()) {
            return new Collection;
        }

        return $this->latest(PaymentFeeRule::query()->selectRaw('distinct on (currency, effective_at) payment_fee_rules.*'), $method, null, scheduled: true)
            ->get()
            ->filter(fn (PaymentFeeRule $row): bool => in_array($row->currency, $method->currencies, true))
            ->sortBy(fn (PaymentFeeRule $row): string => $row->effective_at->toIso8601String().$row->currency)
            ->values()
            ->toBase();
    }

    /**
     * Narrows a DISTINCT ON query to the newest row per currency in force at
     * a moment, or, for scheduled rows, per currency and start time: the
     * ORDER BY starts with the DISTINCT ON columns, then the save order.
     *
     * @template TModel of PaymentMethodPrice|PaymentFeeRule
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function latest(Builder $query, PaymentMethod $method, ?CarbonImmutable $at, bool $scheduled): Builder
    {
        // In UTC: the query sends the time without its offset, and the
        // database reads it in UTC.
        $now = ($at ?? CarbonImmutable::now())->utc();

        return $query
            ->where('payment_method_id', $method->id)
            ->where('effective_at', $scheduled ? '>' : '<=', $now)
            ->orderBy('currency')
            ->orderBy('effective_at', $scheduled ? 'asc' : 'desc')
            ->orderByDesc('seq');
    }

    /**
     * @template TModel of PaymentMethodPrice|PaymentFeeRule
     *
     * @param  Collection<int, TModel>  $rows
     * @param  list<string>  $currencies
     * @return array<string, TModel>
     */
    private function byCurrency(Collection $rows, array $currencies): array
    {
        $result = [];

        foreach ($currencies as $currency) {
            $row = $rows->first(fn (Model $row): bool => $row->getAttribute('currency') === $currency);

            if ($row !== null) {
                $result[$currency] = $row;
            }
        }

        return $result;
    }
}

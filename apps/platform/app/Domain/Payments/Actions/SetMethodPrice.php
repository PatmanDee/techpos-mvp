<?php

namespace App\Domain\Payments\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Payments\MethodPriceType;
use App\Domain\Payments\Models\PaymentMethod;
use App\Domain\Payments\Models\PaymentMethodPrice;
use App\Domain\Payments\PaymentCurrencies;
use App\Domain\Payments\RuleStart;
use App\Domain\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CUR-09, ADR 0019: saves a new price for a payment method in one sale
 * currency, a surcharge or discount, now or from a later time. Rules are
 * never edited: a new rule is a new row, and a rule of nothing clears the
 * one before it. Audited.
 */
final readonly class SetMethodPrice
{
    public function __construct(
        private Audit $audit,
        private PaymentCurrencies $currencies,
        private TenantContext $tenant,
    ) {}

    public function handle(
        PaymentMethod $method,
        MethodPriceType $type,
        BigDecimal $percent,
        Money $fixed,
        ?CarbonImmutable $effectiveAt,
    ): PaymentMethodPrice {
        $currency = $fixed->getCurrency()->getCurrencyCode();

        if (! in_array($currency, $this->currencies->sale(), true)) {
            throw ValidationException::withMessages(['currency' => __('Choose a currency you sell in.')]);
        }

        if ($percent->isNegative() || $percent->isGreaterThan(100) || $fixed->isNegative()) {
            throw ValidationException::withMessages(['percent' => __('Enter a percentage from 0 to 100 with up to four decimals, for example 2.5.')]);
        }

        $from = RuleStart::resolve($effectiveAt);

        return DB::transaction(function () use ($method, $type, $percent, $fixed, $currency, $from, $effectiveAt): PaymentMethodPrice {
            $row = PaymentMethodPrice::query()->create([
                'payment_method_id' => $method->id,
                'currency' => $currency,
                'type' => $type,
                'percent' => (string) $percent,
                'fixed_minor' => $fixed->getMinorAmount()->toInt(),
                'effective_at' => $from,
                'set_by_user_id' => $this->tenant->userId(),
            ]);

            $this->audit->record('payment_method_price.set', $row, after: [
                'method' => $method->auditName(),
                'currency' => $currency,
                'type' => $type->value,
                'percent' => (string) $percent->strippedOfTrailingZeros(),
                'fixed' => (string) $fixed->getAmount(),
                'effective_at' => $from->utc()->toIso8601String(),
                'scheduled' => $effectiveAt !== null,
            ]);

            return $row;
        });
    }
}

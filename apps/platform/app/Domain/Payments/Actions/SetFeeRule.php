<?php

namespace App\Domain\Payments\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Payments\Models\PaymentFeeRule;
use App\Domain\Payments\Models\PaymentMethod;
use App\Domain\Payments\PaymentCurrencies;
use App\Domain\Payments\RuleStart;
use App\Domain\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PAY-12, ADR 0019: saves a new fee rule for an electronic payment method in
 * one tender currency: the provider's fee the business pays, and whether it
 * bears IMTT, now or from a later time. Rules are never edited: a new rule
 * is a new row, and a rule of nothing clears the one before it. Audited.
 */
final readonly class SetFeeRule
{
    public function __construct(
        private Audit $audit,
        private PaymentCurrencies $currencies,
        private TenantContext $tenant,
    ) {}

    public function handle(
        PaymentMethod $method,
        BigDecimal $percent,
        Money $fixed,
        bool $businessBearsImtt,
        ?CarbonImmutable $effectiveAt,
    ): PaymentFeeRule {
        if (! $method->hasFees()) {
            throw ValidationException::withMessages(['method' => __('Fees apply to electronic payments only: cash, account and store credit carry none.')]);
        }

        $currency = $fixed->getCurrency()->getCurrencyCode();

        if (! in_array($currency, $this->currencies->ordered($method->currencies), true)) {
            throw ValidationException::withMessages(['currency' => __('Choose a currency this payment method takes.')]);
        }

        if ($percent->isNegative() || $percent->isGreaterThan(100) || $fixed->isNegative()) {
            throw ValidationException::withMessages(['percent' => __('Enter a percentage from 0 to 100 with up to four decimals, for example 2.5.')]);
        }

        $from = RuleStart::resolve($effectiveAt);

        return DB::transaction(function () use ($method, $percent, $fixed, $businessBearsImtt, $currency, $from, $effectiveAt): PaymentFeeRule {
            $row = PaymentFeeRule::query()->create([
                'payment_method_id' => $method->id,
                'currency' => $currency,
                'percent' => (string) $percent,
                'fixed_minor' => $fixed->getMinorAmount()->toInt(),
                'business_bears_imtt' => $businessBearsImtt,
                'effective_at' => $from,
                'set_by_user_id' => $this->tenant->userId(),
            ]);

            $this->audit->record('payment_fee.set', $row, after: [
                'method' => $method->auditName(),
                'currency' => $currency,
                'percent' => (string) $percent->strippedOfTrailingZeros(),
                'fixed' => (string) $fixed->getAmount(),
                'business_bears_imtt' => $businessBearsImtt,
                'effective_at' => $from->utc()->toIso8601String(),
                'scheduled' => $effectiveAt !== null,
            ]);

            return $row;
        });
    }
}

<?php

namespace App\Http\Requests\Business\Concerns;

use App\Domain\Payments\Models\PaymentMethod;
use App\Domain\Payments\PaymentCurrencies;
use App\Domain\Tax\TaxRates;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Money\Exception\MoneyException;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * The fields a method price (CUR-09) and a fee rule (PAY-12) share: the
 * currency, a percentage string from 0 to 100 with up to four decimals, a
 * fixed amount the currency can hold (empty means none; never a float), and
 * an optional later start in Harare time.
 */
trait ReadsPaymentRule
{
    public function authorize(): bool
    {
        $method = $this->route('paymentMethod');

        return $method instanceof PaymentMethod && ($this->user()?->can('update', $method) ?? false);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    protected function ruleFields(): array
    {
        return [
            'currency' => ['bail', 'required', 'string', Rule::in(app(PaymentCurrencies::class)->accepted())],
            'percent' => ['nullable', 'string', 'regex:/^(100(\.0{1,4})?|\d{1,2}(\.\d{1,4})?)$/D'],
            'fixed' => [
                'nullable', 'string',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && in_array($this->currency(), app(PaymentCurrencies::class)->accepted(), true) && $this->parse($value) === null) {
                        $fail(__('Enter an amount of zero or more that the currency can hold, for example 0.50.'));
                    }
                },
            ],
            'effective_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $percent = __('Enter a percentage from 0 to 100 with up to four decimals, for example 2.5.');

        return [
            'currency.in' => __('Choose one of the currencies you accept.'),
            'percent.regex' => $percent,
            'percent.string' => $percent,
            'fixed.string' => __('Enter an amount of zero or more that the currency can hold, for example 0.50.'),
            'effective_at.date_format' => __('Choose a date and time.'),
        ];
    }

    public function currency(): string
    {
        return strtoupper($this->string('currency')->value());
    }

    public function percent(): BigDecimal
    {
        return $this->filled('percent') ? BigDecimal::of($this->string('percent')->value()) : BigDecimal::zero();
    }

    public function fixed(): Money
    {
        return ($this->filled('fixed') ? $this->parse($this->string('fixed')->value()) : null)
            ?? Money::zero($this->currency());
    }

    /**
     * The chosen start, read in Harare (ADR 0018); null for now.
     */
    public function effectiveAt(): ?CarbonImmutable
    {
        if (! $this->filled('effective_at')) {
            return null;
        }

        $at = CarbonImmutable::createFromFormat('Y-m-d\TH:i', $this->string('effective_at')->value(), TaxRates::TIMEZONE);

        return $at === null ? null : $at->utc();
    }

    private function parse(string $amount): ?Money
    {
        if (preg_match('/^\d{1,12}(\.\d+)?$/D', $amount) !== 1) {
            return null;
        }

        try {
            return Money::of($amount, $this->currency());
        } catch (MathException|MoneyException) {
            return null;
        }
    }
}

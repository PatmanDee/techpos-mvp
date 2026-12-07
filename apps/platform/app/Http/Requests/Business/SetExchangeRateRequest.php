<?php

namespace App\Http\Requests\Business;

use App\Domain\Currency\Models\ExchangeRate;
use App\Domain\Tax\TaxRates;
use App\Domain\Tenancy\Models\Store;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * CUR-02: one new exchange rate. The rate is a decimal string with up to 6
 * places (never a float); the time is a Harare date and time, or empty for
 * now; the shop is empty for the whole business.
 */
class SetExchangeRateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', ExchangeRate::class) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'currency' => ['required', 'string', 'size:3'],
            'rate' => [
                'bail', 'nullable', 'string', 'regex:/^\d{1,12}(\.\d{1,6})?$/D',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && ! BigDecimal::of($value)->isPositive()) {
                        $fail(__('Enter a rate above zero, with up to 6 decimal places, for example 26.75.'));
                    }
                },
            ],
            'store_id' => [
                'nullable', 'uuid',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if ($this->store() === null) {
                        $fail(__('Choose one of your open shops.'));
                    }
                },
            ],
            'effective_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'confirmed' => ['boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'rate.regex' => __('Enter a rate above zero, with up to 6 decimal places, for example 26.75.'),
            'rate.string' => __('Enter a rate above zero, with up to 6 decimal places, for example 26.75.'),
            'effective_at.date_format' => __('Choose a date and time.'),
        ];
    }

    public function currency(): string
    {
        return strtoupper($this->string('currency')->value());
    }

    public function rate(): ?BigDecimal
    {
        return $this->filled('rate') ? BigDecimal::of($this->string('rate')->value()) : null;
    }

    public function store(): ?Store
    {
        $id = $this->input('store_id');

        return is_string($id) && $id !== ''
            ? Store::query()->whereNull('archived_at')->find($id)
            : null;
    }

    /**
     * The chosen time, read in Harare (ADR 0016); null for now.
     */
    public function effectiveAt(): ?CarbonImmutable
    {
        if (! $this->filled('effective_at')) {
            return null;
        }

        $at = CarbonImmutable::createFromFormat('Y-m-d\TH:i', $this->string('effective_at')->value(), TaxRates::TIMEZONE);

        return $at === null ? null : $at->utc();
    }
}

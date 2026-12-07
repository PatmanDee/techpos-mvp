<?php

namespace App\Http\Requests\Admin;

use App\Domain\Payments\ImttRates;
use App\Domain\Tax\TaxRates;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * ADR 0019: a new national IMTT rate for a currency, as a percentage string
 * ("1.5") with up to four decimals, from a day in Harare.
 */
class ImttRateRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->is_platform_operator;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'currency' => ['required', Rule::in(ImttRates::CURRENCIES)],
            'rate' => ['required', 'string', 'regex:/^(100(\.0{1,4})?|\d{1,2}(\.\d{1,4})?)$/D'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'rate.regex' => __('Enter a percentage from 0 to 100 with up to four decimals, for example 1.5.'),
            'currency.in' => __('Choose USD, ZWG or ZAR.'),
        ];
    }

    public function currency(): string
    {
        return $this->string('currency')->value();
    }

    public function rate(): BigDecimal
    {
        return BigDecimal::of($this->string('rate')->value());
    }

    public function effectiveFrom(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $this->string('effective_from')->value(), TaxRates::TIMEZONE) ?: abort(422);
    }
}

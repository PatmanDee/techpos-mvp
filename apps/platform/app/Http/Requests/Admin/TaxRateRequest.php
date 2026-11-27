<?php

namespace App\Http\Requests\Admin;

use App\Domain\Tax\TaxCategory;
use App\Domain\Tax\TaxRates;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * ADR 0017: a new national VAT rate, as a percentage string ("15.5") with up
 * to four decimals, from a day in Harare.
 */
class TaxRateRequest extends FormRequest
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
            'category' => ['required', Rule::enum(TaxCategory::class)],
            'rate' => ['required', 'string', 'regex:/^(100(\.0{1,4})?|\d{1,2}(\.\d{1,4})?)$/D'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['rate.regex' => __('Enter a percentage from 0 to 100 with up to four decimals, for example 15.5.')];
    }

    public function category(): TaxCategory
    {
        return $this->enum('category', TaxCategory::class) ?? TaxCategory::Standard;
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

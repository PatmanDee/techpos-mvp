<?php

namespace App\Http\Requests\Business;

use App\Domain\Money\PricingMode;
use App\Domain\Tenancy\Models\BusinessCurrency;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * CUR-04: the pricing mode, changed by people who manage settings.
 */
class UpdatePricingModeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', BusinessCurrency::class) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return ['mode' => ['required', Rule::enum(PricingMode::class)]];
    }

    public function mode(): PricingMode
    {
        return $this->enum('mode', PricingMode::class) ?? PricingMode::Fixed;
    }
}

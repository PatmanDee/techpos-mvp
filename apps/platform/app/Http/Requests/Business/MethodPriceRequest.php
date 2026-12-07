<?php

namespace App\Http\Requests\Business;

use App\Domain\Payments\MethodPriceType;
use App\Http\Requests\Business\Concerns\ReadsPaymentRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * CUR-09: a new price for a payment method in one sale currency, a
 * surcharge or a discount.
 */
class MethodPriceRequest extends FormRequest
{
    use ReadsPaymentRule;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...$this->ruleFields(),
            'type' => ['required', Rule::enum(MethodPriceType::class)],
        ];
    }

    public function type(): MethodPriceType
    {
        return $this->enum('type', MethodPriceType::class) ?? MethodPriceType::Surcharge;
    }
}

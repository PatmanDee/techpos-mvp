<?php

namespace App\Http\Requests\Business;

use App\Http\Requests\Business\Concerns\ReadsPaymentRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PAY-12: a new fee rule for an electronic payment method in one tender
 * currency: the provider's fee the business pays, and whether it bears IMTT.
 */
class FeeRuleRequest extends FormRequest
{
    use ReadsPaymentRule;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...$this->ruleFields(),
            'business_bears_imtt' => ['boolean'],
        ];
    }

    public function businessBearsImtt(): bool
    {
        return $this->boolean('business_bears_imtt');
    }
}

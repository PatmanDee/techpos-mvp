<?php

namespace App\Http\Requests\Business;

use App\Domain\Payments\Data\PaymentMethodSettings;
use App\Domain\Payments\Models\PaymentMethod;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PAY-01, PAY-05 to PAY-09: a payment method's settings. Adding one makes
 * a custom method; the name counts only for custom methods. Which
 * currencies are accepted, and the domain rules, are checked by
 * App\Domain\Payments\Actions\ManagePaymentMethods.
 */
class PaymentMethodRequest extends FormRequest
{
    public function authorize(): bool
    {
        $method = $this->route('paymentMethod');

        return $method instanceof PaymentMethod
            ? $this->user()?->can('update', $method) ?? false
            : $this->user()?->can('create', PaymentMethod::class) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'max:40'],
            'enabled' => ['boolean'],
            'currencies' => ['present', 'array', 'list'],
            'currencies.*' => ['string', 'size:3'],
            'needs_reference' => ['boolean'],
            'checked' => ['boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $choose = __('Choose one or more of the currencies you accept.');

        return [
            'currencies.present' => $choose,
            'currencies.array' => $choose,
            'currencies.list' => $choose,
            'currencies.*.string' => $choose,
            'currencies.*.size' => $choose,
            'name.max' => __('Use up to 40 characters.'),
        ];
    }

    public function settings(): PaymentMethodSettings
    {
        $currencies = [];

        foreach ($this->array('currencies') as $code) {
            if (is_string($code)) {
                $currencies[] = strtoupper($code);
            }
        }

        $name = $this->input('name');

        return new PaymentMethodSettings(
            name: is_string($name) ? $name : null,
            enabled: $this->boolean('enabled', true),
            currencies: array_values(array_unique($currencies)),
            needsReference: $this->boolean('needs_reference'),
            checked: $this->has('checked') ? $this->boolean('checked') : null,
        );
    }
}

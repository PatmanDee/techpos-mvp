<?php

namespace App\Http\Requests\Business;

use App\Domain\Tenancy\BusinessType;
use App\Domain\Tenancy\Data\NewBusiness;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * ONB-02 to ONB-04. TIN and VAT number are digits only, with lengths from
 * config/pos.php (ADR 0011), and only asked of VAT-registered businesses.
 */
class StoreBusinessRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $notVatRegistered = ! $this->boolean('vat_registered');

        return [
            'name' => ['required', 'string', 'max:255'],
            'trading_name' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:1000'],
            'business_type' => ['required', Rule::enum(BusinessType::class)],
            'vat_registered' => ['required', 'boolean'],
            'tin' => [
                Rule::excludeIf($notVatRegistered),
                'required', 'string', 'digits:'.config()->integer('pos.tax_ids.tin_digits'),
            ],
            'vat_number' => [
                Rule::excludeIf($notVatRegistered),
                'required', 'string', 'digits:'.config()->integer('pos.tax_ids.vat_number_digits'),
            ],
            'base_currency' => ['required', 'string', Rule::in(NewBusiness::baseCurrencyCodes())],
            'currencies' => [
                'required', 'array', 'min:1',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_array($value) && ! in_array($this->input('base_currency'), $value, true)) {
                        $fail(__('The base currency must be one of the enabled currencies.'));
                    }
                },
            ],
            'currencies.*' => ['string', 'distinct', Rule::in(NewBusiness::currencyCodes())],
            'store_name' => ['required', 'string', 'max:255'],
            'store_code' => ['required', 'string', 'regex:/^[A-Z0-9]{1,8}$/D'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'tin.required' => __('Enter the TIN.'),
            'tin.digits' => __('A TIN has :digits digits.'),
            'vat_number.required' => __('Enter the VAT number.'),
            'vat_number.digits' => __('A VAT number has :digits digits.'),
            'store_code.regex' => __('A store code is 1 to 8 letters or digits, for example HRE1.'),
        ];
    }

    public function toData(): NewBusiness
    {
        $base = $this->string('base_currency')->value();
        $enabled = $this->array('currencies');

        // Base currency first, then the others in their usual order.
        $currencies = [$base => NewBusiness::DEFAULT_CURRENCIES[$base]];

        foreach (NewBusiness::DEFAULT_CURRENCIES as $code => $settings) {
            if (in_array($code, $enabled, true)) {
                $currencies[$code] = $settings;
            }
        }

        $vatRegistered = $this->boolean('vat_registered');

        return new NewBusiness(
            name: $this->string('name')->trim()->value(),
            businessType: $this->enum('business_type', BusinessType::class) ?? BusinessType::General,
            storeName: $this->string('store_name')->trim()->value(),
            storeCode: $this->string('store_code')->value(),
            tradingName: $this->filled('trading_name') ? $this->string('trading_name')->trim()->value() : null,
            address: $this->filled('address') ? $this->string('address')->trim()->value() : null,
            vatRegistered: $vatRegistered,
            tin: $vatRegistered ? $this->string('tin')->value() : null,
            vatNumber: $vatRegistered ? $this->string('vat_number')->value() : null,
            baseCurrency: $base,
            currencies: $currencies,
        );
    }

    /**
     * People type tax numbers with spaces and dashes, and store codes in
     * lowercase; neither is a mistake.
     */
    protected function prepareForValidation(): void
    {
        $cleaned = [];

        foreach (['tin', 'vat_number'] as $field) {
            $value = $this->input($field);

            if (is_string($value)) {
                $cleaned[$field] = preg_replace('/[\s-]+/', '', $value);
            }
        }

        $storeCode = $this->input('store_code');

        if (is_string($storeCode)) {
            $cleaned['store_code'] = strtoupper(trim($storeCode));
        }

        $this->merge($cleaned);
    }
}

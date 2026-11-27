<?php

namespace App\Http\Requests\Business;

use App\Domain\Tenancy\BusinessType;
use App\Domain\Tenancy\Data\NewBusiness;
use App\Http\Requests\Business\Concerns\ValidatesBusinessDetails;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * ONB-02 to ONB-04: the business details (the same rules as the settings
 * page), currencies and the first store.
 */
class StoreBusinessRequest extends FormRequest
{
    use ValidatesBusinessDetails;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...$this->businessDetailsRules(),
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
            ...$this->businessDetailsMessages(),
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
            tradingName: $this->optionalText('trading_name'),
            address: $this->optionalText('address'),
            vatRegistered: $vatRegistered,
            tin: $vatRegistered ? $this->string('tin')->value() : null,
            vatNumber: $vatRegistered ? $this->string('vat_number')->value() : null,
            baseCurrency: $base,
            currencies: $currencies,
        );
    }

    /**
     * Store codes typed in lowercase are not a mistake either.
     */
    protected function prepareForValidation(): void
    {
        $cleaned = $this->cleanedTaxIds();
        $storeCode = $this->input('store_code');

        if (is_string($storeCode)) {
            $cleaned['store_code'] = strtoupper(trim($storeCode));
        }

        $this->merge($cleaned);
    }
}

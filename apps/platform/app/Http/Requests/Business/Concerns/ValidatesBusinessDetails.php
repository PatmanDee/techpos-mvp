<?php

namespace App\Http\Requests\Business\Concerns;

use App\Domain\Tenancy\BusinessType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * ONB-02, ADR 0011: the business details, the same at onboarding and in
 * settings. TIN and VAT number are digits only, with lengths from
 * config/pos.php, and only asked of VAT-registered businesses.
 *
 * @mixin FormRequest
 */
trait ValidatesBusinessDetails
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    protected function businessDetailsRules(): array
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
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function businessDetailsMessages(): array
    {
        return [
            'tin.required' => __('Enter the TIN.'),
            'tin.digits' => __('A TIN has :digits digits.'),
            'vat_number.required' => __('Enter the VAT number.'),
            'vat_number.digits' => __('A VAT number has :digits digits.'),
        ];
    }

    /**
     * People type tax numbers with spaces and dashes; that is not a mistake.
     *
     * @return array<string, string>
     */
    protected function cleanedTaxIds(): array
    {
        $cleaned = [];

        foreach (['tin', 'vat_number'] as $field) {
            $value = $this->input($field);

            if (is_string($value)) {
                $cleaned[$field] = (string) preg_replace('/[\s-]+/', '', $value);
            }
        }

        return $cleaned;
    }

    protected function optionalText(string $field): ?string
    {
        return $this->filled($field) ? $this->string($field)->trim()->value() : null;
    }
}

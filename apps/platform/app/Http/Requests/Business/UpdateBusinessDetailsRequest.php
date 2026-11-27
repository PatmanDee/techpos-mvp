<?php

namespace App\Http\Requests\Business;

use App\Domain\Tenancy\BusinessType;
use App\Domain\Tenancy\Data\BusinessDetails;
use App\Http\Middleware\SetTenantContext;
use App\Http\Requests\Business\Concerns\ValidatesBusinessDetails;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * ONB-02: the business details in settings, checked like onboarding.
 */
class UpdateBusinessDetailsRequest extends FormRequest
{
    use ValidatesBusinessDetails;

    public function authorize(): bool
    {
        return $this->user()?->can('update', SetTenantContext::requireMembership($this)->business) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return $this->businessDetailsRules();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->businessDetailsMessages();
    }

    public function toData(): BusinessDetails
    {
        $vatRegistered = $this->boolean('vat_registered');

        return new BusinessDetails(
            name: $this->string('name')->trim()->value(),
            businessType: $this->enum('business_type', BusinessType::class) ?? BusinessType::General,
            tradingName: $this->optionalText('trading_name'),
            address: $this->optionalText('address'),
            vatRegistered: $vatRegistered,
            tin: $vatRegistered ? $this->string('tin')->value() : null,
            vatNumber: $vatRegistered ? $this->string('vat_number')->value() : null,
        );
    }

    protected function prepareForValidation(): void
    {
        $this->merge($this->cleanedTaxIds());
    }
}

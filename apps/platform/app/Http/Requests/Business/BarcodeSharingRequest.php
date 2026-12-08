<?php

namespace App\Http\Requests\Business;

use App\Http\Middleware\SetTenantContext;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * MIG-01, ADR 0023: whether the business suggests barcodes to the shared
 * catalogue. The owner's choice, like the other business settings.
 */
class BarcodeSharingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', SetTenantContext::requireMembership($this)->business) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return ['shares_barcodes' => ['required', 'boolean']];
    }

    public function shares(): bool
    {
        return $this->boolean('shares_barcodes');
    }
}

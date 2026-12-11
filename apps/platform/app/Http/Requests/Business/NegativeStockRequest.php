<?php

namespace App\Http\Requests\Business;

use App\Domain\Stock\NegativeStock;
use App\Http\Middleware\SetTenantContext;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POS-09, ADR 0027 part 8: what the till does when a sale would take an
 * item below zero. The owner's choice, like the other business settings.
 */
class NegativeStockRequest extends FormRequest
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
        return ['negative_stock' => ['required', 'string', Rule::enum(NegativeStock::class)]];
    }

    public function choice(): NegativeStock
    {
        return NegativeStock::from($this->string('negative_stock')->value());
    }
}

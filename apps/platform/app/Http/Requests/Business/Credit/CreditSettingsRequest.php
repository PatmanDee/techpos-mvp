<?php

namespace App\Http\Requests\Business\Credit;

use App\Domain\Credit\CreditTerms;
use App\Domain\Credit\Models\AccountEntry;
use App\Http\Requests\Business\WalletAdjustRequest;
use App\Support\Translation;
use Brick\Money\Money;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * CRD-01, ADR 0033: turning credit on with an account currency, a limit and
 * days to pay, or off.
 */
class CreditSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manage', AccountEntry::class);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $on = $this->boolean('enabled');

        return [
            'enabled' => ['required', 'boolean'],
            'currency' => [$on ? 'required' : 'nullable', 'string', Rule::in(WalletAdjustRequest::currencies())],
            'limit' => [$on ? 'required' : 'nullable', 'string', 'regex:/^\d{1,9}(\.\d{1,2})?$/D'],
            'terms_days' => [$on ? 'required' : 'nullable', 'integer', 'between:0,365'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'currency.required' => Translation::line('backoffice.credit.errors.currency'),
            'currency.in' => Translation::line('backoffice.credit.errors.currency'),
            'limit.required' => Translation::line('backoffice.credit.errors.limit'),
            'limit.regex' => Translation::line('backoffice.credit.errors.limit'),
            'terms_days.required' => Translation::line('backoffice.credit.errors.terms_days'),
            'terms_days.integer' => Translation::line('backoffice.credit.errors.terms_days'),
            'terms_days.between' => Translation::line('backoffice.credit.errors.terms_days'),
        ];
    }

    /**
     * Null turns credit off.
     */
    public function terms(): ?CreditTerms
    {
        if (! $this->boolean('enabled')) {
            return null;
        }

        return new CreditTerms(
            Money::of($this->string('limit')->value(), $this->string('currency')->value()),
            $this->integer('terms_days'),
        );
    }
}

<?php

namespace App\Http\Requests\Business\Credit;

use App\Domain\Credit\Models\AccountEntry;
use App\Domain\Credit\PaymentWays;
use App\Domain\Payments\Models\PaymentMethod;
use App\Http\Requests\Business\WalletAdjustRequest;
use App\Support\Translation;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * CRD-03, ADR 0033: a payment against an account. A currency the business
 * uses, an amount above zero, a way of paying the business takes (not the
 * account or store credit themselves), its reference when the method asks
 * for one (PAY-10), and a key so a repeated submit writes once.
 */
class CreditPaymentRequest extends FormRequest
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
        return [
            'currency' => ['required', 'string', Rule::in(WalletAdjustRequest::currencies())],
            'amount' => ['required', 'string', 'regex:/^\d{1,9}(\.\d{1,2})?$/D'],
            'method' => ['required', 'string', Rule::in(array_keys(PaymentWays::all()))],
            'reference' => ['nullable', 'string', 'max:64'],
            'key' => ['required', 'uuid'],
        ];
    }

    /**
     * @return list<\Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                if (BigDecimal::of($this->string('amount')->value())->isZero()) {
                    $validator->errors()->add('amount', Translation::line('backoffice.credit.errors.amount'));
                }

                if ($this->paymentMethod()->needs_reference && trim($this->string('reference')->value()) === '') {
                    $validator->errors()->add('reference', Translation::line('backoffice.credit.errors.reference'));
                }
            },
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
            'amount.required' => Translation::line('backoffice.credit.errors.amount'),
            'amount.regex' => Translation::line('backoffice.credit.errors.amount'),
            'method.required' => Translation::line('backoffice.credit.errors.method'),
            'method.in' => Translation::line('backoffice.credit.errors.method'),
            'reference.max' => Translation::line('backoffice.credit.errors.reference_max'),
        ];
    }

    public function money(): Money
    {
        return Money::of($this->string('amount')->value(), $this->string('currency')->value());
    }

    public function paymentMethod(): PaymentMethod
    {
        return PaymentWays::all()[$this->string('method')->value()];
    }

    public function reference(): ?string
    {
        $reference = trim($this->string('reference')->value());

        return $reference === '' ? null : $reference;
    }
}

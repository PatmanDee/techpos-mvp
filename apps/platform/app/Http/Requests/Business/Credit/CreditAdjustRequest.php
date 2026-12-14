<?php

namespace App\Http\Requests\Business\Credit;

use App\Domain\Credit\Models\AccountEntry;
use App\Support\Translation;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * ADR 0033: an adjustment to an account, in its currency: an amount above
 * zero, whether it adds to or takes off what is owed, a note, and a key so a
 * repeated submit writes once.
 */
class CreditAdjustRequest extends FormRequest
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
            'amount' => ['required', 'string', 'regex:/^\d{1,9}(\.\d{1,2})?$/D'],
            'direction' => ['required', Rule::in(['credit', 'debit'])],
            'note' => ['required', 'string', 'max:255'],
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
                if ($validator->errors()->isEmpty() && BigDecimal::of($this->string('amount')->value())->isZero()) {
                    $validator->errors()->add('amount', Translation::line('backoffice.credit.errors.amount'));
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
            'amount.required' => Translation::line('backoffice.credit.errors.amount'),
            'amount.regex' => Translation::line('backoffice.credit.errors.amount'),
            'direction.required' => Translation::line('backoffice.credit.errors.direction'),
            'direction.in' => Translation::line('backoffice.credit.errors.direction'),
            'note.required' => Translation::line('backoffice.credit.errors.note'),
            'note.max' => Translation::line('backoffice.credit.errors.note_max'),
        ];
    }

    /**
     * The signed decimal: a debit adds to what is owed, a credit takes off.
     */
    public function signedAmount(): string
    {
        $amount = BigDecimal::of($this->string('amount')->value());

        return (string) ($this->string('direction')->value() === 'debit' ? $amount : $amount->negated());
    }
}

<?php

namespace App\Http\Requests\Business\Credit;

use App\Domain\Credit\Models\AccountEntry;
use App\Support\Translation;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

/**
 * CRD-07, ADR 0033: the paper book's balance: an amount above zero and the
 * book's date, today or earlier in Harare.
 */
class CreditOpeningRequest extends FormRequest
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
            'on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.CarbonImmutable::now('Africa/Harare')->toDateString()],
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
            'on.required' => Translation::line('backoffice.credit.errors.on'),
            'on.date_format' => Translation::line('backoffice.credit.errors.on'),
            'on.before_or_equal' => Translation::line('backoffice.credit.errors.on'),
        ];
    }
}

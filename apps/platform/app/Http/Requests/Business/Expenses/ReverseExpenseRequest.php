<?php

namespace App\Http\Requests\Business\Expenses;

use App\Domain\Expenses\Models\Expense;
use App\Support\Translation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * ADR 0035: reversing an expense needs a reason.
 */
class ReverseExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manage', Expense::class);
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'max:255']];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => Translation::line('backoffice.expenses.errors.reason'),
            'reason.max' => Translation::line('backoffice.expenses.errors.note_long'),
        ];
    }
}

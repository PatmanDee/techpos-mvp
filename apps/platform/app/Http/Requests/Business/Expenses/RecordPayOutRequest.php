<?php

namespace App\Http\Requests\Business\Expenses;

use App\Domain\Expenses\ExpenseCategory;
use App\Domain\Expenses\Models\Expense;
use App\Support\Translation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * SHF-03, ADR 0035: "Record as expense" on a till pay-out needs only what
 * it was for.
 */
class RecordPayOutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manage', Expense::class);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'category' => ['required', Rule::enum(ExpenseCategory::class)],
            'confirmed' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'category.required' => Translation::line('backoffice.expenses.errors.category'),
            'category.enum' => Translation::line('backoffice.expenses.errors.category'),
        ];
    }

    public function category(): ExpenseCategory
    {
        return ExpenseCategory::from($this->string('category')->value());
    }
}

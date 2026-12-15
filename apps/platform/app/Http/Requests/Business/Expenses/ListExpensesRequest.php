<?php

namespace App\Http\Requests\Business\Expenses;

use App\Domain\Expenses\Data\ExpenseFilters;
use App\Domain\Expenses\ExpenseCategory;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Tax\TaxRates;
use App\Support\Translation;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * ADR 0035: the Expenses list's filters. Days are Y-m-d in Harare; the shop
 * is one of the business's, or "business" for expenses of no one shop.
 */
class ListExpensesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('viewAny', Expense::class);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'store' => ['nullable', 'string', self::shop(...)],
            'category' => ['nullable', Rule::enum(ExpenseCategory::class)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'category.enum' => Translation::line('backoffice.expenses.errors.category'),
            'from.date_format' => Translation::line('backoffice.expenses.errors.day'),
            'to.date_format' => Translation::line('backoffice.expenses.errors.day'),
        ];
    }

    public function filters(): ExpenseFilters
    {
        $day = fn (string $key): ?CarbonImmutable => $this->filled($key)
            ? CarbonImmutable::parse($this->string($key)->value(), TaxRates::TIMEZONE)->startOfDay()
            : null;

        return new ExpenseFilters(
            store: $this->filled('store') ? $this->string('store')->value() : null,
            category: ExpenseCategory::tryFrom($this->string('category')->value()),
            from: $day('from'),
            to: $day('to'),
        );
    }

    /**
     * @param  Closure(string): mixed  $fail
     */
    private static function shop(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value !== ExpenseFilters::WHOLE_BUSINESS && (! is_string($value) || ! Str::isUuid($value))) {
            $fail(Translation::line('backoffice.expenses.errors.shop'));
        }
    }
}

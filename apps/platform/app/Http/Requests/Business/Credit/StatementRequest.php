<?php

namespace App\Http\Requests\Business\Credit;

use App\Domain\Credit\CreditAging;
use App\Domain\Credit\Models\AccountEntry;
use App\Support\Translation;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * CRD-04, ADR 0033 part 8: the period of a statement, whole Harare days.
 * Without one, this month up to today.
 */
class StatementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('viewAny', AccountEntry::class);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'from.date_format' => Translation::line('backoffice.credit.statement.errors.date'),
            'to.date_format' => Translation::line('backoffice.credit.statement.errors.date'),
            'to.after_or_equal' => Translation::line('backoffice.credit.statement.errors.to'),
        ];
    }

    public function to(): CarbonImmutable
    {
        return self::day($this->string('to')->value()) ?? CarbonImmutable::now(CreditAging::ZONE)->startOfDay();
    }

    public function from(): CarbonImmutable
    {
        return self::day($this->string('from')->value()) ?? $this->to()->startOfMonth();
    }

    private static function day(string $value): ?CarbonImmutable
    {
        return $value === '' ? null : CarbonImmutable::createFromFormat('Y-m-d', $value, CreditAging::ZONE)?->startOfDay();
    }
}

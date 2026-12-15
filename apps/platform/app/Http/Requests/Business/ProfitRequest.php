<?php

namespace App\Http\Requests\Business;

use App\Domain\Profit\ProfitFilters;
use App\Domain\Profit\ProfitReport;
use App\Domain\Tax\TaxRates;
use App\Support\Translation;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * EXP-03, ADR 0035: the profit page's period and shop. Days are Y-m-d in
 * Harare; without them it is this month so far.
 */
class ProfitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('view', ProfitReport::class);
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'store' => ['nullable', 'uuid'],
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $day = Translation::line('backoffice.expenses.errors.day');

        return [
            'from.required_with' => $day,
            'from.date_format' => $day,
            'to.required_with' => $day,
            'to.date_format' => $day,
            'to.after_or_equal' => Translation::line('backoffice.profit.errors.order'),
        ];
    }

    public function filters(): ProfitFilters
    {
        $today = CarbonImmutable::now(TaxRates::TIMEZONE);

        return ProfitFilters::days(
            $this->filled('from') ? $this->string('from')->value() : $today->startOfMonth()->format('Y-m-d'),
            $this->filled('to') ? $this->string('to')->value() : $today->format('Y-m-d'),
            $this->filled('store') ? $this->string('store')->value() : null,
        );
    }
}

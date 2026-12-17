<?php

namespace App\Http\Requests\Business\Payments;

use App\Domain\Payments\CheckStatus;
use App\Domain\Payments\Data\PaymentCheckFilters;
use App\Domain\Payments\Models\PaymentCheck;
use App\Domain\Tax\TaxRates;
use App\Support\Translation;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * ADR 0036: the Payment checks list's filters. Days are Y-m-d in Harare.
 */
class ListPaymentChecksRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('viewAny', PaymentCheck::class);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::enum(CheckStatus::class)],
            'store' => ['nullable', 'uuid'],
            'cashier' => ['nullable', 'uuid'],
            'method' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $filter = Translation::line('backoffice.payment_checks.errors.filter');
        $day = Translation::line('backoffice.payment_checks.errors.day');

        return [
            'status.enum' => $filter, 'store.uuid' => $filter, 'cashier.uuid' => $filter, 'method.uuid' => $filter,
            'from.date_format' => $day, 'to.date_format' => $day,
        ];
    }

    public function filters(): PaymentCheckFilters
    {
        $text = fn (string $key): ?string => $this->filled($key) ? $this->string($key)->value() : null;
        $day = fn (string $key): ?CarbonImmutable => $this->filled($key)
            ? CarbonImmutable::parse($this->string($key)->value(), TaxRates::TIMEZONE)->startOfDay()
            : null;

        return new PaymentCheckFilters(
            status: CheckStatus::tryFrom($this->string('status')->value()),
            store: $text('store'),
            cashier: $text('cashier'),
            method: $text('method'),
            from: $day('from'),
            to: $day('to'),
        );
    }
}

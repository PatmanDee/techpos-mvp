<?php

namespace App\Http\Requests\Business\Shifts;

use App\Domain\Shifts\Data\ShiftFilters;
use App\Domain\Shifts\Models\Shift;
use App\Domain\Tax\TaxRates;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/**
 * ADR 0034: the Shifts list's filters. Days are Y-m-d in Harare.
 */
class ListShiftsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Shift::class) ?? false;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'store' => ['nullable', 'uuid'],
            'device' => ['nullable', 'uuid'],
            'cashier' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', 'in:open,closed'],
            'over' => ['nullable', 'in:0,1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'from.date_format' => __('backoffice.shifts.errors.day'),
            'to.date_format' => __('backoffice.shifts.errors.day'),
        ];
    }

    public function filters(): ShiftFilters
    {
        $day = fn (string $key): ?CarbonImmutable => $this->filled($key)
            ? CarbonImmutable::createFromFormat('Y-m-d', $this->string($key)->value(), TaxRates::TIMEZONE) ?: null
            : null;
        $text = fn (string $key): ?string => $this->filled($key) ? $this->string($key)->value() : null;

        return new ShiftFilters(
            storeId: $text('store'),
            deviceId: $text('device'),
            membershipId: $text('cashier'),
            from: $day('from'),
            to: $day('to'),
            status: $text('status'),
            overOnly: $this->string('over')->value() === '1',
        );
    }
}

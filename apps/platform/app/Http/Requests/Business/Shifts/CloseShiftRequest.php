<?php

namespace App\Http\Requests\Business\Shifts;

use App\Domain\Shifts\Models\Shift;
use Illuminate\Foundation\Http\FormRequest;

/**
 * ADR 0034: closing a shift from the back office needs a reason.
 */
class CloseShiftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('close', Shift::class) ?? false;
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
            'reason.required' => __('backoffice.shifts.errors.reason'),
            'reason.max' => __('backoffice.shifts.errors.reason_long'),
        ];
    }
}

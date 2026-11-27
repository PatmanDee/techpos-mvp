<?php

namespace App\Http\Requests\Business;

use App\Domain\Identity\Models\Membership;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * EMP-03: a new PIN for an employee. The PIN rules themselves live in
 * SetPin (ADR 0010), so they are the same everywhere.
 */
class SetPinRequest extends FormRequest
{
    public function authorize(): bool
    {
        $membership = $this->route('membership');

        return $membership instanceof Membership && ($this->user()?->can('setPin', $membership) ?? false);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return ['pin' => ['required', 'string', 'max:8']];
    }
}

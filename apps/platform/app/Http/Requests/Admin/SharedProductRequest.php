<?php

namespace App\Http\Requests\Admin;

use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * MIG-01, ADR 0023: an operator's entry in the shared catalogue. Identity
 * only: a name, and optionally a brand, a size and a category name.
 */
class SharedProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->is_platform_operator;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:128'],
            'brand' => ['nullable', 'string', 'max:64'],
            'size' => ['nullable', 'string', 'max:32'],
            'category_name' => ['nullable', 'string', 'max:64'],
        ];
    }

    public function text(string $field): ?string
    {
        $value = trim($this->string($field)->value());

        return $value === '' ? null : $value;
    }
}

<?php

namespace App\Http\Requests\Business;

use App\Domain\Tenancy\Models\Counter;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * DEV-04: a counter's name.
 */
class CounterRequest extends FormRequest
{
    public function authorize(): bool
    {
        $counter = $this->route('counter');

        return $counter instanceof Counter
            ? $this->user()?->can('update', $counter) ?? false
            : $this->user()?->can('create', Counter::class) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:64']];
    }

    public function counterName(): string
    {
        return $this->string('name')->trim()->value();
    }
}

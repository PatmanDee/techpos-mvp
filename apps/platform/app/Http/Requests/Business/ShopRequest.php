<?php

namespace App\Http\Requests\Business;

use App\Domain\Tenancy\Models\Store;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * ONB-04, LOC-01: a new shop, or changes to one. The code is 1 to 8
 * letters or digits and unique in the business, archived shops included,
 * because old receipts carry it (ADR 0010).
 */
class ShopRequest extends FormRequest
{
    public function authorize(): bool
    {
        $store = $this->shop();

        return $store === null
            ? $this->user()?->can('create', Store::class) ?? false
            : $this->user()?->can('update', $store) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => [
                'required', 'string', 'regex:/^[A-Z0-9]{1,8}$/D',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $query = Store::query()->where('code', $value);
                    $store = $this->shop();

                    if ($store !== null) {
                        $query->whereKeyNot($store->id);
                    }

                    if ($query->exists()) {
                        $fail(__('Another shop already uses this code.'));
                    }
                },
            ],
            'address' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['code.regex' => __('A store code is 1 to 8 letters or digits, for example HRE1.')];
    }

    public function shopName(): string
    {
        return $this->string('name')->trim()->value();
    }

    public function code(): string
    {
        return $this->string('code')->value();
    }

    public function address(): ?string
    {
        return $this->filled('address') ? $this->string('address')->trim()->value() : null;
    }

    protected function prepareForValidation(): void
    {
        $code = $this->input('code');

        if (is_string($code)) {
            $this->merge(['code' => strtoupper(trim($code))]);
        }
    }

    private function shop(): ?Store
    {
        $store = $this->route('store');

        return $store instanceof Store ? $store : null;
    }
}

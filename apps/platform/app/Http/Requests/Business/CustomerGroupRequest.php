<?php

namespace App\Http\Requests\Business;

use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Customers\Models\Customer;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * CUS-04, ADR 0031: a customer group's name and the price level its
 * customers buy at (one of the business's active levels, or none for
 * Retail).
 */
class CustomerGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manage', Customer::class);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60'],
            'price_level_id' => ['nullable', 'uuid', function (string $attribute, mixed $value, Closure $fail): void {
                if (! PriceLevel::query()->whereNull('archived_at')->whereKey($value)->exists()) {
                    $fail(self::line('backoffice.customers.errors.price_level'));
                }
            }],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['name.required' => self::line('backoffice.customer_groups.errors.name_required')];
    }

    public function name(): string
    {
        return trim($this->string('name')->value());
    }

    public function priceLevelId(): ?string
    {
        $value = $this->input('price_level_id');

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function line(string $key): string
    {
        $line = __($key);

        return is_string($line) ? $line : $key;
    }
}

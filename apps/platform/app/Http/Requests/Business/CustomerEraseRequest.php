<?php

namespace App\Http\Requests\Business;

use App\Domain\Customers\Models\Customer;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * CUS-05, ADR 0031: erasing a customer cannot be undone, so the owner
 * types their password and the customer's name.
 */
class CustomerEraseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('erase', Customer::class);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $customer = $this->route('customer');
        $name = $customer instanceof Customer ? $customer->name : '';

        return [
            'password' => ['required', 'string', 'current_password'],
            'confirm' => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail) use ($name): void {
                if (! is_string($value) || mb_strtolower(trim($value)) !== mb_strtolower($name)) {
                    $fail(self::line('backoffice.customers.erase.errors.confirm'));
                }
            }],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'password.required' => self::line('backoffice.customers.erase.errors.password'),
            'password.current_password' => self::line('backoffice.customers.erase.errors.password'),
            'confirm.required' => self::line('backoffice.customers.erase.errors.confirm'),
        ];
    }

    private static function line(string $key): string
    {
        $line = __($key);

        return is_string($line) ? $line : $key;
    }
}

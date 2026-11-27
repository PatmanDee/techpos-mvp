<?php

namespace App\Http\Requests\Admin;

use App\Domain\Identity\PhoneNumber;
use App\Domain\Tenancy\BusinessType;
use App\Domain\Tenancy\Data\NewBusiness;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * ADR 0015: a client added by an operator after a demo. The owner completes
 * VAT details and the rest in Business settings.
 */
class StoreClientRequest extends FormRequest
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
            'business_name' => ['required', 'string', 'max:255'],
            'trading_name' => ['nullable', 'string', 'max:255'],
            'business_type' => ['required', Rule::enum(BusinessType::class)],
            'owner_name' => ['required', 'string', 'max:255'],
            'owner_phone' => ['required', 'string', 'max:32', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_string($value) || ! PhoneNumber::isValid($value)) {
                    $fail(__('Enter a valid mobile number.'));
                }
            }],
            'shop_name' => ['required', 'string', 'max:255'],
            'shop_code' => ['required', 'string', 'regex:/^[A-Z0-9]{1,8}$/D'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['shop_code.regex' => __('A store code is 1 to 8 letters or digits, for example HRE1.')];
    }

    public function ownerName(): string
    {
        return $this->string('owner_name')->trim()->value();
    }

    public function ownerPhone(): string
    {
        return PhoneNumber::parse($this->string('owner_phone')->value())->e164;
    }

    public function toBusiness(): NewBusiness
    {
        return new NewBusiness(
            name: $this->string('business_name')->trim()->value(),
            businessType: $this->enum('business_type', BusinessType::class) ?? BusinessType::General,
            storeName: $this->string('shop_name')->trim()->value(),
            storeCode: $this->string('shop_code')->value(),
            tradingName: $this->filled('trading_name') ? $this->string('trading_name')->trim()->value() : null,
        );
    }

    protected function prepareForValidation(): void
    {
        $code = $this->input('shop_code');

        if (is_string($code)) {
            $this->merge(['shop_code' => strtoupper(trim($code))]);
        }
    }
}

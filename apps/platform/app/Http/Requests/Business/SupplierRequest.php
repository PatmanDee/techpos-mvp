<?php

namespace App\Http\Requests\Business;

use App\Domain\Identity\PhoneNumber;
use App\Domain\Purchasing\Data\SupplierData;
use App\Domain\Purchasing\Models\Supplier;
use App\Domain\Tenancy\Models\BusinessCurrency;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * SUP-01, ADR 0028: a supplier. Only the name is needed. The WhatsApp
 * number must be a mobile number (it is for orders by WhatsApp, SUP-09);
 * the phone may be any number, a landline too. The currency is one the
 * business takes.
 */
class SupplierRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manage', Supplier::class);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^[0-9+() -]+$/'],
            'whatsapp' => ['nullable', 'string', 'max:20', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! PhoneNumber::isValid($value)) {
                    $fail(__('Enter a mobile number, such as 0772 123 456.'));
                }
            }],
            'email' => ['nullable', 'string', 'email', 'max:190'],
            'address' => ['nullable', 'string', 'max:500'],
            'terms_days' => ['nullable', 'integer', 'between:0,365'],
            'currency' => ['nullable', 'string', Rule::in(self::currencies())],
            'vat_number' => ['nullable', 'string', 'max:32'],
            'note' => ['nullable', 'string', 'max:1000'],
            'from_receipt' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => __('Enter the supplier\'s name.'),
            'phone.regex' => __('Enter a phone number with digits only.'),
            'terms_days.integer' => __('Enter a whole number of days.'),
            'terms_days.between' => __('Enter between 0 and 365 days.'),
            'currency.in' => __('Choose a currency your business takes.'),
        ];
    }

    public function toData(): SupplierData
    {
        $whatsapp = $this->text('whatsapp');
        $terms = $this->text('terms_days');

        return new SupplierData(
            name: (string) $this->text('name'),
            contactName: $this->text('contact_name'),
            phone: $this->text('phone'),
            whatsapp: $whatsapp === null ? null : PhoneNumber::parse($whatsapp)->e164,
            email: $this->text('email'),
            address: $this->text('address'),
            termsDays: $terms === null ? null : (int) $terms,
            currency: $this->text('currency'),
            vatNumber: $this->text('vat_number'),
            note: $this->text('note'),
        );
    }

    /**
     * @return list<string>
     */
    public static function currencies(): array
    {
        return array_values(BusinessCurrency::query()
            ->whereNull('archived_at')
            ->orderBy('position')
            ->pluck('currency')
            ->map(fn (mixed $code): string => is_string($code) ? $code : '')
            ->all());
    }

    private function text(string $key): ?string
    {
        $value = $this->input($key);
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }
}

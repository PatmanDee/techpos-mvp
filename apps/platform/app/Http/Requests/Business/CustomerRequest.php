<?php

namespace App\Http\Requests\Business;

use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Customers\Data\CustomerData;
use App\Domain\Customers\Models\Customer;
use App\Domain\Customers\Models\CustomerGroup;
use App\Domain\Identity\PhoneNumber;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

/**
 * CUS-01, CUS-02, CUS-04, ADR 0031: a customer as the form sends it. A name
 * and a mobile number (WhatsApp and SMS go to it). TIN and VAT number are
 * digits of the lengths in config/pos.php, as for the business (ONB-02); a
 * VAT number needs a TIN. Group and level are the business's own, active.
 * Adding a customer needs their consent to keep the details; the consent
 * switches are read only when adding (later changes are recorded on the
 * customer's page).
 */
class CustomerRequest extends FormRequest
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
        $adding = $this->route('customer') === null;

        return [
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:24', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! PhoneNumber::isValid($value)) {
                    $fail(__('backoffice.customers.errors.phone_invalid'));
                }
            }],
            'email' => ['nullable', 'string', 'email', 'max:190'],
            'address' => ['nullable', 'string', 'max:500'],
            'tin' => ['nullable', 'string', 'digits:'.config()->integer('pos.tax_ids.tin_digits')],
            'vat_number' => ['nullable', 'string', 'digits:'.config()->integer('pos.tax_ids.vat_number_digits')],
            'notes' => ['nullable', 'string', 'max:1000'],
            'customer_group_id' => ['nullable', 'uuid', function (string $attribute, mixed $value, Closure $fail): void {
                if (! CustomerGroup::query()->active()->whereKey($value)->exists()) {
                    $fail(__('backoffice.customers.errors.group'));
                }
            }],
            'price_level_id' => ['nullable', 'uuid', function (string $attribute, mixed $value, Closure $fail): void {
                if (! PriceLevel::query()->whereNull('archived_at')->whereKey($value)->exists()) {
                    $fail(__('backoffice.customers.errors.price_level'));
                }
            }],
            'consents_details' => $adding ? ['accepted'] : ['sometimes'],
            'consents_messages' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => self::line('backoffice.customers.errors.name_required'),
            'phone.required' => self::line('backoffice.customers.errors.phone_required'),
            'email.email' => self::line('backoffice.customers.errors.email'),
            'tin.digits' => self::line('backoffice.customers.errors.tin'),
            'vat_number.digits' => self::line('backoffice.customers.errors.vat_number'),
            'consents_details.accepted' => self::line('backoffice.customers.errors.details_consent'),
        ];
    }

    /**
     * @return array<int, Closure>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->text('vat_number') !== null && $this->text('tin') === null) {
                $validator->errors()->add('vat_number', self::line('backoffice.customers.errors.vat_needs_tin'));
            }
        }];
    }

    public function toData(): CustomerData
    {
        return new CustomerData(
            name: (string) $this->text('name'),
            phone: PhoneNumber::parse((string) $this->text('phone'))->e164,
            email: $this->text('email'),
            address: $this->text('address'),
            tin: $this->text('tin'),
            vatNumber: $this->text('vat_number'),
            notes: $this->text('notes'),
            groupId: $this->text('customer_group_id'),
            priceLevelId: $this->text('price_level_id'),
        );
    }

    public function messagesConsent(): bool
    {
        return $this->boolean('consents_messages');
    }

    private function text(string $key): ?string
    {
        $value = $this->input($key);
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }

    private static function line(string $key): string
    {
        $line = __($key);

        return is_string($line) ? $line : $key;
    }
}

<?php

namespace App\Http\Requests\Api\V1\Devices;

use App\Domain\Devices\Data\DeviceRegistration;
use App\Support\AppVersion;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RegisterDeviceRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'max:32'],
            'password' => ['required', 'string', 'max:255'],
            /** Authenticator code, recovery code, or the new-device code sent by WhatsApp/SMS. */
            'code' => ['required', 'string', 'max:64'],
            'business_id' => ['required', 'uuid'],
            'store_id' => ['required', 'uuid'],
            'counter_id' => ['nullable', 'uuid'],
            'name' => ['required', 'string', 'max:64'],
            'platform' => ['required', Rule::in(AppVersion::platforms())],
            'app_version' => ['required', 'string', 'regex:/^\d{1,6}\.\d{1,6}\.\d{1,6}$/D'],
        ];
    }

    public function toData(): DeviceRegistration
    {
        return new DeviceRegistration(
            phone: $this->string('phone')->value(),
            password: $this->string('password')->value(),
            code: $this->string('code')->value(),
            businessId: $this->string('business_id')->value(),
            storeId: $this->string('store_id')->value(),
            counterId: $this->filled('counter_id') ? $this->string('counter_id')->value() : null,
            name: $this->string('name')->value(),
            platform: $this->string('platform')->value(),
            appVersion: $this->string('app_version')->value(),
        );
    }
}

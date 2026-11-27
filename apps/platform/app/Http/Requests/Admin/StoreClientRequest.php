<?php

namespace App\Http\Requests\Admin;

use App\Domain\Identity\PhoneNumber;
use App\Domain\Licensing\Data\LicenceTerms;
use App\Domain\Licensing\LicenceState;
use App\Domain\Licensing\Models\Plan;
use App\Domain\Licensing\Module;
use App\Domain\Tenancy\BusinessType;
use App\Domain\Tenancy\Data\NewBusiness;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * ADR 0015: a client added by an operator after a demo. The owner completes
 * VAT details and the rest in Business settings. ADR 0016: the licence
 * (plan, add-ons, dates, grace days); anything left out takes the default
 * trial. An empty end date means the licence never ends.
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
            'plan_id' => ['nullable', 'uuid', Rule::exists(Plan::class, 'id')],
            'add_ons' => ['nullable', 'array'],
            'add_ons.*' => ['string', Rule::in(Module::keys(Module::addOns()))],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d'],
            'grace_days' => ['nullable', 'integer', 'min:0', 'max:90'],
            'is_trial' => ['nullable', 'boolean'],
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

    public function toLicenceTerms(): LicenceTerms
    {
        $default = LicenceTerms::trial($this->filled('plan_id') ? Plan::query()->findOrFail($this->string('plan_id')->value()) : null);
        $startsOn = $this->filled('starts_on') ? self::day($this->string('starts_on')->value()) : $default->startsOn;

        return new LicenceTerms(
            plan: $default->plan,
            addOns: Module::fromKeys($this->array('add_ons')),
            startsOn: $startsOn,
            endsOn: match (true) {
                $this->filled('ends_on') => self::day($this->string('ends_on')->value()),
                $this->has('ends_on') => null,
                default => $startsOn->addDays(LicenceTerms::config('trial_days', 30)),
            },
            graceDays: $this->filled('grace_days') ? $this->integer('grace_days') : $default->graceDays,
            isTrial: $this->has('is_trial') ? $this->boolean('is_trial') : true,
        );
    }

    private static function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, LicenceState::timezone()) ?: LicenceState::today();
    }

    protected function prepareForValidation(): void
    {
        $code = $this->input('shop_code');

        if (is_string($code)) {
            $this->merge(['shop_code' => strtoupper(trim($code))]);
        }
    }
}

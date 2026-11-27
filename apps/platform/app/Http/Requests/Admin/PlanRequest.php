<?php

namespace App\Http\Requests\Admin;

use App\Domain\Licensing\Data\PlanDefinition;
use App\Domain\Licensing\Module;
use App\Models\User;
use Brick\Money\Money;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * ADR 0016: a plan as an operator sets it, or an add-on's price. Prices are
 * decimal strings in USD (e.g. "12.50"), turned into minor units; never a
 * float. An empty limit means no limit.
 */
class PlanRequest extends FormRequest
{
    /** Up to 9,999,999.99 USD, two decimals at most. */
    public const string PRICE_PATTERN = 'regex:/^\d{1,7}(\.\d{1,2})?$/D';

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
        $price = ['price' => ['required', 'string', self::PRICE_PATTERN]];

        if ($this->route()?->getName() === 'admin.add-ons.update') {
            return $price;
        }

        return [
            'name' => ['required', 'string', 'max:64'],
            ...$price,
            'modules' => ['nullable', 'array'],
            'modules.*' => ['string', Rule::in(Module::keys(self::bundleable()))],
            'max_shops' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'max_devices' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'max_staff' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['price.regex' => __('Enter a price in US dollars, for example 10 or 12.50.')];
    }

    /**
     * Modules a plan may bundle: not Core (always in) and not the add-ons.
     *
     * @return list<Module>
     */
    public static function bundleable(): array
    {
        return array_values(array_filter(Module::cases(), fn (Module $module): bool => $module !== Module::Core && ! $module->isAddOn()));
    }

    public function price(): Money
    {
        return Money::of($this->string('price')->value(), 'USD');
    }

    public function toDefinition(): PlanDefinition
    {
        return new PlanDefinition(
            name: $this->string('name')->trim()->value(),
            price: $this->price(),
            modules: Module::fromKeys($this->array('modules')),
            maxShops: $this->limit('max_shops'),
            maxDevices: $this->limit('max_devices'),
            maxStaff: $this->limit('max_staff'),
        );
    }

    private function limit(string $field): ?int
    {
        return $this->filled($field) ? $this->integer($field) : null;
    }
}

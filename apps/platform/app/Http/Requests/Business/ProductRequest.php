<?php

namespace App\Http\Requests\Business;

use App\Domain\Catalogue\Barcode;
use App\Domain\Catalogue\Data\ProductData;
use App\Domain\Catalogue\Data\VariantData;
use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\PricedCurrencies;
use App\Domain\Tax\TaxCategory;
use App\Http\Middleware\SetTenantContext;
use App\Models\User;
use App\Policies\CataloguePolicy;
use Brick\Money\Currency;
use Brick\Money\Money;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * PRD-01, PRD-02, PRD-09, CUR-04, ADR 0017: the product form. Prices and
 * costs are decimal strings in their currency ("2.31"), never floats; they
 * become integer minor units. Every variant needs a Retail price in the
 * main currency; other levels and currencies are optional. Prices are only
 * taken in the currencies the business prices in.
 */
class ProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->route('product') instanceof Product
            ? Gate::allows('update', Product::class)
            : Gate::allows('create', Product::class);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $base = SetTenantContext::requireMembership($this)->business->base_currency;

        return [
            'name' => ['required', 'string', 'max:255'],
            'category_id' => ['nullable', 'uuid', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! Category::query()->whereKey($value)->exists()) {
                    $fail(__('Choose one of your categories.'));
                }
            }],
            'description' => ['nullable', 'string', 'max:2000'],
            'tax_category' => ['nullable', Rule::enum(TaxCategory::class)],
            'available_for_sale' => ['boolean'],
            'variants' => ['required', 'array', 'min:1', 'max:100'],
            'variants.*.id' => ['nullable', 'uuid'],
            'variants.*.name' => ['nullable', 'string', 'max:64'],
            'variants.*.sku' => ['nullable', 'string', 'regex:/^[A-Za-z0-9._\-]{1,32}$/D'],
            'variants.*.barcodes' => ['nullable', 'array', 'max:10'],
            'variants.*.barcodes.*' => ['string', 'distinct', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! Barcode::isValid($value)) {
                    $fail(__('This is not a barcode a scanner can read. Check the digits.'));
                }
            }],
            'variants.*.cost' => ['nullable', 'string', self::amountPattern($base)],
            'variants.*.prices' => ['required', 'array'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'variants.*.sku.regex' => __('A SKU is up to 32 letters, digits, dots, dashes or underscores.'),
            'variants.*.cost.regex' => __('Enter the cost as an amount, for example 1.50.'),
            'variants.*.barcodes.*.distinct' => __('This barcode is listed twice.'),
        ];
    }

    /**
     * @return array<int, Closure(Validator): void>
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->checkVariants($validator)];
    }

    public function mayChangeCosts(): bool
    {
        $user = $this->user();

        return $user instanceof User && CataloguePolicy::seesCosts($user);
    }

    public function toData(): ProductData
    {
        $base = SetTenantContext::requireMembership($this)->business->base_currency;
        $variants = [];

        foreach ($this->variantsInput() as $variant) {
            $prices = [];

            foreach (self::arrayOf($variant['prices'] ?? null) as $levelId => $byCurrency) {
                foreach (self::arrayOf($byCurrency) as $currency => $amount) {
                    if (is_string($amount) && $amount !== '' && is_string($currency)) {
                        $prices[(string) $levelId][$currency] = Money::of($amount, $currency);
                    }
                }
            }

            $cost = self::text($variant['cost'] ?? null);

            $variants[] = new VariantData(
                id: self::text($variant['id'] ?? null),
                name: self::text($variant['name'] ?? null),
                sku: self::text($variant['sku'] ?? null),
                barcodes: self::barcodes($variant['barcodes'] ?? null),
                cost: $cost === null ? null : Money::of($cost, $base),
                prices: $prices,
            );
        }

        return new ProductData(
            name: $this->string('name')->trim()->value(),
            categoryId: $this->filled('category_id') ? $this->string('category_id')->value() : null,
            description: $this->filled('description') ? $this->string('description')->trim()->value() : null,
            taxCategory: $this->enum('tax_category', TaxCategory::class) ?? TaxCategory::Standard,
            availableForSale: $this->boolean('available_for_sale', true),
            variants: $variants,
        );
    }

    protected function prepareForValidation(): void
    {
        $variants = [];

        foreach ($this->variantsInput() as $index => $variant) {
            $variant['barcodes'] = self::barcodes($variant['barcodes'] ?? null);
            $variants[$index] = $variant;
        }

        if ($variants !== []) {
            $this->merge(['variants' => $variants]);
        }
    }

    private function checkVariants(Validator $validator): void
    {
        $business = SetTenantContext::requireMembership($this)->business;
        $currencies = PricedCurrencies::of($business);
        $levels = PriceLevel::query()->whereNull('archived_at')->get()->keyBy('id');
        $retail = $levels->first(fn (PriceLevel $level): bool => $level->isRetail());
        $variants = $this->variantsInput();

        foreach ($variants as $index => $variant) {
            if (count($variants) > 1 && self::text($variant['name'] ?? null) === null) {
                $validator->errors()->add("variants.{$index}.name", __('Give each variant a name, for example Red or 1 litre.'));
            }

            $prices = $variant['prices'] ?? null;

            if (! is_array($prices)) {
                continue;
            }

            foreach ($prices as $levelId => $byCurrency) {
                if (! $levels->has($levelId) || ! is_array($byCurrency)) {
                    $validator->errors()->add("variants.{$index}.prices", __('Choose one of your price levels.'));

                    continue;
                }

                foreach ($byCurrency as $currency => $amount) {
                    if ($amount === null || $amount === '') {
                        continue;
                    }

                    if (! is_string($currency) || ! in_array($currency, $currencies, true)) {
                        $validator->errors()->add("variants.{$index}.prices.{$levelId}", __('Prices are set only in the currencies you price in.'));
                    } elseif (! is_string($amount) || preg_match(self::regex($currency), $amount) !== 1) {
                        $validator->errors()->add("variants.{$index}.prices.{$levelId}.{$currency}", __('Enter the price as an amount, for example 2.50.'));
                    }
                }
            }

            $retailPrices = $retail === null ? [] : self::arrayOf($prices[$retail->id] ?? null);
            $retailPrice = $retailPrices[$business->base_currency] ?? null;

            if (! is_string($retailPrice) || $retailPrice === '') {
                $validator->errors()->add("variants.{$index}.prices", __('Every variant needs a Retail price in :currency.', ['currency' => $business->base_currency]));
            }
        }
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function variantsInput(): array
    {
        $variants = [];

        foreach (self::arrayOf($this->input('variants')) as $variant) {
            if (is_array($variant)) {
                $variants[] = $variant;
            }
        }

        return $variants;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function arrayOf(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @return list<string>
     */
    private static function barcodes(mixed $value): array
    {
        $barcodes = [];

        foreach (self::arrayOf($value) as $barcode) {
            $text = self::text($barcode);

            if ($text !== null) {
                $barcodes[] = $text;
            }
        }

        return $barcodes;
    }

    private static function amountPattern(string $currency): string
    {
        return 'regex:'.self::regex($currency);
    }

    /**
     * Whole units and up to the currency's decimal places, never negative.
     */
    private static function regex(string $currency): string
    {
        $digits = Currency::of($currency)->getDefaultFractionDigits();

        return $digits === 0 ? '/^\d{1,9}$/D' : '/^\d{1,9}(\.\d{1,'.$digits.'})?$/D';
    }
}

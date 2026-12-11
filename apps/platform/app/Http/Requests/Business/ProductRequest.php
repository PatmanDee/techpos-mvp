<?php

namespace App\Http\Requests\Business;

use App\Domain\Catalogue\Barcode;
use App\Domain\Catalogue\Data\PackData;
use App\Domain\Catalogue\Data\ProductData;
use App\Domain\Catalogue\Data\VariantData;
use App\Domain\Catalogue\Data\VariantStock;
use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\PricedCurrencies;
use App\Domain\Catalogue\Tile;
use App\Domain\Catalogue\Unit;
use App\Domain\Tax\TaxCategory;
use App\Domain\Tenancy\Models\Store;
use App\Http\Middleware\SetTenantContext;
use App\Models\User;
use App\Policies\CataloguePolicy;
use Brick\Math\BigDecimal;
use Brick\Money\Currency;
use Brick\Money\Money;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * PRD-01, PRD-02, PRD-09, CUR-04, ADR 0017: the product form. Prices and
 * costs are decimal strings in their currency ("2.31"), never floats; they
 * become integer minor units. Every variant needs a Retail price in the
 * main currency; other levels and currencies are optional. Prices are only
 * taken in the currencies the business prices in. A shop may have its own
 * prices (LOC-01, ADR 0021), keyed by shop id, for its active shops only.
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
            'tile' => ['nullable', 'array'],
            'tile.colour' => ['nullable', Rule::in(Tile::COLOURS)],
            'tile.shape' => ['nullable', Rule::in(Tile::SHAPES)],
            'tile.image' => ['boolean'],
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
            'variants.*.prices' => ['nullable', 'array'],
            'variants.*.shop_prices' => ['nullable', 'array'],
            'variants.*.unit' => ['nullable', Rule::enum(Unit::class)],
            'variants.*.open_price' => ['boolean'],
            'variants.*.track_stock' => ['boolean'],
            'variants.*.low_stock_at' => ['nullable', 'string', 'regex:/^\d{1,9}(\.\d{1,3})?$/'],
            'variants.*.packs' => ['nullable', 'array', 'max:10'],
            'variants.*.packs.*.id' => ['nullable', 'uuid'],
            'variants.*.packs.*.name' => ['required', 'string', 'max:32'],
            'variants.*.packs.*.factor' => ['required', 'string'],
            'variants.*.packs.*.sold' => ['boolean'],
            'variants.*.packs.*.bought' => ['boolean'],
            'variants.*.packs.*.barcodes' => ['nullable', 'array', 'max:10'],
            'variants.*.packs.*.barcodes.*' => ['string', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! Barcode::isValid($value)) {
                    $fail(__('This is not a barcode a scanner can read. Check the digits.'));
                }
            }],
            'variants.*.packs.*.prices' => ['nullable', 'array'],
            'variants.*.packs.*.shop_prices' => ['nullable', 'array'],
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
            'variants.*.unit.enum' => __('Choose one of the units.'),
            'variants.*.low_stock_at.regex' => __('Enter how many units count as low: zero or more, with up to 3 decimals.'),
            'variants.*.packs.max' => __('A variant has up to 10 packs.'),
            'variants.*.packs.*.name.required' => __('Give the pack a name, for example Case or Pack of 6.'),
            'variants.*.packs.*.factor.required' => self::factorMessage(),
            'variants.*.packs.*.factor.string' => self::factorMessage(),
            'tile.colour.in' => __('Choose one of the tile colours.'),
            'tile.shape.in' => __('Choose a square or round tile.'),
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
            $prices = self::pricesOf($variant['prices'] ?? null);

            $cost = self::text($variant['cost'] ?? null);
            $packs = [];

            foreach (self::listOf($variant['packs'] ?? null) as $pack) {
                $packs[] = new PackData(
                    id: self::text($pack['id'] ?? null),
                    name: self::text($pack['name'] ?? null) ?? '',
                    factor: self::text($pack['factor'] ?? null) ?? '0',
                    sold: filter_var($pack['sold'] ?? false, FILTER_VALIDATE_BOOLEAN),
                    bought: filter_var($pack['bought'] ?? false, FILTER_VALIDATE_BOOLEAN),
                    barcodes: self::barcodes($pack['barcodes'] ?? null),
                    prices: self::pricesOf($pack['prices'] ?? null),
                    shopPrices: self::shopPricesOf($pack['shop_prices'] ?? null),
                );
            }

            $variants[] = new VariantData(
                id: self::text($variant['id'] ?? null),
                name: self::text($variant['name'] ?? null),
                sku: self::text($variant['sku'] ?? null),
                barcodes: self::barcodes($variant['barcodes'] ?? null),
                cost: $cost === null ? null : Money::of($cost, $base),
                prices: $prices,
                unit: self::unitOf($variant),
                openPrice: filter_var($variant['open_price'] ?? false, FILTER_VALIDATE_BOOLEAN),
                packs: $packs,
                shopPrices: self::shopPricesOf($variant['shop_prices'] ?? null),
                stock: array_key_exists('track_stock', $variant) || array_key_exists('low_stock_at', $variant)
                    ? new VariantStock(
                        track: filter_var($variant['track_stock'] ?? true, FILTER_VALIDATE_BOOLEAN),
                        lowStockAt: self::text($variant['low_stock_at'] ?? null),
                    )
                    : null,
            );
        }

        $tile = self::arrayOf($this->input('tile'));
        $colour = $tile['colour'] ?? null;
        $shape = $tile['shape'] ?? null;

        return new ProductData(
            name: $this->string('name')->trim()->value(),
            categoryId: $this->filled('category_id') ? $this->string('category_id')->value() : null,
            description: $this->filled('description') ? $this->string('description')->trim()->value() : null,
            taxCategory: $this->enum('tax_category', TaxCategory::class) ?? TaxCategory::Standard,
            availableForSale: $this->boolean('available_for_sale', true),
            variants: $variants,
            tileColour: is_string($colour) && $colour !== '' ? $colour : null,
            tileShape: is_string($shape) && $shape !== '' ? $shape : 'square',
            tileImage: filter_var($tile['image'] ?? false, FILTER_VALIDATE_BOOLEAN),
        );
    }

    protected function prepareForValidation(): void
    {
        $variants = [];

        foreach ($this->variantsInput() as $index => $variant) {
            $variant['barcodes'] = self::barcodes($variant['barcodes'] ?? null);

            if (is_array($variant['packs'] ?? null)) {
                foreach ($variant['packs'] as $packIndex => $pack) {
                    if (is_array($pack)) {
                        $pack['barcodes'] = self::barcodes($pack['barcodes'] ?? null);
                        $variant['packs'][$packIndex] = $pack;
                    }
                }
            }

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
        $shops = Store::query()->whereNull('archived_at')->get()->keyBy('id');
        $variants = $this->variantsInput();

        foreach ($variants as $index => $variant) {
            if (count($variants) > 1 && self::text($variant['name'] ?? null) === null) {
                $validator->errors()->add("variants.{$index}.name", __('Give each variant a name, for example Red or 1 litre.'));
            }

            $openPrice = filter_var($variant['open_price'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $prices = $variant['prices'] ?? null;
            $this->checkPrices($validator, $prices, "variants.{$index}.prices", $levels, $currencies);
            $this->checkShopPrices($validator, $variant['shop_prices'] ?? null, "variants.{$index}.shop_prices", $shops, $levels, $currencies);

            $retailPrices = $retail === null ? [] : self::arrayOf(self::arrayOf($prices)[$retail->id] ?? null);
            $retailPrice = $retailPrices[$business->base_currency] ?? null;

            if (! $openPrice && (! is_string($retailPrice) || $retailPrice === '')) {
                $validator->errors()->add("variants.{$index}.prices", __('Every variant needs a Retail price in :currency.', ['currency' => $business->base_currency]));
            }

            $packs = self::listOf($variant['packs'] ?? null);

            if ($openPrice && $packs !== []) {
                $validator->errors()->add("variants.{$index}.packs", __('An item priced at the till is sold one at a time, without packs.'));
            }

            $unit = self::unitOf($variant);
            $names = [];
            $lowStockAt = self::text($variant['low_stock_at'] ?? null);

            if ($lowStockAt !== null && ! $unit->allowsFractions() && preg_match('/^\d+$/D', $lowStockAt) !== 1) {
                $validator->errors()->add("variants.{$index}.low_stock_at", __('Items sold each are counted in whole numbers.'));
            }

            foreach ($packs as $packIndex => $pack) {
                $field = "variants.{$index}.packs.{$packIndex}";
                $name = mb_strtolower(self::text($pack['name'] ?? null) ?? '');
                $factor = $pack['factor'] ?? null;

                if ($name !== '' && in_array($name, $names, true)) {
                    $validator->errors()->add("{$field}.name", __('Another pack of this variant has this name.'));
                }

                $names[] = $name;

                if (is_string($factor) && (! $unit->accepts($factor) || BigDecimal::of($factor)->isEqualTo(1))) {
                    $validator->errors()->add("{$field}.factor", self::factorMessage());
                }

                if (! filter_var($pack['sold'] ?? false, FILTER_VALIDATE_BOOLEAN) && ! filter_var($pack['bought'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    $validator->errors()->add("{$field}.sold", __('A pack is sold, bought, or both.'));
                }

                $this->checkPrices($validator, $pack['prices'] ?? null, "{$field}.prices", $levels, $currencies);
                $this->checkShopPrices($validator, $pack['shop_prices'] ?? null, "{$field}.shop_prices", $shops, $levels, $currencies);
            }
        }
    }

    /**
     * Prices by level id, then currency: only active levels and the
     * currencies the business prices in, as amounts the currency can hold.
     *
     * @param  Collection<array-key, PriceLevel>  $levels
     * @param  list<string>  $currencies
     */
    private function checkPrices(Validator $validator, mixed $prices, string $field, Collection $levels, array $currencies): void
    {
        if (! is_array($prices)) {
            return;
        }

        foreach ($prices as $levelId => $byCurrency) {
            if (! $levels->has($levelId) || ! is_array($byCurrency)) {
                $validator->errors()->add($field, __('Choose one of your price levels.'));

                continue;
            }

            foreach ($byCurrency as $currency => $amount) {
                if ($amount === null || $amount === '') {
                    continue;
                }

                if (! is_string($currency) || ! in_array($currency, $currencies, true)) {
                    $validator->errors()->add("{$field}.{$levelId}", __('Prices are set only in the currencies you price in.'));
                } elseif (! is_string($amount) || preg_match(self::regex($currency), $amount) !== 1) {
                    $validator->errors()->add("{$field}.{$levelId}.{$currency}", __('Enter the price as an amount, for example 2.50.'));
                }
            }
        }
    }

    /**
     * LOC-01: prices by shop id, each for one of the business's active shops,
     * then checked as any price.
     *
     * @param  Collection<array-key, Store>  $shops
     * @param  Collection<array-key, PriceLevel>  $levels
     * @param  list<string>  $currencies
     */
    private function checkShopPrices(Validator $validator, mixed $shopPrices, string $field, Collection $shops, Collection $levels, array $currencies): void
    {
        foreach (self::arrayOf($shopPrices) as $shopId => $prices) {
            if (! $shops->has($shopId)) {
                $validator->errors()->add($field, __('Choose one of your shops.'));

                continue;
            }

            $this->checkPrices($validator, $prices, "{$field}.{$shopId}", $levels, $currencies);
        }
    }

    /**
     * @return array<string, array<string, array<string, Money>>>
     */
    private static function shopPricesOf(mixed $value): array
    {
        $prices = [];

        foreach (self::arrayOf($value) as $shopId => $byLevel) {
            $shop = self::pricesOf($byLevel);

            if ($shop !== []) {
                $prices[(string) $shopId] = $shop;
            }
        }

        return $prices;
    }

    /**
     * @return array<string, array<string, Money>>
     */
    private static function pricesOf(mixed $value): array
    {
        $prices = [];

        foreach (self::arrayOf($value) as $levelId => $byCurrency) {
            foreach (self::arrayOf($byCurrency) as $currency => $amount) {
                if (is_string($amount) && $amount !== '' && is_string($currency)) {
                    $prices[(string) $levelId][$currency] = Money::of($amount, $currency);
                }
            }
        }

        return $prices;
    }

    /**
     * @param  array<array-key, mixed>  $variant
     */
    private static function unitOf(array $variant): Unit
    {
        $unit = $variant['unit'] ?? null;

        return (is_string($unit) ? Unit::tryFrom($unit) : null) ?? Unit::Each;
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private static function listOf(mixed $value): array
    {
        $items = [];

        foreach (self::arrayOf($value) as $item) {
            if (is_array($item)) {
                $items[] = $item;
            }
        }

        return $items;
    }

    private static function factorMessage(): string
    {
        return __('Enter how many units are in the pack, other than 1: a whole number for items sold each, up to 3 decimals by weight or volume.');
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

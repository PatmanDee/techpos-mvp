<?php

namespace App\Http\Requests\Business;

use App\Domain\Catalogue\Data\BulkEdit;
use App\Domain\Catalogue\Data\BulkPriceChange;
use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\PricedCurrencies;
use App\Domain\Catalogue\ProductSearch;
use App\Domain\Money\PriceAdjustment;
use App\Domain\Money\PriceStep;
use App\Domain\Money\RoundingDirection;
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
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * PRD-14, LOC-01, ADR 0021: a bulk edit of products. The products are the
 * ids chosen on the list, or every active product matching the list's
 * filters (`all`), up to 5,000 variants. Amounts are decimal strings in
 * the chosen currency, never floats; a percentage has up to 2 decimals.
 */
class BulkEditRequest extends FormRequest
{
    /** At most this many variants are changed at once. */
    public const int MAX_VARIANTS = 5000;

    /** @var list<string> */
    private array $productIds = [];

    public function authorize(): bool
    {
        return Gate::allows('update', Product::class);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $adjusting = fn (): bool => $this->boolean('price_change') && in_array($this->input('mode'), ['percent', 'amount'], true);

        return [
            'product_ids' => ['nullable', 'array', 'max:'.self::MAX_VARIANTS],
            'product_ids.*' => ['uuid'],
            'all' => ['boolean'],
            'q' => ['nullable', 'string', 'max:255'],
            'filter_category_id' => ['nullable', 'string'],
            'category_change' => ['boolean'],
            'category_id' => ['nullable', 'uuid', function (string $attribute, mixed $value, Closure $fail): void {
                if ($this->boolean('category_change') && (! is_string($value) || ! Category::query()->whereKey($value)->whereNull('archived_at')->exists())) {
                    $fail(__('Choose one of your categories.'));
                }
            }],
            'price_change' => ['boolean'],
            'level_id' => [Rule::requiredIf(fn (): bool => $this->boolean('price_change')), 'nullable', 'uuid', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! PriceLevel::query()->whereKey($value)->whereNull('archived_at')->exists()) {
                    $fail(__('Choose one of your price levels.'));
                }
            }],
            'currency' => [Rule::requiredIf(fn (): bool => $this->boolean('price_change')), 'nullable', Rule::in(PricedCurrencies::of(SetTenantContext::requireMembership($this)->business))],
            'shop_id' => ['nullable', 'uuid', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! Store::query()->whereKey($value)->whereNull('archived_at')->exists()) {
                    $fail(__('Choose one of your shops.'));
                }
            }],
            'mode' => [Rule::requiredIf(fn (): bool => $this->boolean('price_change')), 'nullable', Rule::in(['percent', 'amount', 'exact'])],
            'direction' => [Rule::requiredIf($adjusting), 'nullable', Rule::in(['raise', 'lower'])],
            'value' => [Rule::requiredIf(fn (): bool => $this->boolean('price_change')), 'nullable', 'string'],
            'step' => [Rule::requiredIf($adjusting), 'nullable', 'string'],
            'rounding' => [Rule::requiredIf($adjusting), 'nullable', Rule::enum(RoundingDirection::class)],
            'packs' => ['boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'currency.in' => __('Prices are set only in the currencies you price in.'),
            'product_ids.max' => self::tooMany(),
        ];
    }

    /**
     * @return array<int, Closure(Validator): void>
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->check($validator)];
    }

    public function seesCosts(): bool
    {
        $user = $this->user();

        return $user instanceof User && CataloguePolicy::seesCosts($user);
    }

    public function toData(): BulkEdit
    {
        $price = null;

        if ($this->boolean('price_change')) {
            $currency = $this->string('currency')->value();
            $mode = $this->string('mode')->value();
            $value = $this->string('value')->trim()->value();
            $lower = $this->input('direction') === 'lower';
            $adjustment = match ($mode) {
                'percent' => PriceAdjustment::percent($lower ? BigDecimal::of($value)->negated() : $value),
                'amount' => PriceAdjustment::amount($lower ? Money::of($value, $currency)->negated() : Money::of($value, $currency)),
                default => null,
            };

            $price = new BulkPriceChange(
                levelId: $this->string('level_id')->value(),
                currency: $currency,
                shopId: $this->filled('shop_id') ? $this->string('shop_id')->value() : null,
                mode: $mode,
                direction: $adjustment === null ? null : ($lower ? 'lower' : 'raise'),
                value: $value,
                adjustment: $adjustment,
                exact: $mode === 'exact' ? Money::of($value, $currency) : null,
                step: $adjustment === null ? null : new PriceStep(
                    Money::of($this->string('step')->trim()->value(), $currency),
                    $this->enum('rounding', RoundingDirection::class) ?? RoundingDirection::Nearest,
                ),
                packs: $adjustment !== null && $this->boolean('packs'),
            );
        }

        return new BulkEdit(
            productIds: $this->productIds,
            changeCategory: $this->boolean('category_change'),
            categoryId: $this->boolean('category_change') && $this->filled('category_id') ? $this->string('category_id')->value() : null,
            price: $price,
        );
    }

    private function check(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        if (! $this->boolean('category_change') && ! $this->boolean('price_change')) {
            $validator->errors()->add('price_change', __('Choose what to change: the category, a price, or both.'));

            return;
        }

        $this->checkProducts($validator);

        if ($this->boolean('price_change')) {
            $this->checkAmounts($validator);
        }
    }

    private function checkProducts(Validator $validator): void
    {
        if ($this->boolean('all')) {
            $category = $this->input('filter_category_id');
            $ids = ProductSearch::query($this->string('q')->value(), is_string($category) ? $category : null, false)->pluck('id')->all();
        } else {
            $wanted = array_values(array_unique(array_filter((array) $this->input('product_ids', []), 'is_string')));
            $ids = Product::query()->whereIn('id', $wanted)->whereNull('archived_at')->pluck('id')->all();

            if (count($ids) !== count($wanted)) {
                $validator->errors()->add('product_ids', __('Some of these products are archived or no longer exist. Go back to the list and choose again.'));

                return;
            }
        }

        $this->productIds = array_values(array_filter($ids, 'is_string'));

        if ($this->productIds === []) {
            $validator->errors()->add('product_ids', __('Choose at least one product.'));
        } elseif (ProductVariant::query()->whereIn('product_id', $this->productIds)->whereNull('archived_at')->count() > self::MAX_VARIANTS) {
            $validator->errors()->add('product_ids', self::tooMany());
        }
    }

    private function checkAmounts(Validator $validator): void
    {
        $currency = $this->string('currency')->value();
        $value = $this->string('value')->trim()->value();
        $mode = $this->input('mode');

        if ($mode === 'percent') {
            if (preg_match('/^\d{1,3}(\.\d{1,2})?$/D', $value) !== 1 || BigDecimal::of($value)->isZero()) {
                $validator->errors()->add('value', __('Enter a percentage above 0, for example 5 or 2.5.'));
            } elseif ($this->input('direction') === 'lower' && BigDecimal::of($value)->isGreaterThanOrEqualTo(100)) {
                $validator->errors()->add('value', __('A price can be lowered by less than 100%.'));
            }
        } elseif (preg_match(self::regex($currency), $value) !== 1 || ($mode === 'amount' && BigDecimal::of($value)->isZero())) {
            $validator->errors()->add('value', __('Enter the amount in :currency, for example 0.50.', ['currency' => $currency]));
        }

        if ($mode !== 'exact') {
            $step = $this->string('step')->trim()->value();

            if (preg_match(self::regex($currency), $step) !== 1 || BigDecimal::of($step)->isZero()) {
                $validator->errors()->add('step', __('Choose what to round the new prices to.'));
            }
        }
    }

    private static function tooMany(): string
    {
        return __('A bulk edit changes up to :count items at a time. Narrow the list with a search or category.', ['count' => number_format(self::MAX_VARIANTS)]);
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

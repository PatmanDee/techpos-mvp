<?php

use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Identity\SystemRole;
use App\Domain\Money\PricingMode;
use App\Domain\Money\RoundingDirection;
use App\Domain\Tenancy\Models\BusinessCurrency;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
| CUR-04, CUR-05, ADR 0018: the pricing mode (typed prices in each currency,
| or worked out from the main currency at the shop rate) and the step each
| currency's worked-out prices are rounded to. In both modes a typed price
| is used as typed. Prices worked out are shown on the product form at the
| business's current rate.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    [$this->retail, $this->wholesale] = inBusiness($this->business, fn () => [
        PriceLevel::query()->where('key', 'retail')->sole(),
        PriceLevel::query()->where('key', 'wholesale')->sole(),
    ]);
    $this->actingAs($this->owner);
});

function pricingCurrency(string $code): BusinessCurrency
{
    return inBusiness(test()->business, fn () => BusinessCurrency::query()->where('currency', $code)->sole());
}

function productWithPrices(array $prices): string
{
    test()->post(route('business.products.store'), [
        'name' => 'Cooking oil 2L',
        'category_id' => null,
        'description' => '',
        'tax_category' => 'standard',
        'available_for_sale' => true,
        'variants' => [['name' => '', 'sku' => '', 'barcodes' => [], 'cost' => '', 'prices' => $prices]],
    ])->assertSessionHasNoErrors();

    return inBusiness(test()->business, fn () => Product::query()->sole()->id);
}

function derivedPricing(): void
{
    test()->put(route('business.pricing.update'), ['mode' => 'derived'])->assertSessionHasNoErrors();
}

describe('the pricing mode', function () {
    it('starts with typed prices and is shown on the currencies page', function () {
        $this->get(route('business.currencies.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('pricingMode', 'fixed')
                ->where('currencies.1.price_step', null)
                ->where('currencies.1.price_rounding', 'nearest'));
    });

    it('switches to prices worked out from the main currency, audited', function () {
        $this->put(route('business.pricing.update'), ['mode' => 'derived'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('business.currencies.index'));

        expect(inBusiness($this->business, fn () => $this->business->fresh()?->pricing_mode))->toBe(PricingMode::Derived)
            ->and(audited($this->business, 'business.pricing_mode_changed'))
            ->before->toEqual(['mode' => 'fixed'])
            ->after->toEqual(['mode' => 'derived']);
    });

    it('refuses an unknown mode', function () {
        $this->put(route('business.pricing.update'), ['mode' => 'floating'])->assertSessionHasErrors('mode');
    });

    it('is changed only by people who manage settings', function () {
        $manager = User::factory()->create();
        addMember($this->business, $manager, SystemRole::Manager);

        $this->actingAs($manager)->put(route('business.pricing.update'), ['mode' => 'derived'])->assertForbidden();
    });
});

describe('the price step (CUR-05)', function () {
    it('sets the step and direction for a currency, audited', function () {
        $this->put(route('business.currencies.update', 'ZWG'), [
            'enabled' => true, 'priced_in' => true, 'smallest_cash' => '1.00', 'price_step' => '0.50', 'price_rounding' => 'up',
        ])->assertSessionHasNoErrors();

        expect(pricingCurrency('ZWG'))
            ->price_step_minor->toBe(50)
            ->price_rounding->toBe(RoundingDirection::Up)
            ->and(audited($this->business, 'currency.updated')->after)
            ->toMatchArray(['price_step_minor' => 50, 'price_rounding' => 'up']);
    });

    it('keeps the step when it is not sent', function () {
        $this->put(route('business.currencies.update', 'ZWG'), [
            'enabled' => true, 'priced_in' => true, 'smallest_cash' => '1.00', 'price_step' => '0.50', 'price_rounding' => 'nearest',
        ]);
        $this->put(route('business.currencies.update', 'ZWG'), ['enabled' => true, 'priced_in' => true, 'smallest_cash' => '0.50'])
            ->assertSessionHasNoErrors();

        expect(pricingCurrency('ZWG')->price_step_minor)->toBe(50);
    });

    it('refuses a step the currency cannot hold or an unknown direction', function (array $input, string $field) {
        $this->put(route('business.currencies.update', 'ZWG'), [
            'enabled' => true, 'priced_in' => true, 'smallest_cash' => '1.00', ...$input,
        ])->assertSessionHasErrors($field);
    })->with([
        'zero' => [['price_step' => '0'], 'price_step'],
        'three decimals' => [['price_step' => '0.005'], 'price_step'],
        'not a number' => [['price_step' => 'half'], 'price_step'],
        'direction' => [['price_step' => '0.50', 'price_rounding' => 'sideways'], 'price_rounding'],
    ]);

    it('has no step for the main currency, whose prices are always typed', function () {
        $this->put(route('business.currencies.update', 'USD'), [
            'enabled' => true, 'priced_in' => true, 'smallest_cash' => '1.00', 'price_step' => '0.05',
        ])->assertSessionHasErrors('price_step');
    });
});

describe('the product form', function () {
    beforeEach(function () {
        $this->post(route('business.exchange-rates.store'), [
            'currency' => 'ZWG', 'rate' => '26.75', 'store_id' => null, 'effective_at' => null, 'confirmed' => false,
        ])->assertSessionHasNoErrors();
        $this->put(route('business.currencies.update', 'ZWG'), [
            'enabled' => true, 'priced_in' => true, 'smallest_cash' => '1.00', 'price_step' => '0.50', 'price_rounding' => 'nearest',
        ])->assertSessionHasNoErrors();
    });

    it('takes optional own prices in the other currencies when prices are worked out', function () {
        derivedPricing();

        $this->get(route('business.products.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('currencies', ['USD', 'ZWG'])
                ->where('pricingMode', 'derived'));

        $id = productWithPrices([$this->retail->id => ['USD' => '1.99', 'ZWG' => '55.00']]);

        $this->get(route('business.products.edit', $id))
            ->assertInertia(fn (Assert $page) => $page->where('product.variants.0.prices.'.$this->retail->id, ['USD' => '1.99', 'ZWG' => '55.00']));
    });

    it('shows each price worked out at today\'s rate where none is typed', function () {
        derivedPricing();
        $id = productWithPrices([
            $this->retail->id => ['USD' => '1.99'],
            $this->wholesale->id => ['USD' => '1.50'],
        ]);

        // 1.99 x 26.75 = 53.2325, to the nearest 0.50 = 53.00; 1.50 x 26.75 = 40.125 -> 40.00.
        $this->get(route('business.products.edit', $id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('product.variants.0.derived', [
                    $this->retail->id => ['ZWG' => '53.00'],
                    $this->wholesale->id => ['ZWG' => '40.00'],
                ])
                ->where('missingRates', []));
    });

    it('works out nothing with typed prices only', function () {
        $id = productWithPrices([$this->retail->id => ['USD' => '1.99']]);

        $this->get(route('business.products.edit', $id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('pricingMode', 'fixed')
                ->where('product.variants.0.derived', []));
    });

    it('names the currencies that have no rate yet', function () {
        derivedPricing();
        $this->put(route('business.currencies.update', 'ZAR'), ['enabled' => true, 'priced_in' => true, 'smallest_cash' => '1.00'])
            ->assertSessionHasNoErrors();

        $this->get(route('business.products.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('currencies', ['USD', 'ZWG', 'ZAR'])
                ->where('missingRates', ['ZAR']));
    });
});

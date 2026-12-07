<?php

use App\Domain\Catalogue\Models\PriceChange;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\VariantBarcode;
use App\Domain\Catalogue\Models\VariantPack;
use App\Domain\Catalogue\Models\VariantPrice;
use App\Domain\Catalogue\Unit;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
| PRD-03, PRD-04, PRD-06, PRD-15, ADR 0020: what a variant is sold in.
| - A base unit from a fixed list: each (whole numbers at the till) or a
|   measure (kg, g, litre, ml, metre: up to 3 decimals). Stock, cost and the
|   main price are per base unit.
| - Packs: a name and a factor ("Case", 24), sold, bought or both, with
|   their own barcodes and optional prices. A pack without a price sells at
|   the single price times the factor.
| - Open price: the cashier types the price at the till; no stored price is
|   needed, and such a variant has no packs.
| - A tile per product for the till: a colour from a palette and a shape,
|   or its first image.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Wholesalers', 'MBR1', $this->owner);
    [$this->retail, $this->wholesale] = inBusiness($this->business, fn () => [
        PriceLevel::query()->where('key', 'retail')->sole(),
        PriceLevel::query()->where('key', 'wholesale')->sole(),
    ]);
    $this->actingAs($this->owner);
});

/**
 * Coke 300 ml, USD 0.50 a bottle, sold in cases of 24.
 */
function packForm(array $variant = [], array $product = []): array
{
    return [
        'name' => 'Coke 300ml',
        'category_id' => null,
        'description' => '',
        'tax_category' => 'standard',
        'available_for_sale' => true,
        'tile' => ['colour' => null, 'shape' => 'square', 'image' => false],
        ...$product,
        'variants' => [[
            'name' => '',
            'sku' => '',
            'barcodes' => ['5449000000996'],
            'cost' => '0.40',
            'unit' => 'each',
            'open_price' => false,
            'prices' => [test()->retail->id => ['USD' => '0.50']],
            'packs' => [[
                'name' => 'Case',
                'factor' => '24',
                'sold' => true,
                'bought' => true,
                'barcodes' => ['5449000000439'],
                'prices' => [test()->retail->id => ['USD' => '10.00']],
            ]],
            ...$variant,
        ]],
    ];
}

function savePack(array $variant = [], array $product = []): TestResponse
{
    return test()->post(route('business.products.store'), packForm($variant, $product));
}

function packProduct(): Product
{
    return inBusiness(test()->business, fn () => Product::query()->with(['variants.packs', 'variants.prices', 'variants.barcodes'])->sole());
}

describe('base units (PRD-04)', function () {
    it('sells by the piece unless told otherwise', function () {
        savePack(['packs' => [], 'unit' => null])->assertSessionHasNoErrors();

        expect(packProduct()->variants->sole()->unit)->toBe(Unit::Each);
    });

    it('sells by weight or volume, priced per unit', function (string $unit) {
        savePack(['unit' => $unit, 'packs' => []])->assertSessionHasNoErrors();

        expect(packProduct()->variants->sole()->unit->value)->toBe($unit)
            ->and(Unit::from($unit)->allowsFractions())->toBeTrue();
    })->with(['kg', 'g', 'l', 'ml', 'm']);

    it('takes whole numbers only for items sold each', function () {
        expect(Unit::Each->allowsFractions())->toBeFalse()
            ->and(Unit::Each->accepts('2'))->toBeTrue()
            ->and(Unit::Each->accepts('1.5'))->toBeFalse()
            ->and(Unit::Kilogram->accepts('1.255'))->toBeTrue()
            ->and(Unit::Kilogram->accepts('1.2555'))->toBeFalse()
            ->and(Unit::Kilogram->accepts('0'))->toBeFalse();
    });

    it('refuses a unit not on the list', function () {
        savePack(['unit' => 'bunch'])->assertSessionHasErrors('variants.0.unit');
    });

    it('shows the unit on the list and the form', function () {
        savePack(['unit' => 'kg', 'packs' => []]);

        $this->get(route('business.products.index'))
            ->assertInertia(fn (Assert $page) => $page->where('products.0.unit', 'kg'));
        $this->get(route('business.products.edit', packProduct()))
            ->assertInertia(fn (Assert $page) => $page
                ->where('product.variants.0.unit', 'kg')
                ->where('units', fn ($units) => collect($units)->pluck('value')->all() === ['each', 'kg', 'g', 'l', 'ml', 'm']));
    });
});

describe('packs (PRD-03)', function () {
    it('stores a pack with its factor, barcode and price, and keeps the history', function () {
        savePack()->assertSessionHasNoErrors();

        $variant = packProduct()->variants->sole();
        $pack = $variant->packs->sole();

        expect($pack)
            ->name->toBe('Case')
            ->factor->toBe('24.000')
            ->sold->toBeTrue()
            ->bought->toBeTrue()
            ->and(inBusiness($this->business, fn () => VariantBarcode::query()->orderBy('barcode')->get()->map(fn ($b) => [$b->barcode, $b->pack_id])->all()))
            ->toBe([['5449000000439', $pack->id], ['5449000000996', null]])
            ->and(inBusiness($this->business, fn () => VariantPrice::query()->whereNotNull('pack_id')->sole()))
            ->pack_id->toBe($pack->id)->price_minor->toBe(1000)
            ->and(inBusiness($this->business, fn () => PriceChange::query()->whereNotNull('pack_id')->sole()))
            ->pack_id->toBe($pack->id)->new_minor->toBe(1000)
            ->and(audited($this->business, 'product.created')->after)->toMatchArray(['variants' => 1, 'packs' => 1]);
    });

    it('takes a measured pack: a 2.5 kg bag of a product sold per kg', function () {
        savePack(['unit' => 'kg', 'packs' => [['name' => 'Bag 2.5kg', 'factor' => '2.5', 'sold' => true, 'bought' => false, 'barcodes' => [], 'prices' => []]]])
            ->assertSessionHasNoErrors();

        expect(packProduct()->variants->sole()->packs->sole()->factor)->toBe('2.500');
    });

    it('checks each pack', function (array $pack, string $field, array $variant = []) {
        // Datasets are built before the business exists: RETAIL stands for its Retail level id.
        if (isset($pack['prices']['RETAIL'])) {
            $pack['prices'] = [$this->retail->id => $pack['prices']['RETAIL']];
        }
        $field = str_replace('RETAIL', $this->retail->id, $field);

        savePack(['packs' => [[
            'name' => 'Case', 'factor' => '24', 'sold' => true, 'bought' => true, 'barcodes' => [], 'prices' => [],
            ...$pack,
        ]], ...$variant])->assertSessionHasErrors($field);
    })->with([
        'no name' => [['name' => ''], 'variants.0.packs.0.name'],
        'a factor of 1' => [['factor' => '1'], 'variants.0.packs.0.factor'],
        'a factor of 0' => [['factor' => '0'], 'variants.0.packs.0.factor'],
        'a negative factor' => [['factor' => '-6'], 'variants.0.packs.0.factor'],
        'a float' => [['factor' => 24], 'variants.0.packs.0.factor'],
        'part of a piece' => [['factor' => '1.5'], 'variants.0.packs.0.factor'],
        'four decimals by weight' => [['factor' => '2.5555'], 'variants.0.packs.0.factor', ['unit' => 'kg']],
        'neither sold nor bought' => [['sold' => false, 'bought' => false], 'variants.0.packs.0.sold'],
        'a price in a currency not priced in' => [['prices' => ['RETAIL' => ['ZAR' => '1']]], 'variants.0.packs.0.prices.RETAIL'],
        'a bad price' => [['prices' => ['RETAIL' => ['USD' => '1.234']]], 'variants.0.packs.0.prices.RETAIL.USD'],
    ]);

    it('refuses two packs of a variant with the same name', function () {
        $case = ['name' => 'Case', 'factor' => '24', 'sold' => true, 'bought' => true, 'barcodes' => [], 'prices' => []];

        savePack(['packs' => [$case, [...$case, 'name' => 'case', 'factor' => '12']]])->assertSessionHasErrors('variants.0.packs.1.name');
    });

    it('refuses a pack barcode used by the single or another product', function () {
        savePack(['packs' => [['name' => 'Case', 'factor' => '24', 'sold' => true, 'bought' => true, 'barcodes' => ['5449000000996'], 'prices' => []]]])
            ->assertSessionHasErrors('variants.0.packs.0.barcodes.0');

        savePack();
        $this->post(route('business.products.store'), packForm(
            ['barcodes' => [], 'packs' => [['name' => 'Tray', 'factor' => '6', 'sold' => true, 'bought' => false, 'barcodes' => ['5449000000439'], 'prices' => []]]],
            ['name' => 'Fanta 300ml'],
        ))->assertSessionHasErrors('variants.0.packs.0.barcodes.0');
    });

    it('allows up to ten packs a variant', function () {
        $packs = array_map(fn (int $i) => ['name' => "Pack {$i}", 'factor' => (string) ($i + 2), 'sold' => true, 'bought' => false, 'barcodes' => [], 'prices' => []], range(1, 11));

        savePack(['packs' => $packs])->assertSessionHasErrors('variants.0.packs');
    });

    describe('changing packs', function () {
        beforeEach(function () {
            savePack();
            $this->product = packProduct();
            $this->variant = $this->product->variants->sole();
            $this->pack = $this->variant->packs->sole();
        });

        function editPacks(array $packs, array $variant = []): TestResponse
        {
            return test()->put(route('business.products.update', test()->product), packForm([
                'id' => test()->variant->id,
                'sku' => test()->variant->sku,
                'packs' => $packs,
                ...$variant,
            ]));
        }

        it('changes a pack in place and keeps the price history', function () {
            editPacks([['id' => $this->pack->id, 'name' => 'Case of 24', 'factor' => '24', 'sold' => true, 'bought' => true, 'barcodes' => ['5449000000439'], 'prices' => [$this->retail->id => ['USD' => '9.50']]]])
                ->assertSessionHasNoErrors();

            $pack = packProduct()->variants->sole()->packs->sole();

            expect($pack->id)->toBe($this->pack->id)
                ->and($pack->name)->toBe('Case of 24')
                ->and(inBusiness($this->business, fn () => PriceChange::query()->where('pack_id', $pack->id)->whereNotNull('old_minor')->sole()))
                ->old_minor->toBe(1000)->new_minor->toBe(950)
                ->and(audited($this->business, 'product.updated')->after)->toMatchArray(['price_changes' => 1, 'packs_changed' => 1]);
        });

        it('archives a pack left out and frees its barcode for the single', function () {
            editPacks([], ['barcodes' => ['5449000000996', '5449000000439']])->assertSessionHasNoErrors();

            expect(inBusiness($this->business, fn () => VariantPack::query()->sole()->archived_at))->not->toBeNull()
                ->and(packProduct()->variants->sole()->packs)->toHaveCount(0)
                ->and(inBusiness($this->business, fn () => VariantBarcode::query()->where('barcode', '5449000000439')->sole()->pack_id))->toBeNull()
                ->and(audited($this->business, 'product.updated')->after)->toMatchArray(['packs_archived' => 1]);
        });

        it('refuses a pack id from another variant', function () {
            editPacks([['id' => '019b0000-0000-7000-8000-000000000000', 'name' => 'Case', 'factor' => '24', 'sold' => true, 'bought' => true, 'barcodes' => [], 'prices' => []]])
                ->assertSessionHasErrors('variants.0.packs.0.id');
        });

        it('shows the pack with its own and worked-out prices, and its margin', function () {
            editPacks([['id' => $this->pack->id, 'name' => 'Case', 'factor' => '24', 'sold' => true, 'bought' => true, 'barcodes' => [], 'prices' => []]]);

            $this->get(route('business.products.edit', $this->product))
                ->assertInertia(fn (Assert $page) => $page
                    ->where('product.variants.0.packs.0.id', $this->pack->id)
                    ->where('product.variants.0.packs.0.factor', '24')
                    ->where('product.variants.0.packs.0.prices', [])
                    ->where("product.variants.0.packs.0.worked_out.{$this->retail->id}.USD", '12.00')
                    ->where('product.variants.0.packs.0.margin.below_cost', false));
        });

        it('warns when a pack sells below the cost of its singles', function () {
            // 24 x USD 0.40 = USD 9.60 of cost in a case sold for USD 9.00.
            editPacks([['id' => $this->pack->id, 'name' => 'Case', 'factor' => '24', 'sold' => true, 'bought' => true, 'barcodes' => [], 'prices' => [$this->retail->id => ['USD' => '9.00']]]]);

            $this->get(route('business.products.edit', $this->product))
                ->assertInertia(fn (Assert $page) => $page->where('product.variants.0.packs.0.margin.below_cost', true));
            $this->get(route('business.products.index'))
                ->assertInertia(fn (Assert $page) => $page->where('products.0.below_cost', true)->where('products.0.packs', 1));
        });
    });
});

describe('open price (PRD-06)', function () {
    it('needs no stored price when the cashier types it at the till', function () {
        savePack(['open_price' => true, 'packs' => [], 'prices' => []])->assertSessionHasNoErrors();

        expect(packProduct()->variants->sole()->open_price)->toBeTrue();
    });

    it('keeps a typed price as a suggestion', function () {
        savePack(['open_price' => true, 'packs' => []])->assertSessionHasNoErrors();

        expect(packProduct()->variants->sole()->prices)->toHaveCount(1);
    });

    it('has no packs', function () {
        savePack(['open_price' => true])->assertSessionHasErrors('variants.0.packs');
    });

    it('still needs a Retail price for a fixed-price item', function () {
        savePack(['open_price' => false, 'packs' => [], 'prices' => []])->assertSessionHasErrors('variants.0.prices');
    });
});

describe('tiles (PRD-15)', function () {
    it('stores a colour and a shape for the till', function () {
        savePack(product: ['tile' => ['colour' => 'teal', 'shape' => 'round', 'image' => false]])->assertSessionHasNoErrors();

        expect(packProduct())->tile_colour->toBe('teal')->tile_shape->toBe('round')->tile_image->toBeFalse();

        $this->get(route('business.products.edit', packProduct()))
            ->assertInertia(fn (Assert $page) => $page
                ->where('product.tile', ['colour' => 'teal', 'shape' => 'round', 'image' => false])
                ->has('tileColours', 12));
    });

    it('defaults to a plain square tile', function () {
        savePack(product: ['tile' => null])->assertSessionHasNoErrors();

        expect(packProduct())->tile_colour->toBeNull()->tile_shape->toBe('square')->tile_image->toBeFalse();
    });

    it('refuses a colour or shape not on the list', function (array $tile, string $field) {
        savePack(product: ['tile' => ['colour' => 'teal', 'shape' => 'square', 'image' => false, ...$tile]])->assertSessionHasErrors($field);
    })->with([
        [['colour' => '#ff0000'], 'tile.colour'],
        [['shape' => 'hexagon'], 'tile.shape'],
    ]);

    it('uses an image only when the product has one', function () {
        savePack(product: ['tile' => ['colour' => null, 'shape' => 'square', 'image' => true]])->assertSessionHasErrors('tile.image');
    });
});

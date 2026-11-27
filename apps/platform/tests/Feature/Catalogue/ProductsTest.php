<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\PriceChange;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantBarcode;
use App\Domain\Catalogue\Models\VariantPrice;
use App\Domain\Identity\Actions\ManageRoles;
use App\Domain\Identity\Data\RoleDefinition;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Identity\SystemRole;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
| PRD-01, PRD-02, PRD-09, PRD-10, CUR-04, TAX-01, ADR 0017: products with one
| or more variants, each with a SKU, barcodes, a cost price in the base
| currency and prices per price level and currency. Every price and cost
| change is kept in the price history and the audit log. Cost prices are
| shown only to people who may view them, with the margin and a warning
| when a price is below cost.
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

/**
 * A product form with one variant priced USD 2.31 retail.
 */
function productForm(array $overrides = [], array $variant = []): array
{
    return array_merge([
        'name' => 'Cement 50kg',
        'category_id' => null,
        'description' => '',
        'tax_category' => 'standard',
        'available_for_sale' => true,
        'variants' => [array_merge([
            'name' => '',
            'sku' => '',
            'barcodes' => ['6001234567899'],
            'cost' => '1.50',
            'prices' => [test()->retail->id => ['USD' => '2.31', 'ZWG' => '90.00']],
        ], $variant)],
    ], $overrides);
}

function onlyProduct(): Product
{
    return inBusiness(test()->business, fn () => Product::query()->with(['variants.prices', 'variants.barcodes'])->sole());
}

describe('adding a product', function () {
    it('stores the product, its variant, barcode, cost and prices in minor units', function () {
        $this->post(route('business.products.store'), productForm(variant: [
            'prices' => [
                $this->retail->id => ['USD' => '2.31', 'ZWG' => '90.00'],
                $this->wholesale->id => ['USD' => '2.00', 'ZWG' => ''],
            ],
        ]))->assertSessionHasNoErrors()->assertRedirect(route('business.products.index'));

        $product = onlyProduct();
        $variant = $product->variants->sole();

        expect($product)
            ->name->toBe('Cement 50kg')
            ->tax_category->value->toBe('standard')
            ->available_for_sale->toBeTrue()
            ->and($variant)
            ->sku->toBe('SKU-00001')
            ->cost_minor->toBe(150)
            ->and($variant->barcodes->pluck('barcode')->all())->toBe(['6001234567899'])
            ->and($variant->prices->map(fn (VariantPrice $p) => [$p->price_level_id, $p->currency, $p->price_minor])->sortBy(fn ($r) => $r[0].$r[1])->values()->all())
            ->toEqual(collect([
                [$this->retail->id, 'USD', 231],
                [$this->retail->id, 'ZWG', 9000],
                [$this->wholesale->id, 'USD', 200],
            ])->sortBy(fn ($r) => $r[0].$r[1])->values()->all());
    });

    it('records the first prices and cost in the price history, and audits the product', function () {
        $this->post(route('business.products.store'), productForm());

        inBusiness($this->business, function () {
            $changes = PriceChange::query()->orderBy('kind')->orderBy('currency')->get();

            expect($changes)->toHaveCount(3)
                ->and($changes->map(fn (PriceChange $c) => [$c->kind, $c->currency, $c->old_minor, $c->new_minor, $c->changed_by_user_id])->all())->toBe([
                    ['cost', 'USD', null, 150, $this->owner->id],
                    ['price', 'USD', null, 231, $this->owner->id],
                    ['price', 'ZWG', null, 9000, $this->owner->id],
                ]);
        });

        expect(audited($this->business, 'product.created')->after)->toMatchArray(['name' => 'Cement 50kg', 'variants' => 1]);
    });

    it('numbers automatic SKUs and keeps a typed one', function () {
        $this->post(route('business.products.store'), productForm());
        $this->post(route('business.products.store'), productForm(['name' => 'Sand'], ['barcodes' => [], 'sku' => 'sand-1t']));
        $this->post(route('business.products.store'), productForm(['name' => 'Bricks'], ['barcodes' => []]));

        expect(inBusiness($this->business, fn () => ProductVariant::query()->orderBy('sku')->pluck('sku')->all()))
            ->toEqualCanonicalizing(['SKU-00001', 'SKU-00002', 'sand-1t']);
    });

    it('needs names for the variants of a product that has several', function () {
        $this->post(route('business.products.store'), productForm(['variants' => [
            ['name' => 'Red', 'sku' => '', 'barcodes' => [], 'cost' => '', 'prices' => [$this->retail->id => ['USD' => '1.00']]],
            ['name' => '', 'sku' => '', 'barcodes' => [], 'cost' => '', 'prices' => [$this->retail->id => ['USD' => '1.00']]],
        ]]))->assertSessionHasErrors('variants.1.name');

        $this->post(route('business.products.store'), productForm(['name' => 'Paint 1L', 'variants' => [
            ['name' => 'Red', 'sku' => '', 'barcodes' => [], 'cost' => '', 'prices' => [$this->retail->id => ['USD' => '5.00']]],
            ['name' => 'Blue', 'sku' => '', 'barcodes' => [], 'cost' => '', 'prices' => [$this->retail->id => ['USD' => '5.50']]],
        ]]))->assertSessionHasNoErrors();

        expect(inBusiness($this->business, fn () => ProductVariant::query()->orderBy('position')->pluck('name')->all()))->toBe(['Red', 'Blue']);
    });

    it('checks the product', function (array $form, string $field) {
        $this->post(route('business.products.store'), $form)->assertSessionHasErrors($field);
    })->with([
        'no name' => [fn () => productForm(['name' => '']), 'name'],
        'no retail price in the main currency' => [fn () => productForm(variant: ['prices' => [test()->retail->id => ['USD' => '', 'ZWG' => '90']]]), 'variants.0.prices'],
        'three decimals' => [fn () => productForm(variant: ['prices' => [test()->retail->id => ['USD' => '2.315']]]), fn () => 'variants.0.prices.'.test()->retail->id.'.USD'],
        'a negative price' => [fn () => productForm(variant: ['prices' => [test()->retail->id => ['USD' => '-2']]]), fn () => 'variants.0.prices.'.test()->retail->id.'.USD'],
        'a negative cost' => [fn () => productForm(variant: ['cost' => '-1']), 'variants.0.cost'],
        'a currency the business does not price in' => [fn () => productForm(variant: ['prices' => [test()->retail->id => ['USD' => '2.31', 'ZAR' => '40']]]), fn () => 'variants.0.prices.'.test()->retail->id],
        'an unknown price level' => [fn () => productForm(variant: ['prices' => [test()->retail->id => ['USD' => '2.31'], '019b0000-0000-7000-8000-000000000000' => ['USD' => '1']]]), 'variants.0.prices'],
        'a barcode with a wrong check digit' => [fn () => productForm(variant: ['barcodes' => ['6001234567890']]), 'variants.0.barcodes.0'],
        'a barcode with spaces' => [fn () => productForm(variant: ['barcodes' => ['600 123']]), 'variants.0.barcodes.0'],
        'the same barcode twice' => [fn () => productForm(variant: ['barcodes' => ['6001234567899', '6001234567899']]), 'variants.0.barcodes.1'],
        'an unknown tax category' => [fn () => productForm(['tax_category' => 'luxury']), 'tax_category'],
    ]);

    it('refuses a SKU or barcode another product of the business already uses', function () {
        $this->post(route('business.products.store'), productForm(variant: ['sku' => 'CEM-50']));

        $this->post(route('business.products.store'), productForm(['name' => 'Other'], ['sku' => 'cem-50', 'barcodes' => []]))
            ->assertSessionHasErrors('variants.0.sku');
        $this->post(route('business.products.store'), productForm(['name' => 'Other'], ['sku' => '']))
            ->assertSessionHasErrors('variants.0.barcodes.0');
    });

    it('lets another business use the same barcode', function () {
        $this->post(route('business.products.store'), productForm());

        $other = User::factory()->withTwoFactor()->create();
        $otherBusiness = createBusiness('Other Shop', 'OTH1', $other);
        $otherRetail = inBusiness($otherBusiness, fn () => PriceLevel::query()->where('key', 'retail')->sole()->id);

        $this->actingAs($other)->post(route('business.products.store'), [
            ...productForm(),
            'variants' => [['name' => '', 'sku' => '', 'barcodes' => ['6001234567899'], 'cost' => '', 'prices' => [$otherRetail => ['USD' => '3.00']]]],
        ])->assertSessionHasNoErrors();
    });

    it('refuses a category of another business', function () {
        $other = createBusiness('Other Shop', 'OTH1');
        $theirs = inBusiness($other, fn () => Category::query()->create(['name' => 'Theirs']));

        $this->post(route('business.products.store'), productForm(['category_id' => $theirs->id]))
            ->assertSessionHasErrors('category_id');
    });
});

describe('changing a product', function () {
    beforeEach(function () {
        $this->post(route('business.products.store'), productForm());
        $this->product = onlyProduct();
        $this->variant = $this->product->variants->sole();
    });

    function editForm(array $variant = [], array $overrides = []): array
    {
        return productForm($overrides, ['id' => test()->variant->id, 'sku' => test()->variant->sku, ...$variant]);
    }

    it('keeps each price change with the old and new amount', function () {
        $this->put(route('business.products.update', $this->product), editForm([
            'cost' => '1.60',
            'prices' => [$this->retail->id => ['USD' => '2.50', 'ZWG' => '90.00']],
        ]))->assertSessionHasNoErrors();

        inBusiness($this->business, function () {
            $latest = PriceChange::query()->whereNotNull('old_minor')->orderBy('kind')->get();

            expect($latest->map(fn (PriceChange $c) => [$c->kind, $c->currency, $c->old_minor, $c->new_minor])->all())->toBe([
                ['cost', 'USD', 150, 160],
                ['price', 'USD', 231, 250],
            ]);
        });

        expect(audited($this->business, 'product.updated')->after)->toMatchArray(['price_changes' => 1, 'cost_changes' => 1]);
    });

    it('writes nothing when nothing changed', function () {
        $this->put(route('business.products.update', $this->product), editForm())->assertSessionHasNoErrors();

        expect(inBusiness($this->business, fn () => [PriceChange::query()->count(), AuditLogEntry::query()->where('action', 'product.updated')->count()]))
            ->toBe([3, 0]);
    });

    it('removes a price that is cleared, and records it', function () {
        $this->put(route('business.products.update', $this->product), editForm(['prices' => [$this->retail->id => ['USD' => '2.31', 'ZWG' => '']]]))
            ->assertSessionHasNoErrors();

        inBusiness($this->business, function () {
            expect(VariantPrice::query()->pluck('currency')->all())->toBe(['USD'])
                ->and(PriceChange::query()->where('currency', 'ZWG')->whereNull('new_minor')->sole()->old_minor)->toBe(9000);
        });
    });

    it('archives a variant left out of the form, and frees its barcode', function () {
        $this->put(route('business.products.update', $this->product), editForm(overrides: ['variants' => [
            ['name' => 'Bag', 'sku' => '', 'barcodes' => ['6001234567899'], 'cost' => '', 'prices' => [$this->retail->id => ['USD' => '2.31']]],
        ]]))->assertSessionHasNoErrors();

        inBusiness($this->business, function () {
            expect(ProductVariant::query()->whereKey($this->variant->id)->sole()->archived_at)->not->toBeNull()
                ->and(VariantBarcode::query()->sole()->variant_id)->not->toBe($this->variant->id);
        });
    });

    it('archives and restores a product, keeping everything', function () {
        $this->post(route('business.products.archive', $this->product))->assertSessionHasNoErrors();

        $this->get(route('business.products.index'))
            ->assertInertia(fn (Assert $page) => $page->has('products', 0));
        $this->get(route('business.products.index', ['archived' => 1]))
            ->assertInertia(fn (Assert $page) => $page->has('products', 1)->where('products.0.archived', true));

        $this->post(route('business.products.restore', $this->product))->assertSessionHasNoErrors();

        expect(onlyProduct()->archived_at)->toBeNull()
            ->and(audited($this->business, 'product.archived'))->not->toBeNull()
            ->and(audited($this->business, 'product.restored'))->not->toBeNull();
    });

    it('shows the price history on the product page', function () {
        $this->put(route('business.products.update', $this->product), editForm(['prices' => [$this->retail->id => ['USD' => '2.50', 'ZWG' => '90.00']]]));

        $this->get(route('business.products.edit', $this->product))
            ->assertInertia(fn (Assert $page) => $page
                ->component('business/products/form')
                ->where('history.0.kind', 'price')
                ->where('history.0.level', 'Retail')
                ->where('history.0.old', '2.31')
                ->where('history.0.new', '2.50')
                ->where('history.0.currency', 'USD')
                ->where('history.0.by', $this->owner->name));
    });
});

describe('the products list', function () {
    it('shows each product\'s price, cost and margin, and warns when a price is below cost', function () {
        $this->post(route('business.products.store'), productForm());
        $this->post(route('business.products.store'), productForm(['name' => 'Nails'], ['barcodes' => [], 'cost' => '1.50', 'prices' => [$this->retail->id => ['USD' => '1.40']]]));
        $this->post(route('business.products.store'), productForm(['name' => 'Wire'], ['barcodes' => [], 'cost' => '', 'prices' => [$this->retail->id => ['USD' => '4.00']]]));

        $this->get(route('business.products.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('business/products/index')
                ->where('canSeeCosts', true)
                ->where('products.0.name', 'Cement 50kg')
                ->where('products.0.price', '2.31')
                ->where('products.0.cost', '1.50')
                // Not VAT-registered: the whole price is revenue.
                ->where('products.0.margin', '35.1')
                ->where('products.0.below_cost', false)
                ->where('products.1.name', 'Nails')
                ->where('products.1.below_cost', true)
                ->where('products.2.name', 'Wire')
                ->where('products.2.cost', null)
                ->where('products.2.margin', null));
    });

    it('takes VAT out before the margin of a VAT-registered business', function () {
        setLicence($this->business, ['add_ons' => ['fiscal']]);
        inBusiness($this->business, fn () => $this->business->forceFill(['vat_registered' => true, 'tin' => '1234567890', 'vat_number' => '123456789'])->save());
        $this->post(route('business.products.store'), productForm());

        $this->get(route('business.products.index'))
            ->assertInertia(fn (Assert $page) => $page->where('products.0.margin', '25.0'));
    });

    it('finds products by name, SKU or barcode, and by category', function () {
        $tools = inBusiness($this->business, fn () => Category::query()->create(['name' => 'Tools']));
        $this->post(route('business.products.store'), productForm());
        $this->post(route('business.products.store'), productForm(['name' => 'Hammer', 'category_id' => $tools->id], ['barcodes' => [], 'sku' => 'HAM-1']));

        foreach (['hamm' => 'Hammer', 'ham-1' => 'Hammer', '6001234567899' => 'Cement 50kg'] as $q => $name) {
            $this->get(route('business.products.index', ['q' => $q]))
                ->assertInertia(fn (Assert $page) => $page->has('products', 1)->where('products.0.name', $name));
        }

        $this->get(route('business.products.index', ['category_id' => $tools->id]))
            ->assertInertia(fn (Assert $page) => $page->has('products', 1)->where('products.0.name', 'Hammer'));
    });
});

describe('who sees and changes what', function () {
    it('hides cost prices from someone who may manage products but not see costs', function () {
        $role = inBusiness($this->business, fn () => app(ManageRoles::class)->create(new RoleDefinition(
            name: 'Product clerk',
            permissions: [Permission::AccessBackOffice, Permission::ManageCatalogue],
            maxDiscountPercent: '0',
            refundLimit: null,
        )));
        $clerk = User::factory()->create();
        $membership = addMember($this->business, $clerk);
        inBusiness($this->business, fn () => Membership::query()->whereKey($membership->id)->update(['role_id' => $role->id]));

        $this->post(route('business.products.store'), productForm());
        $product = onlyProduct();

        $this->actingAs($clerk)
            ->get(route('business.products.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('canSeeCosts', false)
                ->where('products.0.cost', null)
                ->where('products.0.margin', null));

        $this->put(route('business.products.update', $product), productForm(variant: [
            'id' => $product->variants->sole()->id,
            'sku' => 'SKU-00001',
            'cost' => '0.01',
        ]))->assertSessionHasNoErrors();

        expect(onlyProduct()->variants->sole()->cost_minor)->toBe(150);
    });

    it('does not let an accountant open or change products', function () {
        $accountant = User::factory()->create(['password' => 'password']);
        addMember($this->business, $accountant, SystemRole::Accountant);

        $this->actingAs($accountant)->get(route('business.products.index'))->assertForbidden();
        $this->post(route('business.products.store'), productForm())->assertForbidden();
    });
});

describe('tax and currencies', function () {
    it('hides tax for a business that is not VAT-registered, and keeps the standard category', function () {
        $this->get(route('business.products.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('vatRegistered', false)
                ->where('currencies', ['USD', 'ZWG'])
                ->where('baseCurrency', 'USD')
                ->has('priceLevels', 2));

        $this->post(route('business.products.store'), productForm(['tax_category' => 'zero_rated']));

        expect(onlyProduct()->tax_category->value)->toBe('standard');
    });

    it('keeps the tax category of a VAT-registered business', function () {
        setLicence($this->business, ['add_ons' => ['fiscal']]);
        inBusiness($this->business, fn () => $this->business->forceFill(['vat_registered' => true, 'tin' => '1234567890', 'vat_number' => '123456789'])->save());

        $this->post(route('business.products.store'), productForm(['tax_category' => 'zero_rated']));

        expect(onlyProduct()->tax_category->value)->toBe('zero_rated');
    });

    it('takes only main-currency prices when prices are derived from it (CUR-04)', function () {
        inBusiness($this->business, fn () => $this->business->forceFill(['pricing_mode' => 'derived'])->save());

        $this->get(route('business.products.create'))
            ->assertInertia(fn (Assert $page) => $page->where('currencies', ['USD']));

        $this->post(route('business.products.store'), productForm())
            ->assertSessionHasErrors('variants.0.prices.'.$this->retail->id);
    });
});

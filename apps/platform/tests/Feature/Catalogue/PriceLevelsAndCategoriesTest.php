<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Identity\SystemRole;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
| PRD-09, ADR 0017: every business has Retail and Wholesale price levels and
| may add its own. Retail is the price used when no other level applies and
| cannot be archived. Categories group products. Nothing is deleted:
| archived levels and categories keep their history.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->actingAs($this->owner);
});

describe('price levels', function () {
    it('gives every new business Retail and Wholesale', function () {
        $this->get(route('business.price-levels.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('business/price-levels')
                ->where('levels.0', fn ($level) => $level['key'] === 'retail' && $level['name'] === 'Retail' && $level['archived'] === false)
                ->where('levels.1.key', 'wholesale')
                ->has('levels', 2));
    });

    it('adds, renames and archives a custom level, and audits each', function () {
        $this->post(route('business.price-levels.store'), ['name' => 'Contractors'])->assertSessionHasNoErrors();
        $level = inBusiness($this->business, fn () => PriceLevel::query()->where('name', 'Contractors')->sole());

        expect($level->key)->toBeNull()->and($level->position)->toBe(2);

        $this->put(route('business.price-levels.update', $level), ['name' => 'Builders'])->assertSessionHasNoErrors();
        $this->post(route('business.price-levels.archive', $level))->assertSessionHasNoErrors();

        expect(inBusiness($this->business, fn () => $level->fresh()))
            ->name->toBe('Builders')
            ->archived_at->not->toBeNull()
            ->and(audited($this->business, 'price_level.created'))->not->toBeNull()
            ->and(audited($this->business, 'price_level.updated')->after)->toBe(['name' => 'Builders'])
            ->and(audited($this->business, 'price_level.archived'))->not->toBeNull();
    });

    it('never archives Retail, and refuses a name already used', function () {
        $retail = inBusiness($this->business, fn () => PriceLevel::query()->where('key', 'retail')->sole());

        $this->post(route('business.price-levels.archive', $retail))->assertSessionHasErrors('level');
        $this->post(route('business.price-levels.store'), ['name' => 'wholesale'])->assertSessionHasErrors('name');
    });

    it('does not let an accountant manage price levels', function () {
        $accountant = User::factory()->create(['password' => 'password']);
        addMember($this->business, $accountant, SystemRole::Accountant);

        $this->actingAs($accountant)->get(route('business.price-levels.index'))->assertForbidden();
    });
});

describe('categories', function () {
    it('adds, renames and archives categories in name order', function () {
        $this->post(route('business.categories.store'), ['name' => 'Tools'])->assertSessionHasNoErrors();
        $this->post(route('business.categories.store'), ['name' => 'Building'])->assertSessionHasNoErrors();
        $this->post(route('business.categories.store'), ['name' => 'tools'])->assertSessionHasErrors('name');

        $tools = inBusiness($this->business, fn () => Category::query()->where('name', 'Tools')->sole());
        $this->put(route('business.categories.update', $tools), ['name' => 'Hand tools'])->assertSessionHasNoErrors();
        $this->post(route('business.categories.archive', $tools))->assertSessionHasNoErrors();

        $this->get(route('business.categories.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('business/categories')
                ->where('categories.0.name', 'Building')
                ->where('categories.1.name', 'Hand tools')
                ->where('categories.1.archived', true));

        expect(inBusiness($this->business, fn () => AuditLogEntry::query()->where('action', 'category.created')->count()))->toBe(2)
            ->and(audited($this->business, 'category.archived'))->not->toBeNull();
    });

    // ADR 0024: "Add a category" on the product form adds it in place and
    // goes back to the form, which then offers it.
    it('goes back to the product form a category was added from', function () {
        $this->post(route('business.categories.store'), ['name' => 'Tools', 'for_product' => 'new'])
            ->assertRedirect(route('business.products.create'));

        $product = inBusiness($this->business, fn () => Product::query()->create(['name' => 'Hammer', 'tax_category' => 'standard', 'available_for_sale' => true]));

        $this->post(route('business.categories.store'), ['name' => 'Hardware', 'for_product' => $product->id])
            ->assertRedirect(route('business.products.edit', $product));

        $this->get(route('business.products.edit', $product))
            ->assertInertia(fn (Assert $page) => $page->where('categories', fn ($categories) => collect($categories)->pluck('name')->all() === ['Hardware', 'Tools']));
    });

    it('goes to the categories list for a product it cannot find', function () {
        $other = createBusiness('Other Shop', 'OTH1');
        $theirs = inBusiness($other, fn () => Product::query()->create(['name' => 'Theirs', 'tax_category' => 'standard', 'available_for_sale' => true]));

        $this->post(route('business.categories.store'), ['name' => 'Tools', 'for_product' => $theirs->id])
            ->assertRedirect(route('business.categories.index'));
        $this->post(route('business.categories.store'), ['name' => 'Paint', 'for_product' => 'not-a-uuid'])
            ->assertRedirect(route('business.categories.index'));
    });
});

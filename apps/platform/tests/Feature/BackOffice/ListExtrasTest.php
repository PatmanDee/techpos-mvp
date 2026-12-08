<?php

use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductImage;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantPrice;
use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Actions\ManageRoles;
use App\Domain\Identity\Data\RoleDefinition;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Identity\SystemRole;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
| ADR 0024 (lists): the products, employees and devices lists show summary
| figures from real data above the table, take a rows-per-page choice and a
| sort column (sorted on the server, so pages stay right), and products show
| their photo's thumbnail.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Tendai Moyo']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->actingAs($this->owner);
});

/**
 * A product with one variant at a USD Retail price, and a cost if given.
 *
 * @param  array<string, mixed>  $attributes
 */
function extrasProduct(string $name, string $sku, int $priceMinor = 100, ?int $costMinor = null, array $attributes = []): Product
{
    return inBusiness(test()->business, function () use ($name, $sku, $priceMinor, $costMinor, $attributes) {
        $retail = PriceLevel::query()->where('key', 'retail')->sole();
        $product = Product::query()->forceCreate([...['name' => $name, 'tax_category' => 'standard', 'available_for_sale' => true], ...$attributes]);
        $variant = ProductVariant::query()->create(['product_id' => $product->id, 'sku' => $sku, 'position' => 0, 'cost_minor' => $costMinor]);
        VariantPrice::query()->create(['variant_id' => $variant->id, 'price_level_id' => $retail->id, 'currency' => 'USD', 'price_minor' => $priceMinor]);

        return $product;
    });
}

describe('rows per page', function () {
    it('shows the chosen number of rows, and the default for any other number', function () {
        foreach (range(1, 12) as $i) {
            extrasProduct(sprintf('Item %02d', $i), sprintf('IT-%02d', $i));
        }

        $this->get(route('business.products.index', ['per_page' => 10]))->assertInertia(fn (Assert $page) => $page
            ->has('products', 10)
            ->where('pagination.per_page', 10)
            ->where('pagination.last_page', 2));

        // Only the offered sizes; anything else (a huge page) is the default.
        $this->get(route('business.products.index', ['per_page' => 5000]))->assertInertia(fn (Assert $page) => $page
            ->has('products', 12)
            ->where('pagination.per_page', 50));
    });

    it('applies to employees and devices too', function () {
        foreach (range(1, 10) as $i) {
            addMember($this->business, User::factory()->create(), SystemRole::Cashier);
            addDevice($this->business, sprintf('POS%02d', $i));
        }

        $this->get(route('business.employees.index', ['per_page' => 10]))->assertInertia(fn (Assert $page) => $page
            ->has('employees', 10)
            ->where('pagination.per_page', 10)
            ->where('pagination.total', 11));

        $this->get(route('business.devices.index', ['per_page' => 10]))->assertInertia(fn (Assert $page) => $page
            ->has('devices', 10)
            ->where('pagination.per_page', 10));
    });
});

describe('sorting', function () {
    it('sorts products by a column on the server, either way, across pages', function () {
        $drinks = inBusiness($this->business, fn () => Category::query()->create(['name' => 'Drinks']));
        $bakery = inBusiness($this->business, fn () => Category::query()->create(['name' => 'Bakery']));
        extrasProduct('Apple juice', 'SKU-C', attributes: ['category_id' => $drinks->id]);
        extrasProduct('Bread', 'SKU-A', attributes: ['category_id' => $bakery->id]);
        extrasProduct('Cola', 'SKU-B', attributes: ['category_id' => null, 'available_for_sale' => false]);

        $names = fn (array $query) => $this->get(route('business.products.index', $query))->viewData('page')['props']['products'];

        expect(array_column($names([]), 'name'))->toBe(['Apple juice', 'Bread', 'Cola'])
            ->and(array_column($names(['sort' => 'name', 'direction' => 'desc']), 'name'))->toBe(['Cola', 'Bread', 'Apple juice'])
            ->and(array_column($names(['sort' => 'sku']), 'name'))->toBe(['Bread', 'Cola', 'Apple juice'])
            // No category sorts last.
            ->and(array_column($names(['sort' => 'category']), 'name'))->toBe(['Bread', 'Apple juice', 'Cola'])
            // Not for sale first, then for sale; names break ties.
            ->and(array_column($names(['sort' => 'status']), 'name'))->toBe(['Cola', 'Apple juice', 'Bread'])
            ->and(array_column($names(['sort' => 'status', 'direction' => 'desc', 'per_page' => 10]), 'name'))->toBe(['Apple juice', 'Bread', 'Cola']);

        $this->get(route('business.products.index', ['sort' => 'name', 'direction' => 'desc']))->assertInertia(fn (Assert $page) => $page
            ->where('sort', ['key' => 'name', 'direction' => 'desc']));
    });

    it('ignores a column it does not sort by', function () {
        extrasProduct('Bread', 'SKU-B');
        extrasProduct('Apple juice', 'SKU-A');

        $this->get(route('business.products.index', ['sort' => 'business_id', 'direction' => 'sideways']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('products.0.name', 'Apple juice')
            ->where('sort', ['key' => 'name', 'direction' => 'asc']));
    });

    it('sorts employees by name and devices by last sync, keeping the inactive last', function () {
        addMember($this->business, User::factory()->create(['name' => 'Chipo Banda']), SystemRole::Cashier);
        $gone = addMember($this->business, User::factory()->create(['name' => 'Abel Dube']), SystemRole::Cashier);
        inBusiness($this->business, fn () => Membership::query()->whereKey($gone->id)->update(['deactivated_at' => now()]));

        $this->get(route('business.employees.index', ['sort' => 'name']))->assertInertia(fn (Assert $page) => $page
            ->where('employees.0.name', 'Chipo Banda')
            ->where('employees.1.name', 'Tendai Moyo')
            ->where('employees.2.name', 'Abel Dube')
            ->where('sort', ['key' => 'name', 'direction' => 'asc']));

        $old = addDevice($this->business, 'POS1');
        $recent = addDevice($this->business, 'POS2');
        addDevice($this->business, 'POS3');
        inBusiness($this->business, function () use ($old, $recent) {
            Device::query()->whereKey($old->id)->update(['last_sync_at' => now()->subDays(3)]);
            Device::query()->whereKey($recent->id)->update(['last_sync_at' => now()->subHour()]);
        });

        // Newest sync first; never synced last.
        $this->get(route('business.devices.index', ['sort' => 'synced', 'direction' => 'desc']))->assertInertia(fn (Assert $page) => $page
            ->where('devices.0.code', 'POS2')
            ->where('devices.1.code', 'POS1')
            ->where('devices.2.code', 'POS3'));
    });
});

describe('summary figures', function () {
    it('counts the business\'s products whatever the filters, with below-cost for those who see costs', function () {
        extrasProduct('Bread', 'SKU-1', priceMinor: 100, costMinor: 150);
        extrasProduct('Milk', 'SKU-2', priceMinor: 200, costMinor: 100);
        extrasProduct('Salt', 'SKU-3', attributes: ['available_for_sale' => false]);
        extrasProduct('Old soap', 'SKU-4', attributes: ['archived_at' => now()]);

        $this->get(route('business.products.index', ['q' => 'Milk']))->assertInertia(fn (Assert $page) => $page
            ->has('products', 1)
            ->where('summary', ['products' => 3, 'not_for_sale' => 1, 'archived' => 1])
            ->loadDeferredProps(fn (Assert $reload) => $reload->where('belowCost', 1)));
    });

    it('does not count products below cost for someone who may not see costs', function () {
        extrasProduct('Bread', 'SKU-1', priceMinor: 100, costMinor: 150);
        $clerk = productClerk();

        $this->actingAs($clerk)->get(route('business.products.index'))->assertInertia(fn (Assert $page) => $page
            ->where('summary.products', 1)
            ->missing('belowCost'));
    });

    it('counts employees: active, without a PIN, deactivated', function () {
        addMember($this->business, User::factory()->create(), SystemRole::Cashier);
        $gone = addMember($this->business, User::factory()->create(), SystemRole::Cashier);
        inBusiness($this->business, fn () => Membership::query()->whereKey($gone->id)->update(['deactivated_at' => now()]));

        // The owner and the cashier are active; neither has a PIN.
        $this->get(route('business.employees.index'))->assertInertia(fn (Assert $page) => $page
            ->where('summary', ['active' => 2, 'no_pin' => 2, 'deactivated' => 1]));
    });

    it('counts devices: active, not synced in a day, deactivated', function () {
        $fresh = addDevice($this->business, 'POS1');
        $stale = addDevice($this->business, 'POS2');
        $never = addDevice($this->business, 'POS3');
        $off = addDevice($this->business, 'POS4');
        // Registered just now and not synced yet: not counted.
        addDevice($this->business, 'POS5');
        inBusiness($this->business, function () use ($fresh, $stale, $never, $off) {
            Device::query()->whereKey($fresh->id)->update(['last_sync_at' => now()->subHours(2)]);
            Device::query()->whereKey($stale->id)->update(['last_sync_at' => now()->subHours(25)]);
            Device::query()->whereKey($never->id)->update(['created_at' => now()->subDays(2)]);
            Device::query()->whereKey($off->id)->update(['status' => 'deactivated', 'deactivated_at' => now()]);
        });

        // POS2 synced over a day ago; POS3 never did, two days after registering.
        $this->get(route('business.devices.index'))->assertInertia(fn (Assert $page) => $page
            ->where('summary', ['active' => 4, 'not_synced' => 2, 'deactivated' => 1]));
    });
});

it('shows the first photo of a product as its thumbnail', function () {
    $plain = extrasProduct('Bread', 'SKU-1');
    $pictured = extrasProduct('Milk', 'SKU-2');
    $image = inBusiness($this->business, fn () => ProductImage::query()->create([
        'product_id' => $pictured->id, 'position' => 0, 'path' => 'a.webp', 'thumb_path' => 'a-thumb.webp', 'width' => 800, 'height' => 800, 'bytes' => 1000,
    ]));

    $this->get(route('business.products.index'))->assertInertia(fn (Assert $page) => $page
        ->where('products.0.id', $plain->id)
        ->where('products.0.thumb_url', null)
        ->where('products.1.thumb_url', route('business.products.images.show', [$pictured, $image, 'thumb'])));
});

/**
 * Someone who may manage products but not see cost prices.
 */
function productClerk(): User
{
    $role = inBusiness(test()->business, fn () => app(ManageRoles::class)->create(new RoleDefinition(
        name: 'Product clerk',
        permissions: [Permission::AccessBackOffice, Permission::ManageCatalogue],
        maxDiscountPercent: '0',
        refundLimit: null,
    )));
    $clerk = User::factory()->create();
    $membership = addMember(test()->business, $clerk);
    inBusiness(test()->business, fn () => Membership::query()->whereKey($membership->id)->update(['role_id' => $role->id]));

    return $clerk;
}

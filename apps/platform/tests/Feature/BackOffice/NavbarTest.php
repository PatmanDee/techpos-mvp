<?php

use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductImage;
use App\Domain\Catalogue\Models\ProductImport;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantBarcode;
use App\Domain\Devices\Models\Device;
use App\Domain\Identity\SystemRole;
use App\Domain\Tenancy\Models\Business;
use App\Models\User;

/*
| ADR 0024: the navbar's search (Ctrl+/) finds pages in the browser and
| products on the server, by name, SKU or barcode. The bell lists what needs
| attention now: the licence, tills that have not synced, imports waiting.
| Notices are worked out when asked, not stored, and each shows only to
| people who may act on it. Both answer JSON and are loaded only when the
| navbar asks, so ordinary pages do no extra work.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->actingAs($this->owner);
});

/**
 * A product with one variant, and a barcode if given.
 */
function navbarProduct(string $name, string $sku, ?string $barcode = null, ?Business $business = null): Product
{
    return inBusiness($business ?? test()->business, function () use ($name, $sku, $barcode) {
        $product = Product::query()->create(['name' => $name, 'tax_category' => 'standard', 'available_for_sale' => true]);
        $variant = ProductVariant::query()->create(['product_id' => $product->id, 'sku' => $sku, 'position' => 0]);

        if ($barcode !== null) {
            VariantBarcode::query()->create(['variant_id' => $variant->id, 'barcode' => $barcode]);
        }

        return $product;
    });
}

describe('search', function () {
    it('finds products by name, SKU or barcode', function () {
        $cola = navbarProduct('Coca Cola 2L', 'COLA-2', '6001234567892');
        navbarProduct('Nutella 1kg', 'NUT-1');

        $names = fn (string $q) => array_column($this->getJson(route('business.search', ['q' => $q]))->assertOk()->json('products'), 'name');

        expect($names('cola'))->toBe(['Coca Cola 2L'])
            ->and($names('NUT'))->toBe(['Nutella 1kg'])
            ->and($names('6001234567892'))->toBe(['Coca Cola 2L'])
            ->and($names(''))->toBe([]);

        $this->getJson(route('business.search', ['q' => 'cola']))
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['products' => [[
                'id' => $cola->id,
                'name' => 'Coca Cola 2L',
                'sku' => 'COLA-2',
                'archived' => false,
                'thumb_url' => null,
                'url' => route('business.products.edit', $cola),
            ]]]);
    });

    it('gives at most 8 products, with the photo thumbnail, archived ones last', function () {
        foreach (range(1, 10) as $i) {
            navbarProduct(sprintf('Bolt %02d', $i), sprintf('BOLT-%02d', $i));
        }
        $old = navbarProduct('Bolt 00', 'BOLT-00');
        $pictured = navbarProduct('Bolt 01 long', 'BOLT-L');
        inBusiness($this->business, function () use ($old, $pictured) {
            $old->forceFill(['archived_at' => now()])->save();
            ProductImage::query()->create(['product_id' => $pictured->id, 'position' => 0, 'path' => 'a.webp', 'thumb_path' => 'a-t.webp', 'width' => 8, 'height' => 8, 'bytes' => 1]);
        });

        $products = $this->getJson(route('business.search', ['q' => 'bolt']))->json('products');

        expect($products)->toHaveCount(8)
            ->and($products[0]['name'])->toBe('Bolt 01')
            ->and($products[1]['thumb_url'])->not->toBeNull()
            ->and(array_column($products, 'archived'))->not->toContain(true);
    });

    it('finds nothing in another business, and no products for someone who may not manage them', function () {
        $other = createBusiness('Other Shop', 'OTH1');
        navbarProduct('Their cola', 'THEIRS', business: $other);

        expect($this->getJson(route('business.search', ['q' => 'cola']))->json('products'))->toBe([]);

        navbarProduct('Our cola', 'OURS');
        $accountant = User::factory()->create();
        addMember($this->business, $accountant, SystemRole::Accountant);

        $this->actingAs($accountant)->getJson(route('business.search', ['q' => 'cola']))
            ->assertOk()
            ->assertExactJson(['products' => []]);
    });
});

/**
 * The bell's notices for the signed-in person.
 *
 * @return list<array<string, mixed>>
 */
function notices(): array
{
    return test()->getJson(route('business.notifications'))
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->json('notices');
}

describe('notifications', function () {
    it('has nothing to say about a business in good order', function () {
        setLicence($this->business, ['is_trial' => false, 'ends_on' => now()->addMonths(6)->toDateString()]);

        expect(notices())->toBe([]);
    });

    it('warns about a licence in grace, ending soon, or suspended', function () {
        setLicence($this->business, ['is_trial' => false, 'ends_on' => now()->addDays(3)->toDateString()]);
        expect(notices())->toHaveCount(1)
            ->and(notices()[0])->toMatchArray(['key' => 'licence', 'tone' => 'info', 'href' => route('business.plan')]);

        setLicence($this->business, ['starts_on' => now()->subMonth()->toDateString(), 'ends_on' => now()->subDays(2)->toDateString(), 'grace_days' => 7]);
        expect(notices()[0])->toMatchArray(['key' => 'licence', 'tone' => 'warning']);

        setLicence($this->business, ['suspended_at' => now()]);
        expect(notices()[0])->toMatchArray(['key' => 'licence', 'tone' => 'danger']);
    });

    it('counts active tills not synced for a day, or never synced a day after registering', function () {
        setLicence($this->business, ['is_trial' => false, 'ends_on' => now()->addMonths(6)->toDateString()]);
        $fresh = addDevice($this->business, 'POS1');
        $never = addDevice($this->business, 'POS2');
        $off = addDevice($this->business, 'POS3');
        // Registered a minute ago and not synced yet: not worth a notice.
        addDevice($this->business, 'POS4');
        inBusiness($this->business, function () use ($fresh, $never, $off) {
            Device::query()->whereKey($fresh->id)->update(['last_sync_at' => now()->subHour()]);
            Device::query()->whereKey($never->id)->update(['created_at' => now()->subDays(2)]);
            Device::query()->whereKey($off->id)->update(['status' => Device::DEACTIVATED, 'deactivated_at' => now()]);
        });

        expect(notices())->toHaveCount(1)
            ->and(notices()[0])->toMatchArray(['key' => 'devices', 'tone' => 'warning', 'href' => route('business.devices.index')])
            ->and(notices()[0]['title'])->toContain('1');
    });

    it('lists imports waiting to be imported, not those done', function () {
        setLicence($this->business, ['is_trial' => false, 'ends_on' => now()->addMonths(6)->toDateString()]);
        [$waiting] = inBusiness($this->business, fn () => [
            ProductImport::query()->create(['file_name' => 'stock.csv', 'status' => ProductImport::PREVIEWED]),
            ProductImport::query()->create(['file_name' => 'done.csv', 'status' => ProductImport::IMPORTED]),
            ProductImport::query()->create(['file_name' => 'old.csv', 'status' => ProductImport::EXPIRED]),
        ]);

        expect(notices())->toHaveCount(1)
            ->and(notices()[0])->toMatchArray(['key' => 'import-'.$waiting->id, 'tone' => 'info', 'href' => route('business.products.import.show', $waiting)])
            ->and(notices()[0]['body'])->toContain('stock.csv');
    });

    it('shows each notice only to people who may act on it', function () {
        setLicence($this->business, ['starts_on' => now()->subMonth()->toDateString(), 'ends_on' => now()->subDays(2)->toDateString(), 'grace_days' => 7, 'is_trial' => false]);
        addDevice($this->business, 'POS1');
        inBusiness($this->business, fn () => ProductImport::query()->create(['file_name' => 'stock.csv', 'status' => ProductImport::PREVIEWED]));

        $accountant = User::factory()->create();
        addMember($this->business, $accountant, SystemRole::Accountant);
        $this->actingAs($accountant);

        // Everyone sees the licence, without the link to a page they cannot open.
        expect(notices())->toHaveCount(1)
            ->and(notices()[0])->toMatchArray(['key' => 'licence', 'href' => null]);
    });
});

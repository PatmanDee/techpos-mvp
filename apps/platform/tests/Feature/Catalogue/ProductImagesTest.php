<?php

use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductImage;
use App\Domain\Identity\Models\Role;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
| PRD-01, PRD-15, ADR 0020: up to five images per product, added on the
| product page. Each upload (JPEG, PNG or WebP, up to 5 MB) is re-encoded
| to WebP at most 800 px, with a 200 px thumbnail for the till's tiles;
| re-encoding drops camera metadata. Stored on a private disk and served
| only to people who manage the catalogue of that business. Removing an
| image deletes it; every change is audited.
*/

beforeEach(function () {
    Storage::fake('local');
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Chipo Pharmacy', 'CHP1', $this->owner);
    $this->actingAs($this->owner);

    $retail = inBusiness($this->business, fn () => PriceLevel::query()->where('key', 'retail')->sole()->id);
    $this->post(route('business.products.store'), [
        'name' => 'Panado 24s',
        'category_id' => null,
        'description' => '',
        'tax_category' => 'standard',
        'available_for_sale' => true,
        'variants' => [['name' => '', 'sku' => '', 'barcodes' => [], 'cost' => '', 'unit' => 'each', 'open_price' => false, 'prices' => [$retail => ['USD' => '1.20']], 'packs' => []]],
    ])->assertSessionHasNoErrors();
    $this->product = inBusiness($this->business, fn () => Product::query()->sole());
});

function uploadImage(UploadedFile $file, ?Product $product = null): TestResponse
{
    return test()->post(route('business.products.images.store', $product ?? test()->product), ['image' => $file]);
}

/**
 * @return list<ProductImage>
 */
function productImages(): array
{
    return inBusiness(test()->business, fn () => array_values(ProductImage::query()->orderBy('position')->get()->all()));
}

it('re-encodes an upload to WebP with a thumbnail, and audits it', function () {
    uploadImage(UploadedFile::fake()->image('panado.jpg', 1600, 1200))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('business.products.edit', $this->product));

    [$image] = productImages();

    expect($image->position)->toBe(0)
        ->and($image->width)->toBe(800)
        ->and($image->height)->toBe(600);

    Storage::disk('local')->assertExists([$image->path, $image->thumb_path]);

    expect(getimagesizefromstring(Storage::disk('local')->get($image->path) ?? ''))->toMatchArray([0 => 800, 1 => 600, 'mime' => 'image/webp'])
        ->and(getimagesizefromstring(Storage::disk('local')->get($image->thumb_path) ?? ''))->toMatchArray([0 => 200, 1 => 150, 'mime' => 'image/webp'])
        ->and(audited($this->business, 'product.image_added')->after)->toMatchArray(['product' => 'Panado 24s', 'position' => 0]);
});

it('never enlarges a small image', function () {
    uploadImage(UploadedFile::fake()->image('small.png', 120, 90))->assertSessionHasNoErrors();

    expect(productImages()[0])->width->toBe(120)->height->toBe(90);
});

it('keeps at most five images a product', function () {
    foreach (range(1, 5) as $i) {
        uploadImage(UploadedFile::fake()->image("p{$i}.jpg", 300, 300))->assertSessionHasNoErrors();
    }

    uploadImage(UploadedFile::fake()->image('p6.jpg', 300, 300))->assertSessionHasErrors('image');

    expect(productImages())->toHaveCount(5);
});

it('refuses files that are not images, or too large', function (Closure $file) {
    uploadImage($file())->assertSessionHasErrors('image');

    expect(productImages())->toBe([]);
})->with([
    'a PDF' => [fn () => UploadedFile::fake()->create('leaflet.pdf', 100, 'application/pdf')],
    'over 5 MB' => [fn () => UploadedFile::fake()->image('huge.jpg', 400, 400)->size(5121)],
    'a GIF' => [fn () => UploadedFile::fake()->image('anim.gif', 100, 100)],
    'text named .jpg' => [fn () => UploadedFile::fake()->createWithContent('fake.jpg', 'not an image')],
]);

it('shows the images on the product form, first one first', function () {
    uploadImage(UploadedFile::fake()->image('a.jpg', 300, 300));
    uploadImage(UploadedFile::fake()->image('b.jpg', 300, 300));
    [$first, $second] = productImages();

    $this->get(route('business.products.edit', $this->product))
        ->assertInertia(fn (Assert $page) => $page
            ->where('product.images.0.id', $first->id)
            ->where('product.images.1.id', $second->id)
            ->where('product.images.0.thumb_url', route('business.products.images.show', [$this->product, $first, 'thumb'])));
});

it('serves an image only inside its business', function () {
    uploadImage(UploadedFile::fake()->image('a.jpg', 300, 300));
    [$image] = productImages();

    $this->get(route('business.products.images.show', [$this->product, $image, 'thumb']))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/webp');

    $this->get(route('business.products.images.show', [$this->product, $image, 'huge']))->assertNotFound();

    $stranger = User::factory()->withTwoFactor()->create();
    createBusiness('Other', 'OTH1', $stranger);
    $this->actingAs($stranger)->get(route('business.products.images.show', [$this->product, $image, 'thumb']))->assertNotFound();
});

it('reorders the images, so the first is the tile', function () {
    foreach (['a', 'b', 'c'] as $name) {
        uploadImage(UploadedFile::fake()->image("{$name}.jpg", 300, 300));
    }
    [$a, $b, $c] = productImages();

    $this->put(route('business.products.images.order', $this->product), ['ids' => [$c->id, $a->id, $b->id]])->assertSessionHasNoErrors();

    expect(array_map(fn (ProductImage $i) => $i->id, productImages()))->toBe([$c->id, $a->id, $b->id]);

    $this->put(route('business.products.images.order', $this->product), ['ids' => [$c->id, $a->id]])->assertSessionHasErrors('ids');
});

it('removes an image and its files, closing the gap, and audits it', function () {
    uploadImage(UploadedFile::fake()->image('a.jpg', 300, 300));
    uploadImage(UploadedFile::fake()->image('b.jpg', 300, 300));
    [$first, $second] = productImages();

    $this->delete(route('business.products.images.destroy', [$this->product, $first]))->assertSessionHasNoErrors();

    Storage::disk('local')->assertMissing([$first->path, $first->thumb_path]);

    expect(productImages())->toHaveCount(1)
        ->and(productImages()[0]->id)->toBe($second->id)
        ->and(productImages()[0]->position)->toBe(0)
        ->and(audited($this->business, 'product.image_removed')->after)->toMatchArray(['product' => 'Panado 24s']);
});

it('turns off an image tile when the last image goes', function () {
    uploadImage(UploadedFile::fake()->image('a.jpg', 300, 300));
    inBusiness($this->business, fn () => $this->product->forceFill(['tile_image' => true])->save());
    [$image] = productImages();

    $this->delete(route('business.products.images.destroy', [$this->product, $image]));

    expect(inBusiness($this->business, fn () => $this->product->fresh()?->tile_image))->toBeFalse();
});

it('lets the tile use the first image once there is one', function () {
    uploadImage(UploadedFile::fake()->image('a.jpg', 300, 300));
    $retail = inBusiness($this->business, fn () => PriceLevel::query()->where('key', 'retail')->sole()->id);
    $variant = inBusiness($this->business, fn () => $this->product->variants()->sole());

    $this->put(route('business.products.update', $this->product), [
        'name' => 'Panado 24s', 'category_id' => null, 'description' => '', 'tax_category' => 'standard', 'available_for_sale' => true,
        'tile' => ['colour' => null, 'shape' => 'round', 'image' => true],
        'variants' => [['id' => $variant->id, 'name' => '', 'sku' => $variant->sku, 'barcodes' => [], 'cost' => '', 'unit' => 'each', 'open_price' => false, 'prices' => [$retail => ['USD' => '1.20']], 'packs' => []]],
    ])->assertSessionHasNoErrors();

    expect(inBusiness($this->business, fn () => $this->product->fresh()?->tile_image))->toBeTrue();
});

it('is for people who manage the catalogue', function () {
    $clerk = User::factory()->create();
    $membership = addMember($this->business, $clerk);
    inBusiness($this->business, fn () => Role::query()->whereKey($membership->role_id)->update(['permissions' => ['backoffice.access', 'sales.sell']]));

    $this->actingAs($clerk);
    uploadImage(UploadedFile::fake()->image('a.jpg', 300, 300))->assertForbidden();
});

it('keeps images of each business apart, even with raw SQL', function () {
    uploadImage(UploadedFile::fake()->image('a.jpg', 300, 300));
    $other = createBusiness('Other', 'OTH1');

    app(TenantContext::class)->forget();
    inBusiness($other, function () {
        expect(ProductImage::query()->count())->toBe(0)
            ->and(count(DB::select('select id from product_images where business_id = ?', [$this->business->id])))->toBe(0);

        DB::transaction(fn () => DB::insert(
            "insert into product_images (id, business_id, product_id, position, path, thumb_path, width, height, bytes, created_at, updated_at) values (gen_random_uuid(), ?, ?, 9, 'x', 'y', 1, 1, 1, now(), now())",
            [$this->business->id, $this->product->id],
        ));
    });
})->throws(QueryException::class, 'row-level security');

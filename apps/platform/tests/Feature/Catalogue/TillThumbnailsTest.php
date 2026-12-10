<?php

use App\Domain\Catalogue\Actions\ManageProductImages;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductImage;
use App\Domain\Devices\Models\Device;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
| PRD-15, ADR 0020, ADR 0025 slice 7: a till shows a product's first image
| on its Sell tile. The till syncs only which images exist (product_images
| metadata); it fetches each 200 px WebP thumbnail once, with its device
| token, and keeps it for offline use. A device sees only its own
| business's images; the full-size image never goes to a till.
*/

beforeEach(function () {
    Storage::fake('local');
    $this->business = createBusiness('Shop A', 'HRE1', User::factory()->withTwoFactor()->create());
    [$this->device, $this->token] = deviceWithToken($this->business);
    $this->image = imageFor($this->business, 'Bread');
    app(TenantContext::class)->forget();
});

/**
 * @return array{0: Device, 1: string}
 */
function deviceWithToken(Business $business, string $code = 'POS1'): array
{
    return inBusiness($business, function () use ($business, $code) {
        $device = addDevice($business, $code);
        $token = $device->createToken('pos-device', ['device']);
        DB::table('personal_access_tokens')->where('id', $token->accessToken->getKey())->update(['business_id' => $business->id]);

        return [$device, $token->plainTextToken];
    });
}

function imageFor(Business $business, string $name): ProductImage
{
    return inBusiness($business, function () use ($business, $name) {
        $product = Product::query()->create(['name' => $name, 'tax_category' => 'standard']);
        $folder = "product-images/{$business->id}/{$product->id}";
        ManageProductImages::disk()->put("{$folder}/a.webp", 'full-size');
        ManageProductImages::disk()->put("{$folder}/a-thumb.webp", "thumb of {$name}");

        return ProductImage::query()->create([
            'product_id' => $product->id,
            'position' => 1,
            'path' => "{$folder}/a.webp",
            'thumb_path' => "{$folder}/a-thumb.webp",
            'width' => 800,
            'height' => 600,
            'bytes' => 9,
        ]);
    });
}

it('sends the till the thumbnail, never the full-size image, with a validator for its cache', function () {
    $response = $this->withToken($this->token)
        ->get("/api/v1/catalogue/images/{$this->image->id}/thumb")
        ->assertOk()
        ->assertHeader('Content-Type', 'image/webp');

    expect($response->streamedContent())->toBe('thumb of Bread')
        ->and($response->headers->get('ETag'))->not->toBeNull()
        ->and($response->headers->get('Cache-Control'))->toContain('private');
});

it('answers 304 when the till already has this version', function () {
    $etag = $this->withToken($this->token)
        ->get("/api/v1/catalogue/images/{$this->image->id}/thumb")
        ->headers->get('ETag');

    $this->withToken($this->token)
        ->withHeader('If-None-Match', (string) $etag)
        ->get("/api/v1/catalogue/images/{$this->image->id}/thumb")
        ->assertNotModified();
});

it('gives a new validator when the image changes', function () {
    $before = $this->withToken($this->token)
        ->get("/api/v1/catalogue/images/{$this->image->id}/thumb")
        ->headers->get('ETag');

    inBusiness($this->business, fn () => $this->image->forceFill(['updated_at' => now()->addMinute()])->save());

    $this->withToken($this->token)
        ->withHeader('If-None-Match', (string) $before)
        ->get("/api/v1/catalogue/images/{$this->image->id}/thumb")
        ->assertOk();
});

it('does not show another business its images (tenant scope)', function () {
    $other = createBusiness('Shop B', 'BYO1', User::factory()->withTwoFactor()->create());
    [, $otherToken] = deviceWithToken($other, 'POS9');
    app(TenantContext::class)->forget();

    $this->withToken($otherToken)
        ->get("/api/v1/catalogue/images/{$this->image->id}/thumb")
        ->assertNotFound();
});

it('refuses a request without a device token', function () {
    $this->getJson("/api/v1/catalogue/images/{$this->image->id}/thumb")
        ->assertUnauthorized();
});

it('refuses a deactivated device', function () {
    inBusiness($this->business, fn () => $this->device->forceFill(['status' => Device::DEACTIVATED])->save());
    app(TenantContext::class)->forget();

    $this->withToken($this->token)
        ->getJson("/api/v1/catalogue/images/{$this->image->id}/thumb")
        ->assertUnauthorized();
});

it('answers 404 as a problem document when the file is gone', function () {
    Storage::disk('local')->delete($this->image->thumb_path);

    $this->withToken($this->token)
        ->getJson("/api/v1/catalogue/images/{$this->image->id}/thumb")
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/problem+json');
});

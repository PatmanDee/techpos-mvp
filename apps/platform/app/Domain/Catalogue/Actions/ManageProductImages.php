<?php

namespace App\Domain\Catalogue\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Catalogue\Images\ImageProcessor;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductImage;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * PRD-01, PRD-15, ADR 0020: a product's images, up to five, in order; the
 * first is the tile image. Files are re-encoded to WebP and kept on the
 * private disk named in `pos.images.disk`. Removing an image deletes its
 * files. Every change is audited.
 */
final readonly class ManageProductImages
{
    public function __construct(
        private ImageProcessor $processor,
        private Audit $audit,
        private TenantContext $tenant,
    ) {}

    public static function disk(): Filesystem
    {
        $disk = config('pos.images.disk');

        return Storage::disk(is_string($disk) ? $disk : 'local');
    }

    public function add(Product $product, string $contents): ProductImage
    {
        $processed = $this->processor->process($contents);
        $id = (string) Str::uuid7();
        $folder = "product-images/{$product->business_id}/{$product->id}";
        $path = "{$folder}/{$id}.webp";
        $thumbPath = "{$folder}/{$id}-thumb.webp";

        self::disk()->put($path, $processed->full);
        self::disk()->put($thumbPath, $processed->thumb);

        try {
            return DB::transaction(function () use ($product, $processed, $id, $path, $thumbPath): ProductImage {
                // Serialises additions, so two uploads cannot both take the fifth place.
                Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
                $count = ProductImage::query()->where('product_id', $product->id)->count();

                if ($count >= ProductImage::MAX_PER_PRODUCT) {
                    throw ValidationException::withMessages(['image' => __('A product has up to :count images. Remove one first.', ['count' => ProductImage::MAX_PER_PRODUCT])]);
                }

                $image = new ProductImage([
                    'product_id' => $product->id,
                    'position' => $count,
                    'path' => $path,
                    'thumb_path' => $thumbPath,
                    'width' => $processed->width,
                    'height' => $processed->height,
                    'bytes' => strlen($processed->full),
                    'uploaded_by_user_id' => $this->tenant->userId(),
                ]);
                $image->id = $id;
                $image->save();

                $this->audit->record('product.image_added', $product, after: ['product' => $product->name, 'position' => $count]);

                return $image;
            });
        } catch (Throwable $e) {
            self::disk()->delete([$path, $thumbPath]);

            throw $e;
        }
    }

    public function remove(Product $product, ProductImage $image): void
    {
        DB::transaction(function () use ($product, $image): void {
            $image->delete();

            $rest = ProductImage::query()->where('product_id', $product->id)->orderBy('position')->get();

            foreach ($rest as $position => $other) {
                if ($other->position !== $position) {
                    $other->forceFill(['position' => $position])->save();
                }
            }

            if ($rest->isEmpty() && $product->tile_image) {
                $product->forceFill(['tile_image' => false])->save();
            }

            $this->audit->record('product.image_removed', $product, after: ['product' => $product->name, 'position' => $image->position]);

            DB::afterCommit(fn () => self::disk()->delete([$image->path, $image->thumb_path]));
        });
    }

    /**
     * @param  list<string>  $ids  Every image of the product, in the new order.
     */
    public function reorder(Product $product, array $ids): void
    {
        DB::transaction(function () use ($product, $ids): void {
            $images = ProductImage::query()->where('product_id', $product->id)->get()->keyBy('id');

            if (count($ids) !== $images->count() || array_diff($ids, $images->keys()->all()) !== []) {
                throw ValidationException::withMessages(['ids' => __('List every image of this product once.')]);
            }

            foreach ($ids as $position => $id) {
                $image = $images->get($id);

                if ($image !== null && $image->position !== $position) {
                    $image->forceFill(['position' => $position])->save();
                }
            }

            $this->audit->record('product.images_reordered', $product, after: ['product' => $product->name]);
        });
    }
}

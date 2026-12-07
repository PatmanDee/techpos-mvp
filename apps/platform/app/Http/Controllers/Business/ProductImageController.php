<?php

namespace App\Http\Controllers\Business;

use App\Domain\Catalogue\Actions\ManageProductImages;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductImage;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * PRD-01, PRD-15, ADR 0020: a product's images: added, served, reordered and
 * removed by people who manage the catalogue. Images are served from the
 * private disk, only inside their business.
 */
class ProductImageController extends Controller
{
    public function store(Request $request, Product $product, ManageProductImages $images): RedirectResponse
    {
        Gate::authorize('update', Product::class);

        $request->validate(
            ['image' => ['required', 'file', 'max:5120', 'mimes:jpeg,jpg,png,webp', 'mimetypes:image/jpeg,image/png,image/webp']],
            [
                'image.max' => __('Choose a photo of up to 5 MB.'),
                // PHP refused the upload before Laravel saw it (upload_max_filesize).
                'image.uploaded' => __('Choose a photo of up to 5 MB.'),
                'image.mimes' => __('Choose a JPEG, PNG or WebP photo.'),
                'image.mimetypes' => __('Choose a JPEG, PNG or WebP photo.'),
                'image.required' => __('Choose a photo.'),
                'image.file' => __('Choose a photo.'),
            ],
        );

        $file = $request->file('image');
        $contents = $file instanceof UploadedFile ? $file->get() : false;

        $images->add($product, is_string($contents) ? $contents : '');

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Image added.')]);

        return to_route('business.products.edit', $product);
    }

    public function show(Product $product, ProductImage $image, string $size): Response
    {
        Gate::authorize('viewAny', Product::class);
        abort_unless($image->product_id === $product->id, 404);

        $path = $size === 'thumb' ? $image->thumb_path : $image->path;

        return ManageProductImages::disk()->response($path, null, [
            'Content-Type' => 'image/webp',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    public function order(Request $request, Product $product, ManageProductImages $images): RedirectResponse
    {
        Gate::authorize('update', Product::class);

        $request->validate(['ids' => ['required', 'array', 'list'], 'ids.*' => ['uuid']]);

        $ids = [];
        foreach ($request->array('ids') as $id) {
            $ids[] = is_string($id) ? $id : '';
        }

        $images->reorder($product, $ids);

        return to_route('business.products.edit', $product);
    }

    public function destroy(Product $product, ProductImage $image, ManageProductImages $images): RedirectResponse
    {
        Gate::authorize('update', Product::class);
        abort_unless($image->product_id === $product->id, 404);

        $images->remove($product, $image);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Image removed.')]);

        return to_route('business.products.edit', $product);
    }
}

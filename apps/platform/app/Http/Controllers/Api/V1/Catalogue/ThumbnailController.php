<?php

namespace App\Http\Controllers\Api\V1\Catalogue;

use App\Domain\Catalogue\Actions\ManageProductImages;
use App\Domain\Catalogue\Models\ProductImage;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * PRD-15, ADR 0020, ADR 0025 slice 7: a product image's 200 px WebP
 * thumbnail, for a till's Sell tile. The till syncs only which images
 * exist; it fetches each thumbnail once with its device token and keeps
 * the file for offline use. The full-size image never goes to a till.
 *
 * The image is found through the device's business scope (another
 * business's image is a 404). The ETag follows the image's updated_at, so
 * a till that already holds this version gets a 304 and no bytes.
 */
class ThumbnailController extends Controller
{
    public function __invoke(Request $request, ProductImage $image): Response
    {
        $disk = ManageProductImages::disk();

        if (! $disk->exists($image->thumb_path)) {
            throw new NotFoundHttpException;
        }

        $response = $disk->response($image->thumb_path, null, [
            'Content-Type' => 'image/webp',
            'Cache-Control' => 'private, max-age=604800',
        ]);
        $response->setEtag(hash('xxh128', $image->id.'|'.$image->updated_at?->format('Y-m-d\TH:i:s.uP')));
        $response->isNotModified($request);

        return $response;
    }
}

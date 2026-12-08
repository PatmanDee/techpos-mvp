<?php

namespace App\Http\Controllers\Business;

use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\ProductSearch;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * ADR 0024: the navbar search's products, by name, SKU or barcode, as the
 * products list finds them (ProductSearch). Up to 8, active before
 * archived. Pages are found in the browser from the navigation, so only
 * products come from here; someone who may not manage products gets none.
 */
class SearchController extends Controller
{
    private const int LIMIT = 8;

    public function __invoke(Request $request): JsonResponse
    {
        $q = mb_substr(trim($request->string('q')->value()), 0, 64);
        $products = [];

        if ($q !== '' && Gate::allows('viewAny', Product::class)) {
            $products = ProductSearch::query($q, null, null)
                ->reorder()
                ->orderByRaw('archived_at is not null')
                ->orderBy('name')
                ->orderBy('id')
                ->with(['variants', 'images'])
                ->limit(self::LIMIT)
                ->get()
                ->map(function (Product $product): array {
                    $image = $product->images->first();

                    return [
                        'id' => $product->id,
                        'name' => $product->name,
                        'sku' => $product->variants->first()?->sku,
                        'archived' => $product->archived_at !== null,
                        'thumb_url' => $image === null ? null : route('business.products.images.show', [$product, $image, 'thumb']),
                        'url' => route('business.products.edit', $product),
                    ];
                })
                ->values()
                ->all();
        }

        return response()->json(['products' => $products])
            ->header('Cache-Control', 'no-store, private');
    }
}

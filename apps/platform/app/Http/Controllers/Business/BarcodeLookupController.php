<?php

namespace App\Http\Controllers\Business;

use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Shared\SharedCatalogue;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * MIG-01, ADR 0023: the product form asks about a barcode typed or scanned.
 * Only for people who add products.
 */
class BarcodeLookupController extends Controller
{
    public function __invoke(string $barcode, SharedCatalogue $catalogue): JsonResponse
    {
        Gate::authorize('create', Product::class);

        return response()->json($catalogue->lookUp($barcode));
    }
}

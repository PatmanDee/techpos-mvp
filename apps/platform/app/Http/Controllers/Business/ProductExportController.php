<?php

namespace App\Http\Controllers\Business;

use App\Domain\Catalogue\Import\ImportColumns;
use App\Domain\Catalogue\Import\ProductExport;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\ProductSearch;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Models\User;
use App\Policies\CataloguePolicy;
use App\Support\Http\Sorting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Spec 13.4, ADR 0024: the products the list's filters choose, in its
 * order, as a CSV with the import template's columns. Costs only for
 * people who may see them. The lines are built inside the request, while
 * the business is set, and only then written out.
 */
class ProductExportController extends Controller
{
    public function __invoke(Request $request): StreamedResponse
    {
        Gate::authorize('viewAny', Product::class);

        $business = SetTenantContext::requireMembership($request)->business;
        $user = $request->user();
        $sorting = Sorting::from($request, ProductSearch::SORTS, 'name');
        $categoryId = $request->string('category_id')->value();

        $export = new ProductExport(ImportColumns::for($business), $business->base_currency, $user instanceof User && CataloguePolicy::seesCosts($user));
        $lines = $export->lines(ProductSearch::sorted(
            ProductSearch::query($request->string('q')->value(), $categoryId === '' ? null : $categoryId, $request->boolean('archived')),
            $sorting->key,
            $sorting->descending,
        ));

        return response()->streamDownload(function () use ($lines): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            foreach ($lines as $line) {
                fputcsv($out, $line, ',', '"', '');
            }

            fclose($out);
        }, 'products-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}

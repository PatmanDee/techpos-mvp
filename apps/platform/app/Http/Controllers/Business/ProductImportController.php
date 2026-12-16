<?php

namespace App\Http\Controllers\Business;

use App\Domain\Catalogue\Actions\ImportProducts;
use App\Domain\Catalogue\Import\CsvFile;
use App\Domain\Catalogue\Import\ImportColumns;
use App\Domain\Catalogue\Import\ImportFiles;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductImport;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Http\Requests\Business\ProductImportRequest;
use App\Models\User;
use App\Policies\CataloguePolicy;
use App\Support\Http\Pagination;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * MIG-03, ADR 0022: importing products from a CSV file. Uploading stores
 * the file and shows a preview; importing saves the good rows once; the bad
 * rows download as a CSV to fix.
 */
class ProductImportController extends Controller
{
    public const int PER_PAGE = 10;

    public function index(Request $request): Response
    {
        $this->authorizeImport();

        $business = SetTenantContext::requireMembership($request)->business;

        $page = Pagination::query(ProductImport::query()->latest('created_at')->latest('id'), Pagination::perPage($request, self::PER_PAGE));

        return Inertia::render('business/products/import', [
            'imports' => array_values($page->getCollection()
                ->map(fn (ProductImport $import): array => $this->summary($import))->all()),
            'pagination' => Pagination::props($page),
            'columns' => ImportColumns::for($business)->template(),
            'maxRows' => ImportProducts::MAX_ROWS,
        ]);
    }

    public function template(Request $request): StreamedResponse
    {
        $this->authorizeImport();

        $header = ImportColumns::for(SetTenantContext::requireMembership($request)->business)->template();

        return self::csv('products-template.csv', [$header]);
    }

    public function store(ProductImportRequest $request, ImportProducts $importer): RedirectResponse
    {
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);

        $contents = (string) file_get_contents($file->getRealPath());
        $import = ProductImport::query()->create([
            'file_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'status' => ProductImport::PREVIEWED,
            'created_by_user_id' => $request->user()?->getAuthIdentifier(),
        ]);
        $path = 'product-imports/'.$import->business_id.'/'.$import->id.'.csv';
        ImportFiles::disk()->put($path, $contents);

        $result = $importer->run($import, $contents, false, $this->mayChangeCosts($request));
        $import->forceFill([
            'path' => $path,
            'rows' => $result->counts()['rows'],
            'results' => $result->toArray($this->cellsByLine($contents)),
        ])->save();

        return to_route('business.products.import.show', $import);
    }

    public function show(ProductImport $import): Response
    {
        $this->authorizeImport();

        $results = $import->results ?? [];
        unset($results['bad'], $results['header']);

        return Inertia::render('business/products/import-show', [
            'import' => $this->summary($import),
            'results' => $results,
            'maxRows' => ImportProducts::MAX_ROWS,
        ]);
    }

    public function update(Request $request, ProductImport $import, ImportProducts $importer): RedirectResponse
    {
        $this->authorizeImport();

        $contents = $import->status === ProductImport::PREVIEWED && $import->path !== null
            ? ImportFiles::disk()->get($import->path)
            : null;

        if ($contents === null) {
            throw ValidationException::withMessages(['import' => $import->status === ProductImport::IMPORTED
                ? __('This file has already been imported.')
                : __('This upload has expired. Upload the file again.')]);
        }

        $result = $importer->run($import, $contents, true, $this->mayChangeCosts($request));
        $deleted = ImportFiles::delete($import->path);
        $import->forceFill([
            'status' => ProductImport::IMPORTED,
            'path' => $deleted ? null : $import->path,
            'imported_at' => now(),
            'results' => $result->toArray($this->cellsByLine($contents)),
        ])->save();

        $counts = $result->counts();
        Inertia::flash('toast', ['type' => $counts['errors'] > 0 ? 'warning' : 'success', 'message' => __('Imported: :created added, :updated changed, :errors with errors.', [
            'created' => $counts['created'],
            'updated' => $counts['updated'],
            'errors' => $counts['errors'],
        ])]);

        return to_route('business.products.import.show', $import);
    }

    /**
     * The bad rows as they were, with their row number and error first.
     */
    public function errors(ProductImport $import): StreamedResponse
    {
        $this->authorizeImport();

        $results = $import->results ?? [];
        $lines = [['Row', 'Error', ...self::texts($results['header'] ?? null)]];

        foreach (is_array($results['bad'] ?? null) ? $results['bad'] : [] as $bad) {
            if (is_array($bad)) {
                $line = $bad['line'] ?? null;
                $error = $bad['error'] ?? null;
                $lines[] = [is_int($line) ? (string) $line : '', is_string($error) ? $error : '', ...self::texts($bad['cells'] ?? null)];
            }
        }

        $name = pathinfo($import->file_name, PATHINFO_FILENAME);

        return self::csv(($name === '' ? 'products' : $name).'-errors.csv', $lines);
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(ProductImport $import): array
    {
        $counts = is_array($import->results['counts'] ?? null) ? $import->results['counts'] : null;

        return [
            'id' => $import->id,
            'file_name' => $import->file_name,
            'status' => $import->status,
            'rows' => $import->rows,
            'counts' => $counts,
            'created_at' => $import->created_at?->toIso8601String(),
            'imported_at' => $import->imported_at?->toIso8601String(),
        ];
    }

    /**
     * Each row's cells by its row number, for the error file.
     *
     * @return array<int, list<string>>
     */
    private function cellsByLine(string $contents): array
    {
        $cells = [];

        foreach (CsvFile::read($contents)->rows as $row) {
            $cells[$row['line']] = $row['cells'];
        }

        return $cells;
    }

    /**
     * Stored cells back as strings.
     *
     * @return list<string>
     */
    private static function texts(mixed $cells): array
    {
        $texts = [];

        foreach (is_array($cells) ? $cells : [] as $cell) {
            $texts[] = is_string($cell) ? $cell : '';
        }

        return $texts;
    }

    private function authorizeImport(): void
    {
        Gate::authorize('create', Product::class);
        Gate::authorize('update', Product::class);
    }

    private function mayChangeCosts(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User && CataloguePolicy::seesCosts($user);
    }

    /**
     * @param  list<list<string>>  $lines
     */
    private static function csv(string $name, array $lines): StreamedResponse
    {
        return response()->streamDownload(function () use ($lines): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            foreach ($lines as $line) {
                fputcsv($out, $line, ',', '"', '');
            }

            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}

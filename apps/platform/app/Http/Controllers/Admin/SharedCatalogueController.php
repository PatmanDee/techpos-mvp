<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Catalogue\Barcode;
use App\Domain\Catalogue\Shared\Actions\ImportSharedProducts;
use App\Domain\Catalogue\Shared\Actions\ReviewSharedProduct;
use App\Domain\Catalogue\Shared\Models\SharedProduct;
use App\Domain\Catalogue\Shared\SharedProductStatus;
use App\Domain\Catalogue\Shared\SuggestionReview;
use App\Http\Controllers\Admin\Concerns\ActsAsOperator;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SharedCatalogueImportRequest;
use App\Http\Requests\Admin\SharedProductRequest;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * MIG-01, ADR 0023 (spec 5.1, shared catalogue moderation): the shared
 * barcode catalogue in the console. Its entries, the barcodes businesses
 * suggested that have none yet, each barcode's page with who suggested
 * what, and the operators' CSV upload.
 */
class SharedCatalogueController extends Controller
{
    use ActsAsOperator;

    private const int PER_PAGE = 50;

    public function index(Request $request, SuggestionReview $suggestions): Response
    {
        $this->operator($request);

        $q = trim($request->string('q')->value());
        $status = $request->enum('status', SharedProductStatus::class);

        $entries = SharedProduct::query()
            ->when($q !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('barcode', 'like', addcslashes($q, '%_\\').'%')
                ->orWhere('name', 'ilike', '%'.addcslashes($q, '%_\\').'%')
                ->orWhere('brand', 'ilike', '%'.addcslashes($q, '%_\\').'%')))
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->select('catalogue_products.*')
            ->selectSub(fn (Builder $sub) => $sub->from('catalogue_suggestions')->selectRaw('count(*)')->whereColumn('catalogue_suggestions.barcode', 'catalogue_products.barcode'), 'businesses')
            ->orderBy('name')
            ->orderBy('barcode')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('admin/catalogue/index', [
            'entries' => array_values(array_map(fn (SharedProduct $entry): array => [
                'barcode' => $entry->barcode,
                'name' => $entry->name,
                'brand' => $entry->brand,
                'size' => $entry->size,
                'category_name' => $entry->category_name,
                'status' => $entry->status->value,
                'source' => $entry->source->value,
                'businesses' => is_numeric($entry->getAttribute('businesses')) ? (int) $entry->getAttribute('businesses') : 0,
            ], $entries->items())),
            'pagination' => self::pagination($entries->currentPage(), $entries->lastPage(), $entries->total()),
            'filters' => ['q' => $q, 'status' => $status?->value],
            'suggestionsWaiting' => $suggestions->waitingCount(),
            'importResult' => $request->session()->get('catalogueImport'),
            'maxRows' => config()->integer('pos.shared_catalogue.import_max_rows'),
        ]);
    }

    public function suggestions(Request $request, SuggestionReview $suggestions): Response
    {
        $this->operator($request);

        $page = $suggestions->waiting(self::PER_PAGE);

        return Inertia::render('admin/catalogue/suggestions', [
            'suggestions' => array_values($page->items()),
            'pagination' => self::pagination($page->currentPage(), $page->lastPage(), $page->total()),
            'agreement' => config()->integer('pos.shared_catalogue.agreement'),
        ]);
    }

    public function show(Request $request, string $barcode, SuggestionReview $suggestions): Response
    {
        $this->operator($request);
        $this->shareable($barcode);

        $entry = SharedProduct::query()->where('barcode', $barcode)->first();
        $names = $suggestions->names($barcode);

        return Inertia::render('admin/catalogue/show', [
            'barcode' => $barcode,
            'entry' => $entry === null ? null : [
                'name' => $entry->name,
                'brand' => $entry->brand,
                'size' => $entry->size,
                'category_name' => $entry->category_name,
                'status' => $entry->status->value,
                'source' => $entry->source->value,
                'reviewed_at' => $entry->reviewed_at?->toIso8601String(),
                'prefill' => $entry->prefillName(),
            ],
            'suggestions' => $suggestions->forBarcode($barcode),
            'names' => $names,
            'suggestedName' => $names[0]['name'] ?? null,
        ]);
    }

    public function update(SharedProductRequest $request, string $barcode, ReviewSharedProduct $review): RedirectResponse
    {
        $this->shareable($barcode);

        $review->publish(
            $this->operator($request),
            $barcode,
            (string) $request->text('name'),
            $request->text('brand'),
            $request->text('size'),
            $request->text('category_name'),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Published.')]);

        return to_route('admin.catalogue.show', $barcode);
    }

    public function reject(Request $request, string $barcode, ReviewSharedProduct $review): RedirectResponse
    {
        $this->shareable($barcode);

        $review->reject($this->operator($request), $barcode);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Rejected.')]);

        return to_route('admin.catalogue.show', $barcode);
    }

    public function import(SharedCatalogueImportRequest $request, ImportSharedProducts $importer): RedirectResponse
    {
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);

        $result = $importer->handle($this->operator($request), $file->getClientOriginalName(), (string) file_get_contents($file->getRealPath()));

        return to_route('admin.catalogue.index')->with('catalogueImport', $result);
    }

    public function template(Request $request): StreamedResponse
    {
        $this->operator($request);

        return response()->streamDownload(function (): void {
            echo "Barcode,Name,Brand,Size,Category\n";
        }, 'catalogue-template.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function shareable(string $barcode): void
    {
        abort_unless(Barcode::isShareable($barcode), 404);
    }

    /**
     * @return array{page: int, last_page: int, total: int}
     */
    private static function pagination(int $page, int $lastPage, int $total): array
    {
        return ['page' => $page, 'last_page' => $lastPage, 'total' => $total];
    }
}

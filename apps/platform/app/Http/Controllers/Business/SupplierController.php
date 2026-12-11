<?php

namespace App\Http\Controllers\Business;

use App\Domain\Purchasing\Actions\ManageSuppliers;
use App\Domain\Purchasing\Models\Supplier;
use App\Http\Controllers\Controller;
use App\Http\Requests\Business\SupplierRequest;
use App\Support\Http\Pagination;
use App\Support\Http\Sorting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * SUP-01, ADR 0028: suppliers in the back office. The list (25 to a page,
 * active or archived, searchable), the form, and archive and restore. The
 * goods received form can add a supplier and come back to it.
 */
class SupplierController extends Controller
{
    public const int PER_PAGE = 25;

    private const array SORTS = ['name', 'terms_days', 'created_at'];

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Supplier::class);

        $archived = $request->string('status')->value() === 'archived';
        $q = trim($request->string('q')->value());
        $sorting = Sorting::from($request, self::SORTS, 'name');

        $query = Supplier::query()
            ->when($archived, fn ($query) => $query->whereNotNull('archived_at'), fn ($query) => $query->whereNull('archived_at'))
            ->when($q !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('name', 'ilike', '%'.addcslashes($q, '%_\\').'%')
                ->orWhere('contact_name', 'ilike', '%'.addcslashes($q, '%_\\').'%')))
            ->orderBy($sorting->key, $sorting->direction())
            ->orderBy('id');

        $page = Pagination::query($query, Pagination::perPage($request, self::PER_PAGE));

        return Inertia::render('business/suppliers/index', [
            'suppliers' => array_values($page->getCollection()->map(fn (Supplier $supplier): array => [
                'id' => $supplier->id,
                'name' => $supplier->name,
                'contact_name' => $supplier->contact_name,
                'phone' => $supplier->phone,
                'whatsapp' => $supplier->whatsapp,
                'email' => $supplier->email,
                'terms_days' => $supplier->terms_days,
                'currency' => $supplier->currency,
                'archived' => $supplier->archived_at !== null,
            ])->all()),
            'pagination' => Pagination::props($page),
            'filters' => ['status' => $archived ? 'archived' : 'active', 'q' => $q === '' ? null : $q],
            'sort' => $sorting->props(),
            'counts' => [
                'active' => Supplier::query()->whereNull('archived_at')->count(),
                'archived' => Supplier::query()->whereNotNull('archived_at')->count(),
            ],
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('manage', Supplier::class);

        return $this->form(null);
    }

    public function store(SupplierRequest $request, ManageSuppliers $suppliers): RedirectResponse
    {
        $supplier = $suppliers->create($request->toData());

        if ($request->boolean('from_receipt')) {
            Inertia::flash('created_supplier', ['id' => $supplier->id, 'name' => $supplier->name, 'currency' => $supplier->currency]);

            return back();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Supplier added.')]);

        return to_route('business.suppliers.index');
    }

    public function edit(Supplier $supplier): Response
    {
        Gate::authorize('manage', Supplier::class);

        return $this->form($supplier);
    }

    public function update(SupplierRequest $request, Supplier $supplier, ManageSuppliers $suppliers): RedirectResponse
    {
        $suppliers->update($supplier, $request->toData());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Supplier saved.')]);

        return to_route('business.suppliers.index');
    }

    public function archive(Supplier $supplier, ManageSuppliers $suppliers): RedirectResponse
    {
        Gate::authorize('manage', Supplier::class);

        $suppliers->archive($supplier);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Supplier archived.')]);

        return back();
    }

    public function restore(Supplier $supplier, ManageSuppliers $suppliers): RedirectResponse
    {
        Gate::authorize('manage', Supplier::class);

        $suppliers->restore($supplier);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Supplier restored.')]);

        return back();
    }

    private function form(?Supplier $supplier): Response
    {
        return Inertia::render('business/suppliers/form', [
            'supplier' => $supplier === null ? null : [
                'id' => $supplier->id,
                'name' => $supplier->name,
                'contact_name' => $supplier->contact_name,
                'phone' => $supplier->phone,
                'whatsapp' => $supplier->whatsapp,
                'email' => $supplier->email,
                'address' => $supplier->address,
                'terms_days' => $supplier->terms_days === null ? null : (string) $supplier->terms_days,
                'currency' => $supplier->currency,
                'vat_number' => $supplier->vat_number,
                'note' => $supplier->note,
                'archived' => $supplier->archived_at !== null,
            ],
            'currencies' => SupplierRequest::currencies(),
        ]);
    }
}

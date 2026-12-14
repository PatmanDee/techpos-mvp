<?php

namespace App\Http\Controllers\Business;

use App\Domain\Credit\Actions\ImportOpeningBalances;
use App\Domain\Credit\Models\AccountEntry;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Http\Requests\Business\Credit\OpeningImportRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CRD-07, MIG-07, ADR 0033 part 10: opening balances from the paper credit
 * book, as a CSV file: the page, its template and the import.
 */
class CreditImportController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('manage', AccountEntry::class);

        return Inertia::render('business/credit-book/import', ['max_rows' => ImportOpeningBalances::MAX_ROWS]);
    }

    public function template(): StreamedResponse
    {
        Gate::authorize('manage', AccountEntry::class);

        return response()->streamDownload(function (): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            fputcsv($out, ['Phone', 'Name', 'Owed', 'Date', 'Currency', 'Limit', 'Days to pay'], ',', '"', '');
            fputcsv($out, ['+263772123456', 'Rudo Chikwanha', '35.00', '2026-11-01', 'USD', '50.00', '30'], ',', '"', '');
            fclose($out);
        }, 'opening-balances.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function store(OpeningImportRequest $request, ImportOpeningBalances $import): RedirectResponse
    {
        $count = $import->handle($request->csv(), SetTenantContext::membership($request)?->id);
        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice('backoffice.credit.import.imported', $count, ['count' => $count])]);

        return to_route('business.credit-book.index');
    }
}

<?php

namespace App\Http\Controllers\Business;

use App\Domain\Credit\CreditAging;
use App\Domain\Credit\Models\AccountEntry;
use App\Domain\Customers\Models\Customer;
use App\Http\Controllers\Controller;
use App\Support\Http\Pagination;
use App\Support\Translation;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CRD-06, ADR 0033 part 7: the credit book report, what every customer
 * owes by age as at the end of any Harare day, on screen and as CSV.
 */
class CreditBookController extends Controller
{
    private const int PER_PAGE = 50;

    private const array AGES = ['days_0_30', 'days_31_60', 'days_61_90', 'days_90_plus', 'overdue'];

    public function index(Request $request, CreditAging $aging): Response
    {
        Gate::authorize('viewAny', AccountEntry::class);
        $day = $this->day($request);
        $report = $aging->asAt($day);
        $page = Pagination::items($report['customers'], Pagination::perPage($request, self::PER_PAGE), $request);

        return Inertia::render('business/credit-book/index', [
            'as_at' => $day->format('Y-m-d'),
            'totals' => array_map(fn (array $total): array => [
                'currency' => $total['currency'],
                'owed' => self::money($total['owed']),
                'in_credit' => self::money($total['in_credit']),
                ...self::ages($total),
                'customers' => $total['customers'],
            ], $report['totals']),
            'customers' => [
                'data' => array_values(array_map(fn (array $customer): array => [
                    'id' => $customer['id'],
                    'name' => $customer['name'],
                    'balance' => self::money($customer['balance']),
                    ...self::ages($customer),
                    'unapplied' => self::money($customer['unapplied']),
                    'over_limit' => $customer['over_limit'],
                ], $page->items())),
                'pagination' => Pagination::props($page),
            ],
            'can_open' => Gate::allows('viewAny', Customer::class),
            'can_import' => Gate::allows('manage', AccountEntry::class),
        ]);
    }

    public function export(Request $request, CreditAging $aging): StreamedResponse
    {
        Gate::authorize('viewAny', AccountEntry::class);
        $day = $this->day($request);
        $report = $aging->asAt($day);
        $erased = Translation::line('backoffice.credit_book.erased');
        $header = array_map(fn (string $column): string => Translation::line('backoffice.credit_book.csv.'.$column), ['customer', 'phone', 'currency', 'balance', ...self::AGES]);

        return response()->streamDownload(function () use ($report, $erased, $header): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            fputcsv($out, $header, ',', '"', '');

            foreach ($report['customers'] as $customer) {
                fputcsv($out, [
                    self::cell($customer['name'] === '' ? $erased : $customer['name']),
                    $customer['phone'] ?? '',
                    $customer['currency'],
                    (string) $customer['balance']->getAmount(),
                    ...array_map(fn (string $age): string => (string) $customer[$age]->getAmount(), self::AGES),
                ], ',', '"', '');
            }

            fclose($out);
        }, 'credit-book-'.$day->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function day(Request $request): CarbonImmutable
    {
        $request->validate(
            ['as_at' => ['nullable', 'date_format:Y-m-d']],
            ['as_at.date_format' => Translation::line('backoffice.credit_book.errors.as_at')],
        );
        $asked = $request->string('as_at')->value();
        $today = CarbonImmutable::now(CreditAging::ZONE)->startOfDay();

        return $asked === '' ? $today : CarbonImmutable::createFromFormat('Y-m-d', $asked, CreditAging::ZONE)?->startOfDay() ?? $today;
    }

    /**
     * @param  array{days_0_30: Money, days_31_60: Money, days_61_90: Money, days_90_plus: Money, overdue: Money}  $row
     * @return array<string, array{currency: string, minor: int, amount: string}>
     */
    private static function ages(array $row): array
    {
        $ages = [];

        foreach (self::AGES as $age) {
            $ages[$age] = self::money($row[$age]);
        }

        return $ages;
    }

    /**
     * A name a spreadsheet would read as a formula is kept as text.
     */
    private static function cell(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }

    /**
     * @return array{currency: string, minor: int, amount: string}
     */
    private static function money(Money $money): array
    {
        return [
            'currency' => $money->getCurrency()->getCurrencyCode(),
            'minor' => $money->getMinorAmount()->toInt(),
            'amount' => (string) $money->getAmount(),
        ];
    }
}

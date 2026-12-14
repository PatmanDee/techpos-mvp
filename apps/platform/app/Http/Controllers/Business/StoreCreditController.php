<?php

namespace App\Http\Controllers\Business;

use App\Domain\Customers\Models\Customer;
use App\Domain\Wallet\Models\WalletEntry;
use App\Domain\Wallet\WalletLiability;
use App\Http\Controllers\Controller;
use App\Support\Http\Pagination;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * WAL-05, ADR 0032 part 6: the store credit liability report, as at the end
 * of any Harare day, on screen and as CSV.
 */
class StoreCreditController extends Controller
{
    private const int PER_PAGE = 50;

    public function index(Request $request, WalletLiability $liability): Response
    {
        Gate::authorize('viewAny', WalletEntry::class);
        $day = $this->day($request);
        $report = $liability->asAt($day);
        $page = Pagination::items($report['customers'], Pagination::perPage($request, self::PER_PAGE), $request);

        return Inertia::render('business/store-credit/index', [
            'as_at' => $day->format('Y-m-d'),
            'totals' => array_map(fn (array $total): array => [
                'currency' => $total['currency'],
                'owed' => self::money($total['owed']),
                'overdrawn' => self::money($total['overdrawn']),
                'customers' => $total['customers'],
            ], $report['totals']),
            'customers' => [
                'data' => array_values(array_map(fn (array $customer): array => [
                    'id' => $customer['id'],
                    'name' => $customer['name'],
                    'balances' => array_map(self::money(...), $customer['balances']),
                ], $page->items())),
                'pagination' => Pagination::props($page),
            ],
            'can_open' => Gate::allows('viewAny', Customer::class),
        ]);
    }

    public function export(Request $request, WalletLiability $liability): StreamedResponse
    {
        Gate::authorize('viewAny', WalletEntry::class);
        $day = $this->day($request);
        $report = $liability->asAt($day);
        $erased = self::line('backoffice.store_credit.erased');

        return response()->streamDownload(function () use ($report, $erased): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            fputcsv($out, [
                self::line('backoffice.store_credit.csv.customer'),
                self::line('backoffice.store_credit.csv.phone'),
                self::line('backoffice.store_credit.csv.currency'),
                self::line('backoffice.store_credit.csv.balance'),
            ], ',', '"', '');

            foreach ($report['customers'] as $customer) {
                foreach ($customer['balances'] as $balance) {
                    fputcsv($out, [
                        self::cell($customer['name'] === '' ? $erased : $customer['name']),
                        $customer['phone'] ?? '',
                        $balance->getCurrency()->getCurrencyCode(),
                        (string) $balance->getAmount(),
                    ], ',', '"', '');
                }
            }

            fclose($out);
        }, 'store-credit-'.$day->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function day(Request $request): CarbonImmutable
    {
        $request->validate(
            ['as_at' => ['nullable', 'date_format:Y-m-d']],
            ['as_at.date_format' => self::line('backoffice.store_credit.errors.as_at')],
        );
        $asked = $request->string('as_at')->value();

        return $asked === ''
            ? CarbonImmutable::now(WalletLiability::ZONE)->startOfDay()
            : CarbonImmutable::createFromFormat('Y-m-d', $asked, WalletLiability::ZONE)?->startOfDay() ?? CarbonImmutable::now(WalletLiability::ZONE)->startOfDay();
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

    private static function line(string $key): string
    {
        $line = __($key);

        return is_string($line) ? $line : $key;
    }
}

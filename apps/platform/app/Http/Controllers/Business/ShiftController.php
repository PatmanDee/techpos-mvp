<?php

namespace App\Http\Controllers\Business;

use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Models\Membership;
use App\Domain\Payments\PaymentMethodKey;
use App\Domain\Shifts\Actions\CloseShiftFromOffice;
use App\Domain\Shifts\Models\Shift;
use App\Domain\Shifts\Models\ShiftResult;
use App\Domain\Shifts\ShiftList;
use App\Domain\Shifts\ShiftSummary;
use App\Domain\Tax\TaxRates;
use App\Domain\Tenancy\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Http\Requests\Business\Shifts\CloseShiftRequest;
use App\Http\Requests\Business\Shifts\ListShiftsRequest;
use App\Support\Http\Pagination;
use App\Support\Translation;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * SHF-07, SHF-08, SHF-09, ADR 0034: Sales ▸ Shifts. The list with its
 * filters and CSV, one shift's summary, and closing a shift from the office.
 */
class ShiftController extends Controller
{
    private const int PER_PAGE = 25;

    public function index(ListShiftsRequest $request, ShiftList $list): Response
    {
        $filters = $request->filters();
        $page = Pagination::query($list->query($filters), Pagination::perPage($request, self::PER_PAGE));
        $shifts = array_values($page->items());
        $results = $list->results(array_map(fn (Shift $shift): string => $shift->id, $shifts));
        $now = CarbonImmutable::now();

        return Inertia::render('business/shifts/index', [
            'shifts' => [
                'data' => array_map(function (Shift $shift) use ($results, $now): array {
                    $status = ShiftList::status($shift);
                    $rows = array_map(fn (ShiftResult $r): array => [
                        'currency' => $r->currency,
                        'expected' => ShiftList::amount($r->expected_minor, $r->currency),
                        'counted' => ShiftList::amount($r->counted_minor, $r->currency),
                        'variance' => ShiftList::amount($r->variance_minor, $r->currency),
                        'over' => $r->over_threshold,
                    ], $results[$shift->id] ?? []);

                    return [
                        'id' => $shift->id,
                        'shop' => self::text($shift->getAttribute('store_name')),
                        'till' => self::text($shift->getAttribute('device_name')),
                        'opened_by' => self::text($shift->getAttribute('opened_by_name')),
                        'opened_at' => self::time($shift->device_created_at),
                        'closed_at' => self::time(self::closedAt($shift)),
                        'status' => $status,
                        'results' => $rows,
                        'over' => in_array(true, array_column($rows, 'over'), true),
                        'open_days' => $status === 'open' ? (int) floor($shift->device_created_at->diffInDays($now)) : null,
                    ];
                }, $shifts),
                'pagination' => Pagination::props($page),
            ],
            'filters' => $filters->toQuery(),
            'options' => [
                'stores' => Store::query()->orderBy('name')->get(['id', 'name'])->map(fn (Store $s): array => ['id' => $s->id, 'name' => $s->name])->all(),
                'devices' => Device::query()->orderBy('name')->get(['id', 'name'])->map(fn (Device $d): array => ['id' => $d->id, 'name' => $d->name])->all(),
                'cashiers' => Membership::query()->orderBy('display_name')->get(['id', 'display_name'])->map(fn (Membership $m): array => ['id' => $m->id, 'name' => $m->display_name])->all(),
            ],
            'can_close' => Gate::allows('close', Shift::class),
        ]);
    }

    public function export(ListShiftsRequest $request, ShiftList $list): StreamedResponse
    {
        $shifts = $list->query($request->filters())->get();
        $results = $list->results(array_values($shifts->map(fn (Shift $shift): string => $shift->id)->all()));
        $header = array_map(fn (string $column): string => Translation::line('backoffice.shifts.csv.'.$column), [
            'shop', 'till', 'opened_by', 'opened', 'closed', 'status', 'currency', 'float', 'expected', 'counted', 'difference', 'over',
        ]);
        $yes = Translation::line('backoffice.shifts.csv.yes');
        $no = Translation::line('backoffice.shifts.csv.no');

        return response()->streamDownload(function () use ($shifts, $results, $header, $yes, $no): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            fputcsv($out, $header, ',', '"', '');

            foreach ($shifts as $shift) {
                $start = [
                    self::cell(self::text($shift->getAttribute('store_name'))),
                    self::cell(self::text($shift->getAttribute('device_name'))),
                    self::cell(self::text($shift->getAttribute('opened_by_name'))),
                    self::time($shift->device_created_at) ?? '',
                    self::time(self::closedAt($shift)) ?? '',
                    Translation::line('backoffice.shifts.statuses.'.ShiftList::status($shift)),
                ];

                foreach ($results[$shift->id] ?? [null] as $r) {
                    fputcsv($out, $r === null ? [...$start, '', '', '', '', '', ''] : [
                        ...$start,
                        $r->currency,
                        ShiftList::amount($r->float_minor, $r->currency),
                        ShiftList::amount($r->expected_minor, $r->currency),
                        ShiftList::amount($r->counted_minor, $r->currency),
                        ShiftList::amount($r->variance_minor, $r->currency),
                        $r->over_threshold ? $yes : $no,
                    ], ',', '"', '');
                }
            }

            fclose($out);
        }, 'shifts.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function show(string $shift, ShiftSummary $summary): Response
    {
        Gate::authorize('view', Shift::class);

        return Inertia::render('business/shifts/show', [
            'summary' => $summary->of($shift),
            'method_labels' => array_combine(
                array_map(fn (PaymentMethodKey $key): string => $key->value, PaymentMethodKey::cases()),
                PaymentMethodKey::labels(),
            ),
            'can_close' => Gate::allows('close', Shift::class),
        ]);
    }

    public function close(CloseShiftRequest $request, string $shift, CloseShiftFromOffice $close): RedirectResponse
    {
        $model = Shift::query()->findOrFail($shift);
        $close->handle($model, $request->string('reason')->value(), SetTenantContext::membership($request)?->id);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('backoffice.shifts.closed')]);

        return to_route('business.shifts.show', $model->id);
    }

    private static function closedAt(Shift $shift): ?CarbonImmutable
    {
        $at = $shift->getAttribute('closed_at');

        return is_string($at) ? CarbonImmutable::parse($at) : null;
    }

    private static function time(?\DateTimeInterface $at): ?string
    {
        return $at === null ? null : CarbonImmutable::instance($at)->setTimezone(TaxRates::TIMEZONE)->format('Y-m-d H:i');
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * A name a spreadsheet would read as a formula is kept as text.
     */
    private static function cell(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }
}

<?php

namespace App\Domain\Shifts;

use App\Domain\Cash\Models\CashMovement;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\SystemRole;
use App\Domain\Messaging\WaLinkMessageSender;
use App\Domain\Money\CashUp;
use App\Domain\Money\Settlement\PayoutKind;
use App\Domain\Money\Settlement\TenderKind;
use App\Domain\Payments\PaymentChecking;
use App\Domain\Payments\PaymentCheckList;
use App\Domain\Shifts\Data\ShiftFilters;
use App\Domain\Shifts\Models\CashEvent;
use App\Domain\Shifts\Models\Shift;
use App\Domain\Shifts\Models\ShiftCount;
use App\Domain\Shifts\Models\ShiftFlag;
use App\Domain\Shifts\Models\ShiftResult;
use App\Domain\Tax\TaxRates;
use App\Domain\Tenancy\Models\BusinessCurrency;
use App\Support\Translation;
use Brick\Money\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * A shift's summary (SHF-08, SHF-09, ADR 0034), as the back office shows,
 * prints and sends it. Per currency, never converted:
 *
 *   float + cash sales + pay-ins + cash account payments
 *   - cash refunds - voids - pay-outs - drops = expected; counted; difference
 *
 * Then the other ways of paying per method and currency, electronic ones
 * marked as not yet checked with the provider, or split by result where the
 * business checks them (SHF-09, ADR 0036), the numbers of sales, refunds, voids and no-sale openings, the
 * sales per cashier, the cash events and any flags. An open shift shows
 * what should be in the drawer now, and nothing counted.
 */
final readonly class ShiftSummary
{
    /** cash_movements.reason, in the order the summary lists them. */
    private const array REASONS = [
        'sales' => 'sale', 'refunds' => 'refund', 'voids' => 'void',
        'pay_ins' => 'pay_in', 'pay_outs' => 'pay_out', 'drops' => 'drop', 'account_payments' => 'account_payment',
    ];

    public function __construct(private ShiftList $list, private ShiftCash $cash, private PaymentCheckList $checks, private PaymentChecking $checking) {}

    /**
     * @return array<string, mixed>
     */
    public function of(string $shiftId): array
    {
        $shift = $this->list->query(new ShiftFilters)->whereKey($shiftId)->firstOrFail();
        $status = ShiftList::status($shift);
        $results = [];

        foreach (ShiftResult::query()->where('shift_id', $shift->id)->get() as $result) {
            $results[$result->currency] = $result;
        }

        $close = ShiftCount::query()->where('shift_id', $shift->id)->whereIn('kind', [CountKind::Close->value, CountKind::OfficeClose->value])
            ->orderBy('device_created_at')->first();

        $cash = $this->cash($shift, $results);
        $events = CashEvent::query()->where('shift_id', $shift->id)->orderBy('device_created_at')->orderBy('id')->get();
        $names = $this->names([
            $shift->opened_by_membership_id, $close?->membership_id, $close?->approved_by_membership_id,
            ...$events->map(fn (CashEvent $e): ?string => $e->membership_id)->all(),
        ]);

        $summary = [
            'id' => $shift->id,
            'status' => $status,
            'shop' => self::string($shift->getAttribute('store_name')),
            'till' => self::string($shift->getAttribute('device_name')),
            'opened_by' => $names[$shift->opened_by_membership_id ?? ''] ?? null,
            'opened_at' => self::time($shift->device_created_at),
            'closed_by' => $names[$close->membership_id ?? ''] ?? null,
            'closed_at' => $close === null ? null : self::time($close->device_created_at),
            'cash' => $cash,
            'approval' => $close?->reason === null ? null : [
                'by' => $names[$close->approved_by_membership_id ?? ''] ?? null,
                'reason' => $close->reason,
            ],
            'methods' => $this->methods($shift),
            'counts' => [
                'sales' => DB::table('sales')->where('shift_id', $shift->id)->count(),
                'refunds' => DB::table('refunds')->where('shift_id', $shift->id)->count(),
                'voids' => DB::table('sale_voids')->where('shift_id', $shift->id)->count(),
                'no_sales' => $events->filter(fn (CashEvent $e): bool => $e->kind === CashEventKind::NoSale)->count(),
            ],
            'cashiers' => $this->cashiers($shift->id),
            'events' => $events->map(fn (CashEvent $e): array => [
                'id' => $e->id,
                'at' => self::time($e->device_created_at),
                'kind' => $e->kind->value,
                'currency' => $e->currency,
                'amount' => $e->currency === null || $e->amount_minor === null ? null : ShiftList::amount($e->amount_minor, $e->currency),
                'reason' => $e->reason?->value,
                'note' => $e->note,
                'by' => $names[$e->membership_id ?? ''] ?? null,
            ])->values()->all(),
            'flags' => ShiftFlag::query()->where('shift_id', $shift->id)->orderBy('created_at')->get()
                ->map(fn (ShiftFlag $f): string => $f->reason->value)->unique()->values()->all(),
        ];

        $summary['whatsapp'] = $this->whatsapp($summary);

        return $summary;
    }

    /**
     * @param  array<string, ShiftResult>  $results
     * @return list<array<string, mixed>>
     */
    private function cash(Shift $shift, array $results): array
    {
        $float = self::byCode($this->cash->float($shift->id));
        $expected = self::byCode($this->cash->expected($shift->id));
        /** @var array<string, array<string, int>> $moved */
        $moved = [];

        foreach (CashMovement::query()->where('shift_id', $shift->id)->selectRaw('reason, currency, sum(amount_minor)::bigint as total')->groupBy('reason', 'currency')->get() as $row) {
            $moved[self::string($row->getAttribute('reason'))][$row->currency] = self::int($row->getAttribute('total'));
        }

        $thresholds = BusinessCurrency::query()->get()->keyBy('currency');
        $codes = array_unique([...array_keys($float), ...array_keys($expected), ...array_keys($results)]);
        sort($codes);

        return array_map(function (string $code) use ($float, $expected, $moved, $results, $thresholds): array {
            $result = $results[$code] ?? null;
            $currency = $thresholds->get($code);
            $threshold = $result->threshold_minor
                ?? ($currency instanceof BusinessCurrency ? CashDefaults::threshold($currency) : CashDefaults::thresholdFor($code));
            $row = ['currency' => $code, 'float' => ShiftList::amount($float[$code] ?? 0, $code)];

            foreach (self::REASONS as $key => $reason) {
                $row[$key] = ShiftList::amount($moved[$reason][$code] ?? 0, $code);
            }

            return $row + [
                'expected' => ShiftList::amount($result === null ? ($expected[$code] ?? 0) : $result->expected_minor, $code),
                'counted' => $result === null ? null : ShiftList::amount($result->counted_minor, $code),
                'variance' => $result === null ? null : ShiftList::amount($result->variance_minor, $code),
                'threshold' => ShiftList::amount($threshold, $code),
                'over' => $result->over_threshold ?? false,
            ];
        }, $codes);
    }

    /**
     * SHF-09: every way of paying other than cash, per method and currency:
     * the shift's sales, less what its refunds paid back that way, less
     * the sales voided in it, plus what was paid on account that way
     * (CRD-03). Exchanges move no money and are left out. `checks` splits
     * what was taken, before refunds, where the method is checked (ADR 0036).
     *
     * @return list<array{method: string, currency: string, amount: string, unverified: bool, checks?: array{accepted: string, not_received: string, unverified: string}}>
     */
    private function methods(Shift $shift): array
    {
        $shiftId = $shift->id;
        $checks = $this->checking->isOn($shift->business()->firstOrFail()) ? $this->checks->ofShift($shiftId) : [];
        $kinds = [TenderKind::Electronic->value, TenderKind::Wallet->value, TenderKind::Account->value];
        $tenders = [];
        $electronic = [];

        $rows = DB::table('sale_tenders')->join('sales', 'sales.id', '=', 'sale_tenders.sale_id')
            ->where('sales.shift_id', $shiftId)->whereIn('sale_tenders.kind', $kinds)
            ->get(['sale_tenders.kind', 'sale_tenders.method', 'sale_tenders.currency', 'sale_tenders.amount_minor']);

        $voided = DB::table('sale_tenders')->join('sale_voids', 'sale_voids.sale_id', '=', 'sale_tenders.sale_id')
            ->where('sale_voids.shift_id', $shiftId)->whereIn('sale_tenders.kind', $kinds)
            ->get(['sale_tenders.kind', 'sale_tenders.method', 'sale_tenders.currency', 'sale_tenders.amount_minor']);

        $payouts = DB::table('refund_payouts')->join('refunds', 'refunds.id', '=', 'refund_payouts.refund_id')
            ->where('refunds.shift_id', $shiftId)
            ->whereIn('refund_payouts.kind', [PayoutKind::Electronic->value, PayoutKind::Wallet->value, PayoutKind::Account->value])
            ->get(['refund_payouts.kind', 'refund_payouts.method', 'refund_payouts.currency', 'refund_payouts.amount_minor']);

        $onAccount = DB::table('account_payments')->where('shift_id', $shiftId)->where('method', '<>', TenderKind::Cash->value)
            ->selectRaw('? as kind, method, currency, amount_minor', [TenderKind::Electronic->value])->get();

        foreach ([[$rows, false], [$voided, true], [$payouts, true], [$onAccount, false]] as [$list, $out]) {
            foreach ($list as $row) {
                $kind = self::string($row->kind);
                $method = self::string($row->method) !== '' ? self::string($row->method) : $kind;
                $amount = Money::ofMinor(self::int($row->amount_minor), self::string($row->currency));
                $tenders[] = [$method, $out ? $amount->negated() : $amount];
                $electronic[$method] = ($electronic[$method] ?? false) || $kind === TenderKind::Electronic->value;
            }
        }

        return array_map(function (array $total) use ($electronic, $checks): array {
            $currency = $total[1]->getCurrency()->getCurrencyCode();
            $split = $checks[$total[0].'|'.$currency] ?? null;

            return [
                'method' => $total[0],
                'currency' => $currency,
                'amount' => (string) $total[1]->getAmount(),
                'unverified' => $electronic[$total[0]] ?? false,
                ...($split === null ? [] : ['checks' => $split]),
            ];
        }, CashUp::byMethod($tenders));
    }

    /**
     * @return list<array{name: string|null, sales: int, totals: list<string>}>
     */
    private function cashiers(string $shiftId): array
    {
        $rows = DB::table('sales')->where('shift_id', $shiftId)
            ->selectRaw('cashier_membership_id, currency, count(*) as sales, sum(total_minor)::bigint as total')
            ->groupBy('cashier_membership_id', 'currency')->orderBy('currency')->get();
        $names = $this->names($rows->map(fn (object $row): ?string => is_string($row->cashier_membership_id ?? null) ? $row->cashier_membership_id : null)->all());
        $out = [];

        foreach ($rows as $row) {
            $key = is_string($row->cashier_membership_id) ? $row->cashier_membership_id : '';
            $out[$key] ??= ['name' => $names[$key] ?? null, 'sales' => 0, 'totals' => []];
            $currency = self::string($row->currency);
            $out[$key]['sales'] += self::int($row->sales);
            $out[$key]['totals'][] = $currency.' '.ShiftList::amount(self::int($row->total), $currency);
        }

        return array_values($out);
    }

    /**
     * SHF-08: the summary as a WhatsApp message to the owner, opened in the
     * person's own WhatsApp (a wa.me link; ZimOrbit sends nothing).
     *
     * @param  array<string, mixed>  $summary
     */
    private function whatsapp(array $summary): ?string
    {
        $owner = Membership::query()->with('user')
            ->whereHas('role', fn ($q) => $q->where('key', SystemRole::Owner->value))
            ->oldest()->first();
        $phone = $owner?->user?->phone;

        if (! is_string($phone) || $phone === '') {
            return null;
        }

        $lines = [Translation::line('backoffice.shifts.message.title', ['till' => self::string($summary['till']), 'shop' => self::string($summary['shop'])])];
        $lines[] = Translation::line('backoffice.shifts.message.times', [
            'opened' => self::string($summary['opened_at']),
            'closed' => self::string($summary['closed_at'] ?? Translation::line('backoffice.shifts.statuses.open')),
        ]);

        /** @var list<array<string, mixed>> $cash */
        $cash = $summary['cash'];

        foreach ($cash as $row) {
            $lines[] = $row['counted'] === null
                ? Translation::line('backoffice.shifts.message.expected', ['currency' => self::string($row['currency']), 'expected' => self::string($row['expected'])])
                : Translation::line('backoffice.shifts.message.counted', [
                    'currency' => self::string($row['currency']),
                    'expected' => self::string($row['expected']),
                    'counted' => self::string($row['counted']),
                    'variance' => self::string($row['variance']),
                ]);
        }

        /** @var list<array{method: string, currency: string, amount: string, unverified: bool}> $methods */
        $methods = $summary['methods'];

        foreach ($methods as $method) {
            $lines[] = $method['method'].': '.$method['currency'].' '.$method['amount'];
        }

        return WaLinkMessageSender::link($phone, implode("\n", $lines));
    }

    /**
     * @param  array<array-key, string|null>  $ids
     * @return array<string, string|null>
     */
    private function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, fn (?string $id): bool => $id !== null)));
        $names = [];

        if ($ids !== []) {
            foreach (Membership::query()->whereIn('id', $ids)->get(['id', 'display_name']) as $member) {
                $names[$member->id] = $member->display_name;
            }
        }

        return $names;
    }

    /**
     * A whole number from a database aggregate (PostgreSQL bigint sums can
     * arrive as numeric strings).
     */
    private static function int(mixed $value): int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : 0);
    }

    /**
     * @param  list<Money>  $amounts
     * @return array<string, int>
     */
    private static function byCode(array $amounts): array
    {
        $out = [];

        foreach ($amounts as $amount) {
            $out[$amount->getCurrency()->getCurrencyCode()] = $amount->getMinorAmount()->toInt();
        }

        return $out;
    }

    private static function time(CarbonInterface $at): string
    {
        return $at->copy()->setTimezone(TaxRates::TIMEZONE)->format('Y-m-d H:i');
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}

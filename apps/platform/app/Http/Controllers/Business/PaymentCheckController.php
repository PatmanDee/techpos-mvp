<?php

namespace App\Http\Controllers\Business;

use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Models\Membership;
use App\Domain\Payments\Actions\DecidePayment;
use App\Domain\Payments\CheckStatus;
use App\Domain\Payments\Models\CheckedTender;
use App\Domain\Payments\Models\PaymentCheck;
use App\Domain\Payments\Models\PaymentMethod;
use App\Domain\Payments\PaymentCheckList;
use App\Domain\Tax\TaxRates;
use App\Domain\Tenancy\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Http\Requests\Business\Payments\DecidePaymentRequest;
use App\Http\Requests\Business\Payments\ListPaymentChecksRequest;
use App\Support\Http\Pagination;
use App\Support\Translation;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * PAY-10, PAY-11, LPV-06, ADR 0036: Sales ▸ Payment checks. The electronic
 * payments of checked methods with totals, unverified amounts by cashier
 * and references used more than once; one payment with its history; and
 * accepting it, marking it not received, or undoing that.
 */
class PaymentCheckController extends Controller
{
    private const int PER_PAGE = 25;

    public function index(ListPaymentChecksRequest $request, PaymentCheckList $list): Response
    {
        $filters = $request->filters();
        $page = Pagination::query($list->query($filters), Pagination::perPage($request, self::PER_PAGE));
        $methods = self::methods();
        $membership = SetTenantContext::requireMembership($request);

        return Inertia::render('business/payment-checks/index', [
            'payments' => [
                'data' => array_map(fn (CheckedTender $t): array => self::row($t, $methods, $membership), array_values($page->items())),
                'pagination' => Pagination::props($page),
            ],
            'totals' => array_map(function (array $total) use ($methods): array {
                $id = $total['payment_method_id'];
                unset($total['payment_method_id']);

                return ['method' => $methods[$id] ?? '', ...$total];
            }, $list->totals($filters)),
            'cashiers' => $list->unverifiedByCashier($filters),
            'reused' => $list->attention()['reused'],
            'not_synced' => self::notSynced(),
            'filters' => $filters->toQuery(),
            'options' => [
                'statuses' => array_map(fn (CheckStatus $s): array => ['value' => $s->value, 'label' => $s->label()], CheckStatus::cases()),
                'stores' => self::options(Store::query()->orderBy('name')->pluck('name', 'id')->all()),
                'cashiers' => self::options(Membership::query()->orderBy('display_name')->pluck('display_name', 'id')->all()),
                'methods' => self::options(PaymentMethod::query()->where('checked', true)->orderBy('position')->get()
                    ->mapWithKeys(fn (PaymentMethod $m): array => [$m->id => $m->displayName()])->all()),
            ],
        ]);
    }

    public function export(ListPaymentChecksRequest $request, PaymentCheckList $list): StreamedResponse
    {
        $query = $list->query($request->filters());
        $methods = self::methods();
        $line = fn (string $key): string => Translation::line('backoffice.payment_checks.csv.'.$key);
        $header = array_map($line, ['taken', 'shop', 'cashier', 'receipt', 'method', 'reference', 'currency', 'amount', 'result', 'voided', 'reused', 'checked_by', 'reason']);
        $yesNo = fn (bool $value): string => $line($value ? 'yes' : 'no');
        $rows = $query->get()->map(fn (CheckedTender $t): array => [
            self::time($t->occurred_at),
            self::cell(self::text($t->getAttribute('store_name'))),
            self::cell(self::text($t->getAttribute('member_name'))),
            self::cell($t->receipt_number),
            self::cell($methods[$t->payment_method_id] ?? $t->method),
            self::cell($t->reference),
            $t->currency,
            (string) $t->money()->getAmount(),
            $t->result?->label() ?? CheckStatus::Unverified->label(),
            $yesNo($t->voided),
            $yesNo($t->reused),
            self::cell(self::text($t->getAttribute('decided_by'))),
            self::cell(self::text($t->getAttribute('decided_reason'))),
        ])->all();

        return response()->streamDownload(function () use ($header, $rows): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            foreach ([$header, ...$rows] as $row) {
                fputcsv($out, $row, ',', '"', '');
            }

            fclose($out);
        }, 'payment-checks.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function show(ListPaymentChecksRequest $request, string $tender, PaymentCheckList $list): Response
    {
        $payment = $list->find($tender);
        $methods = self::methods();
        $membership = SetTenantContext::requireMembership($request);
        $row = fn (CheckedTender $t): array => self::row($t, $methods, $membership);
        $history = PaymentCheck::query()->where('tender_type', $payment->tender_type)->where('tender_id', $payment->id)
            ->orderByDesc('id')->get();
        $names = Membership::query()->whereIn('id', $history->pluck('membership_id')->filter()->all())->pluck('display_name', 'id');

        return Inertia::render('business/payment-checks/show', [
            'payment' => $row($payment),
            'same_reference' => array_map($row, $list->sameReference($payment)),
            'history' => array_values($history->map(fn (PaymentCheck $check): array => [
                'id' => $check->id,
                'result' => $check->result->value,
                'label' => $check->result->label(),
                'reason' => $check->reason,
                'by' => self::text($names->get($check->membership_id ?? '')),
                'at' => self::time($check->created_at),
            ])->all()),
        ]);
    }

    public function accept(DecidePaymentRequest $request, string $tender, PaymentCheckList $list, DecidePayment $decide): RedirectResponse
    {
        $decide->accept($list->find($tender), $request->reason(), SetTenantContext::requireMembership($request));

        return self::done('accepted');
    }

    public function notReceived(DecidePaymentRequest $request, string $tender, PaymentCheckList $list, DecidePayment $decide): RedirectResponse
    {
        $decide->notReceived($list->find($tender), $request->reason(), SetTenantContext::requireMembership($request));

        return self::done('not_received');
    }

    public function undo(DecidePaymentRequest $request, string $tender, PaymentCheckList $list, DecidePayment $decide): RedirectResponse
    {
        $decide->undo($list->find($tender), $request->string('check')->value(), $request->reason(), SetTenantContext::requireMembership($request));

        return self::done('undone');
    }

    /**
     * @param  array<string, string>  $methods
     * @return array<string, mixed>
     */
    private static function row(CheckedTender $tender, array $methods, Membership $viewer): array
    {
        return [
            'id' => $tender->id,
            'at' => self::time($tender->occurred_at),
            'shop' => self::text($tender->getAttribute('store_name')),
            'by' => self::text($tender->getAttribute('member_name')),
            'receipt' => $tender->receipt_number,
            'method' => $methods[$tender->payment_method_id] ?? $tender->method,
            'reference' => $tender->reference,
            'currency' => $tender->currency,
            'amount' => (string) $tender->money()->getAmount(),
            'result' => $tender->result->value ?? CheckStatus::Unverified->value,
            'check' => $tender->check_id,
            'voided' => $tender->voided,
            'reused' => $tender->reused,
            'decided_by' => self::text($tender->getAttribute('decided_by')),
            'reason' => self::text($tender->getAttribute('decided_reason')),
            // ADR 0036: nobody but an owner clears a payment they took themselves.
            'own' => $tender->member_id === $viewer->id && ! $viewer->role->isOwner(),
        ];
    }

    /**
     * Names by payment method id.
     *
     * @return array<string, string>
     */
    private static function methods(): array
    {
        return PaymentMethod::query()->get()->mapWithKeys(fn (PaymentMethod $m): array => [$m->id => $m->displayName()])->all();
    }

    /**
     * ADR 0036 part 9: shops whose tills have still to sync may have more
     * payments to show.
     *
     * @return list<string>
     */
    private static function notSynced(): array
    {
        return array_values(Store::query()->whereIn('id', Device::query()->notSynced()->select('store_id'))->orderBy('name')->get(['id', 'name'])
            ->map(fn (Store $store): string => $store->name)->all());
    }

    /**
     * @param  array<array-key, mixed>  $names
     * @return list<array{value: string, label: string}>
     */
    private static function options(array $names): array
    {
        $options = [];

        foreach ($names as $id => $name) {
            $options[] = ['value' => (string) $id, 'label' => self::text($name) ?? ''];
        }

        return $options;
    }

    private static function done(string $key): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __('backoffice.payment_checks.toasts.'.$key)]);

        return back(fallback: route('business.payment-checks.index'));
    }

    private static function time(\DateTimeInterface $at): string
    {
        return CarbonImmutable::instance($at)->setTimezone(TaxRates::TIMEZONE)->format('Y-m-d H:i');
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * A value a spreadsheet would read as a formula is kept as text.
     */
    private static function cell(?string $value): string
    {
        return $value !== null && preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : (string) $value;
    }
}

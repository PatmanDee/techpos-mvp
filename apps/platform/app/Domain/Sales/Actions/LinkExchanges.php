<?php

namespace App\Domain\Sales\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Identity\Models\Membership;
use App\Domain\Money\Settlement\PayoutKind;
use App\Domain\Money\Settlement\TenderKind;
use App\Domain\Sales\Models\Refund;
use App\Domain\Sales\Models\RefundPayout;
use App\Domain\Sales\Models\ReversalFlag;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleFlag;
use App\Domain\Sales\Models\SaleTender;
use App\Domain\Sales\ReversalFlagReason;
use App\Domain\Sales\SaleFlagReason;
use Brick\Money\Money;
use Illuminate\Support\Facades\Log;

/**
 * An exchange (RET-04, ADR 0026 part 9) is a refund of the returned goods
 * and a new sale, linked by an exchange credit: a refund payout of kind
 * exchange naming the sale, and a sale tender of kind exchange naming the
 * refund, for the same amount in the same currency.
 *
 * Runs once both halves of an upload are stored, so a till's exchange (one
 * local transaction, one upload) is checked whole. Nothing is refused:
 *
 * - a half whose other half has not arrived is flagged exchange_unmatched,
 *   and checked again when it comes (exchange_matched, plus anything new);
 * - a link that does not point back, or another amount or currency, is
 *   exchange_mismatch on the half that has it;
 * - a second sale spending a credit already spent is exchange_reused.
 *
 * Each exchange writes one exchange.made audit entry, when its two halves
 * are first both on the server.
 */
final readonly class LinkExchanges
{
    public function __construct(private Audit $audit) {}

    /**
     * @param  list<string>  $saleIds  Sales stored in this upload.
     * @param  list<string>  $refundIds  Refunds stored in this upload.
     * @return array<string, list<string>> New flag reasons, by sale or refund id.
     */
    public function handle(array $saleIds, array $refundIds): array
    {
        $flags = [];

        foreach ($saleIds as $id) {
            $sale = Sale::query()->find($id);

            if ($sale === null) {
                continue;
            }

            $flags[$id] = $this->flagSale($sale, $this->checkSale($sale));
            $this->auditSale($sale);

            foreach ($this->waitingRefunds($sale) as $refund) {
                $this->arrivedForRefund($refund);
            }
        }

        foreach ($refundIds as $id) {
            $refund = Refund::query()->find($id);

            if ($refund === null) {
                continue;
            }

            $flags[$id] = $this->flagRefund($refund, $this->checkRefund($refund));
            $this->auditRefund($refund);

            foreach ($this->waitingSales($refund) as $sale) {
                $this->arrivedForSale($sale);
            }
        }

        return array_filter($flags, fn (array $reasons): bool => $reasons !== []);
    }

    /**
     * @return array<string, array<string, mixed>> Details by SaleFlagReason value.
     */
    private function checkSale(Sale $sale): array
    {
        $problems = [];

        foreach ($this->creditsOf($sale) as $tender) {
            if ($tender->refund_id === null || $tender->currency !== $sale->currency) {
                $problems[SaleFlagReason::ExchangeMismatch->value][$tender->id] = 'no_refund_or_other_currency';

                continue;
            }

            if ($this->spentBefore($tender)) {
                $problems[SaleFlagReason::ExchangeReused->value][$tender->id] = $tender->refund_id;

                continue;
            }

            $refund = Refund::query()->find($tender->refund_id);

            if ($refund === null) {
                $problems[SaleFlagReason::ExchangeUnmatched->value][$tender->id] = $tender->refund_id;

                continue;
            }

            $paid = $this->payoutsTo($refund, $sale->id);

            if (! $this->same($tender->currency, $tender->amount_minor, $paid)) {
                $problems[SaleFlagReason::ExchangeMismatch->value][$tender->id] = [
                    'tender' => $tender->amount_minor,
                    'refund' => array_map(fn (RefundPayout $p): array => [$p->currency, $p->amount_minor], $paid),
                ];
            }
        }

        return $problems;
    }

    /**
     * @return array<string, array<string, mixed>> Details by ReversalFlagReason value.
     */
    private function checkRefund(Refund $refund): array
    {
        $problems = [];

        foreach ($this->creditsGivenBy($refund) as $payout) {
            if ($payout->exchange_sale_id === null || $payout->currency !== $refund->currency) {
                $problems[ReversalFlagReason::ExchangeMismatch->value][$payout->id] = 'no_sale_or_other_currency';

                continue;
            }

            $sale = Sale::query()->find($payout->exchange_sale_id);

            if ($sale === null) {
                // A sale that takes this credit, while the credit names one
                // the server does not have, is a link that does not point back.
                $reason = SaleTender::query()->where('refund_id', $refund->id)->exists()
                    ? ReversalFlagReason::ExchangeMismatch
                    : ReversalFlagReason::ExchangeUnmatched;
                $problems[$reason->value][$payout->id] = $payout->exchange_sale_id;

                continue;
            }

            $taken = $this->tendersFrom($sale, $refund->id);

            if (! $this->same($payout->currency, $payout->amount_minor, $taken)) {
                $problems[ReversalFlagReason::ExchangeMismatch->value][$payout->id] = [
                    'payout' => $payout->amount_minor,
                    'sale' => array_map(fn (SaleTender $t): array => [$t->currency, $t->amount_minor], $taken),
                ];
            }
        }

        return $problems;
    }

    /**
     * @param  list<RefundPayout>|list<SaleTender>  $other
     */
    private function same(string $currency, int $amount, array $other): bool
    {
        if ($other === []) {
            return false;
        }

        $total = 0;

        foreach ($other as $row) {
            if ($row->currency !== $currency) {
                return false;
            }

            $total += $row->amount_minor;
        }

        return $total === $amount;
    }

    /**
     * Whether a sale stored before this one already took the same refund's credit.
     */
    private function spentBefore(SaleTender $tender): bool
    {
        return SaleTender::query()
            ->where('refund_id', $tender->refund_id)
            ->where('kind', TenderKind::Exchange)
            ->where('sale_id', '!=', $tender->sale_id)
            ->whereRaw('(server_received_at, id) < (select server_received_at, id from sale_tenders where id = ?)', [$tender->id])
            ->exists();
    }

    /**
     * @return list<SaleTender>
     */
    private function creditsOf(Sale $sale): array
    {
        return array_values(SaleTender::query()->where('sale_id', $sale->id)->where('kind', TenderKind::Exchange)->orderBy('position')->get()->all());
    }

    /**
     * @return list<RefundPayout>
     */
    private function creditsGivenBy(Refund $refund): array
    {
        return array_values(RefundPayout::query()->where('refund_id', $refund->id)->where('kind', PayoutKind::Exchange)->orderBy('position')->get()->all());
    }

    /**
     * @return list<RefundPayout>
     */
    private function payoutsTo(Refund $refund, string $saleId): array
    {
        return array_values(RefundPayout::query()->where('refund_id', $refund->id)->where('kind', PayoutKind::Exchange)
            ->where('exchange_sale_id', $saleId)->get()->all());
    }

    /**
     * @return list<SaleTender>
     */
    private function tendersFrom(Sale $sale, string $refundId): array
    {
        return array_values(SaleTender::query()->where('sale_id', $sale->id)->where('kind', TenderKind::Exchange)
            ->where('refund_id', $refundId)->get()->all());
    }

    /**
     * @return list<Refund> Refunds that gave this sale a credit and were waiting for it.
     */
    private function waitingRefunds(Sale $sale): array
    {
        $ids = RefundPayout::query()->where('exchange_sale_id', $sale->id)->where('kind', PayoutKind::Exchange)->pluck('refund_id')->unique()->all();

        return array_values(Refund::query()->whereIn('id', $ids)->get()
            ->filter(fn (Refund $refund): bool => $this->isWaiting($this->refundReasons($refund->id), ReversalFlagReason::ExchangeUnmatched->value, ReversalFlagReason::ExchangeMatched->value))
            ->all());
    }

    /**
     * @return list<Sale> Sales that took this refund's credit and were waiting for it.
     */
    private function waitingSales(Refund $refund): array
    {
        $ids = SaleTender::query()->where('refund_id', $refund->id)->where('kind', TenderKind::Exchange)->pluck('sale_id')->unique()->all();

        return array_values(Sale::query()->whereIn('id', $ids)->get()
            ->filter(fn (Sale $sale): bool => $this->isWaiting($this->saleReasons($sale->id), SaleFlagReason::ExchangeUnmatched->value, SaleFlagReason::ExchangeMatched->value))
            ->all());
    }

    /**
     * @param  list<string>  $reasons
     */
    private function isWaiting(array $reasons, string $unmatched, string $matched): bool
    {
        return in_array($unmatched, $reasons, true) && ! in_array($matched, $reasons, true);
    }

    private function arrivedForRefund(Refund $refund): void
    {
        $known = array_flip($this->refundReasons($refund->id));
        $new = array_diff_key($this->checkRefund($refund), $known);

        $this->flagRefund($refund, [ReversalFlagReason::ExchangeMatched->value => ['refund_id' => $refund->id]] + $new);
    }

    private function arrivedForSale(Sale $sale): void
    {
        $known = array_flip($this->saleReasons($sale->id));
        $new = array_diff_key($this->checkSale($sale), $known);

        $this->flagSale($sale, [SaleFlagReason::ExchangeMatched->value => ['sale_id' => $sale->id]] + $new);
    }

    /**
     * @param  array<string, mixed>  $problems
     * @return list<string>
     */
    private function flagSale(Sale $sale, array $problems): array
    {
        foreach ($problems as $reason => $details) {
            SaleFlag::query()->create(['sale_id' => $sale->id, 'reason' => $reason, 'details' => is_array($details) ? $details : [$details]]);
        }

        if ($problems !== []) {
            Log::notice('sync.exchange_flagged', ['sale_id' => $sale->id, 'reasons' => array_keys($problems)]);
        }

        return array_keys($problems);
    }

    /**
     * @param  array<string, mixed>  $problems
     * @return list<string>
     */
    private function flagRefund(Refund $refund, array $problems): array
    {
        foreach ($problems as $reason => $details) {
            ReversalFlag::query()->create([
                'subject_type' => ReversalFlag::REFUND,
                'subject_id' => $refund->id,
                'reason' => $reason,
                'details' => is_array($details) ? $details : [$details],
            ]);
        }

        if ($problems !== []) {
            Log::notice('sync.exchange_flagged', ['refund_id' => $refund->id, 'reasons' => array_keys($problems)]);
        }

        return array_keys($problems);
    }

    /**
     * @return list<string>
     */
    private function saleReasons(string $saleId): array
    {
        return array_values(SaleFlag::query()->where('sale_id', $saleId)->get()
            ->map(fn (SaleFlag $flag): string => $flag->reason->value)->all());
    }

    /**
     * @return list<string>
     */
    private function refundReasons(string $refundId): array
    {
        return array_values(ReversalFlag::query()->where('subject_type', ReversalFlag::REFUND)->where('subject_id', $refundId)->get()
            ->map(fn (ReversalFlag $flag): string => $flag->reason->value)->all());
    }

    private function auditSale(Sale $sale): void
    {
        foreach ($this->creditsOf($sale) as $tender) {
            $refund = $tender->refund_id === null ? null : Refund::query()->find($tender->refund_id);

            if ($refund !== null) {
                $this->auditExchange($refund, $sale);
            }
        }
    }

    private function auditRefund(Refund $refund): void
    {
        foreach ($this->creditsGivenBy($refund) as $payout) {
            $sale = $payout->exchange_sale_id === null ? null : Sale::query()->find($payout->exchange_sale_id);

            if ($sale !== null) {
                $this->auditExchange($refund, $sale);
            }
        }
    }

    /**
     * LPV-03: one entry per exchange, on the refund, naming both receipts,
     * what came back, the credit and the new total.
     */
    private function auditExchange(Refund $refund, Sale $sale): void
    {
        if (AuditLogEntry::query()->where('action', 'exchange.made')->where('subject_id', $refund->id)->exists()) {
            return;
        }

        $credit = array_sum(array_map(fn (RefundPayout $p): int => $p->amount_minor, $this->payoutsTo($refund, $sale->id)));
        $cashier = $refund->cashier_membership_id === null ? null : Membership::query()->whereKey($refund->cashier_membership_id)->value('display_name');

        $this->audit->record('exchange.made', $refund, after: [
            'receipt' => $refund->receipt_number,
            'sale_receipt' => $sale->receipt_number,
            'returned' => (string) Money::ofMinor($refund->total_minor, $refund->currency),
            'credit' => (string) Money::ofMinor($credit, $refund->currency),
            'new_total' => (string) Money::ofMinor($sale->total_minor, $sale->currency),
            'cashier' => is_string($cashier) ? $cashier : null,
        ]);
    }
}

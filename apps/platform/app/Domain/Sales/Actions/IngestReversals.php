<?php

namespace App\Domain\Sales\Actions;

use App\Domain\Credit\Actions\RecordAccountEntries;
use App\Domain\Sales\CheckRefund;
use App\Domain\Sales\CheckVoid;
use App\Domain\Sales\Models\Refund;
use App\Domain\Sales\Models\ReversalFlag;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleVoid;
use App\Domain\Sales\ReversalFlagReason;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Wallet\Actions\RecordWalletEntries;
use App\Features\RefundToWallet;
use Illuminate\Support\Facades\Log;
use Laravel\Pennant\Feature;

/**
 * What the server does with a refund, a void or a sale once it is stored
 * (ADR 0006, ADR 0026): check it and flag what it finds, move stock and
 * cash, and write the audit log. Nothing is refused here.
 *
 * A refund or void that arrived before its sale is flagged original_missing.
 * When the sale comes, each is checked again: original_arrived is added,
 * with anything new the check finds, and a void's reversing movements are
 * written then. Flags are only ever added.
 */
final readonly class IngestReversals
{
    public function __construct(
        private CheckRefund $checkRefund,
        private CheckVoid $checkVoid,
        private RecordMovements $movements,
        private AuditReversals $audit,
        private RecordWalletEntries $wallet,
        private RecordAccountEntries $credit,
    ) {}

    /**
     * @param  list<string>  $writerFlags  Found while storing it, e.g. an unknown cashier.
     * @return list<string> Every flag reason for the refund.
     */
    public function refund(string $refundId, array $writerFlags): array
    {
        $refund = Refund::query()->findOrFail($refundId);
        $sale = Sale::query()->find($refund->sale_id);

        $problems = $this->checkRefund->handle($refund, $sale, $this->walletEnabled($refund->business_id));
        $this->movements->forRefund($refund);
        $problems += $this->wallet->forRefund($refund, $sale) + $this->credit->forRefund($refund, $sale);
        $this->audit->refund($refund, $sale);

        return $this->flag(ReversalFlag::REFUND, $refund->id, $problems, $writerFlags);
    }

    /**
     * @param  list<string>  $writerFlags
     * @return list<string> Every flag reason for the void.
     */
    public function void(string $voidId, array $writerFlags): array
    {
        $void = SaleVoid::query()->findOrFail($voidId);
        $sale = Sale::query()->find($void->sale_id);

        $problems = $this->checkVoid->handle($void, $sale);

        if ($sale !== null) {
            $this->movements->forVoid($void, $sale);
            $problems += $this->wallet->forVoid($void, $sale) + $this->credit->forVoid($void, $sale);
        }

        $this->audit->void($void, $sale);

        return $this->flag(ReversalFlag::VOID, $void->id, $problems, $writerFlags);
    }

    /**
     * A sale has been stored and checked: move its stock and cash, then
     * check every refund and void that was waiting for it.
     *
     * @param  list<string>  $skip  Refund and void ids stored in the same upload, checked on their own.
     */
    public function afterSale(Sale $sale, array $skip): void
    {
        $this->movements->forSale($sale);

        foreach (Refund::query()->where('sale_id', $sale->id)->whereNotIn('id', $skip)->get() as $refund) {
            if ($this->wasWaiting(ReversalFlag::REFUND, $refund->id)) {
                $problems = $this->checkRefund->handle($refund, $sale, $this->walletEnabled($refund->business_id));
                $problems += $this->wallet->forRefund($refund, $sale) + $this->credit->forRefund($refund, $sale);
                $this->arrived(ReversalFlag::REFUND, $refund->id, $sale, $problems);
            }
        }

        foreach (SaleVoid::query()->where('sale_id', $sale->id)->whereNotIn('id', $skip)->get() as $void) {
            if ($this->wasWaiting(ReversalFlag::VOID, $void->id)) {
                $this->movements->forVoid($void, $sale);
                $this->arrived(ReversalFlag::VOID, $void->id, $sale, $this->checkVoid->handle($void, $sale) + $this->wallet->forVoid($void, $sale) + $this->credit->forVoid($void, $sale));
            }
        }
    }

    private function walletEnabled(string $businessId): bool
    {
        return Feature::for(Business::query()->findOrFail($businessId))->active(RefundToWallet::class);
    }

    private function wasWaiting(string $type, string $id): bool
    {
        $reasons = $this->reasons($type, $id);

        return in_array(ReversalFlagReason::OriginalMissing->value, $reasons, true)
            && ! in_array(ReversalFlagReason::OriginalArrived->value, $reasons, true);
    }

    /**
     * @return list<string> The reasons already flagged for a refund or void.
     */
    private function reasons(string $type, string $id): array
    {
        return array_values(ReversalFlag::query()->where('subject_type', $type)->where('subject_id', $id)->get()
            ->map(fn (ReversalFlag $flag): string => $flag->reason->value)->all());
    }

    /**
     * @param  array<string, array<string, mixed>>  $problems
     */
    private function arrived(string $type, string $id, Sale $sale, array $problems): void
    {
        $known = $this->reasons($type, $id);

        $new = array_diff_key($problems, array_flip($known));
        $new = [ReversalFlagReason::OriginalArrived->value => ['sale_id' => $sale->id]] + $new;

        $this->flag($type, $id, $new, []);
    }

    /**
     * @param  array<string, array<string, mixed>>  $problems
     * @param  list<string>  $writerFlags
     * @return list<string>
     */
    private function flag(string $type, string $id, array $problems, array $writerFlags): array
    {
        foreach ($writerFlags as $reason) {
            $problems[$reason] = ['subject_id' => $id];
        }

        foreach ($problems as $reason => $details) {
            ReversalFlag::query()->create(['subject_type' => $type, 'subject_id' => $id, 'reason' => $reason, 'details' => $details]);
        }

        if ($problems !== []) {
            Log::notice('sync.reversal_flagged', ['type' => $type, 'id' => $id, 'reasons' => array_keys($problems)]);
        }

        return array_keys($problems);
    }
}

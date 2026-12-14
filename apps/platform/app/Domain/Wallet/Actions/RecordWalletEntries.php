<?php

namespace App\Domain\Wallet\Actions;

use App\Domain\Customers\Models\Customer;
use App\Domain\Money\MoneyRuleViolation;
use App\Domain\Money\Settlement\PayoutKind;
use App\Domain\Money\Settlement\TenderKind;
use App\Domain\Money\Wallet;
use App\Domain\Sales\Models\Refund;
use App\Domain\Sales\Models\RefundPayout;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleChangePart;
use App\Domain\Sales\Models\SaleTender;
use App\Domain\Sales\Models\SaleVoid;
use App\Domain\Wallet\Models\WalletBalance;
use App\Domain\Wallet\WalletEntryKind;
use App\Domain\Wallet\WalletLedger;
use App\Domain\Wallet\WalletPost;
use Brick\Money\Money;
use Carbon\CarbonInterface;

/**
 * Wallet entries for what the tills recorded (WAL-01 to WAL-03, ADR 0032).
 * Like stock and cash movements (ADR 0026 part 7), only the server writes
 * them, and each once: a repeated upload or a re-check writes nothing.
 *
 * - A sale credits its wallet change (WAL-02) and debits its wallet
 *   tenders (PAY-08), each in its own currency, never converted.
 * - A refund credits its wallet payouts (WAL-03) to the customer named on
 *   it, else the sale's.
 * - A void undoes its sale's wallet tenders and change exactly.
 *
 * Entries go to the customer who survived any merge (ADR 0031). Nothing is
 * refused (ADR 0006); each method returns its problems, keyed by flag
 * reason (the values are the same in SaleFlagReason and ReversalFlagReason).
 */
final readonly class RecordWalletEntries
{
    public function __construct(private WalletLedger $ledger) {}

    /**
     * @return array<string, array<string, mixed>>
     */
    public function forSale(Sale $sale): array
    {
        $sale->loadMissing(['tenders', 'changeParts']);
        $posts = [];

        foreach ($sale->changeParts as $part) {
            if ($part->kind === PayoutKind::Wallet) {
                $posts[] = fn (string $customerId): WalletPost => $this->post($customerId, $part, 1, WalletEntryKind::ChangeCredit, 'sale', $sale->id, $sale, $sale->device_created_at);
            }
        }

        foreach ($sale->tenders as $tender) {
            if ($tender->kind === TenderKind::Wallet) {
                $posts[] = fn (string $customerId): WalletPost => $this->post($customerId, $tender, -1, WalletEntryKind::TenderDebit, 'sale', $sale->id, $sale, $sale->device_created_at);
            }
        }

        return $this->write($sale->customer_id, $posts);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function forRefund(Refund $refund, ?Sale $sale): array
    {
        $refund->loadMissing('payouts');
        $problems = $sale === null ? [] : $this->notReturned($refund, $sale);
        $posts = [];

        foreach ($refund->payouts as $payout) {
            if ($payout->kind === PayoutKind::Wallet) {
                $posts[] = fn (string $customerId): WalletPost => $this->post(
                    $customerId, $payout, 1, WalletEntryKind::RefundCredit, 'refund', $refund->id, $refund, $refund->device_created_at,
                );
            }
        }

        // Without the sale its customer is not known yet: wait for it.
        if ($posts === [] || ($refund->customer_id === null && $sale === null)) {
            return $problems;
        }

        return $problems + $this->write($refund->customer_id ?? $sale?->customer_id, $posts);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function forVoid(SaleVoid $void, Sale $sale): array
    {
        $sale->loadMissing(['tenders', 'changeParts']);
        $posts = [];

        foreach ($sale->changeParts as $part) {
            if ($part->kind === PayoutKind::Wallet) {
                $posts[] = fn (string $customerId): WalletPost => $this->post($customerId, $part, -1, WalletEntryKind::VoidReversal, 'void', $void->id, $void, $void->device_created_at);
            }
        }

        foreach ($sale->tenders as $tender) {
            if ($tender->kind === TenderKind::Wallet) {
                $posts[] = fn (string $customerId): WalletPost => $this->post($customerId, $tender, 1, WalletEntryKind::VoidReversal, 'void', $void->id, $void, $void->device_created_at);
            }
        }

        return $this->write($sale->customer_id, $posts);
    }

    /**
     * @param  list<\Closure(string): WalletPost>  $posts
     * @return array<string, array<string, mixed>>
     */
    private function write(?string $customerId, array $posts): array
    {
        if ($posts === []) {
            return [];
        }

        $customer = $customerId === null ? null : self::survivor($customerId);

        if ($customer === null) {
            return ['wallet_without_customer' => ['customer_id' => $customerId]];
        }

        $problems = [];
        $debited = [];

        foreach ($posts as $make) {
            $post = $make($customer->id);

            if ($this->ledger->post($post) !== null && $post->amount->isNegative()) {
                $debited[] = $post->amount->getCurrency()->getCurrencyCode();
            }
        }

        if ($customer->erased_at !== null) {
            $problems['wallet_customer_erased'] = ['customer_id' => $customer->id];
        }

        $overdrawn = WalletBalance::query()
            ->where('customer_id', $customer->id)
            ->whereIn('currency', $debited)
            ->where('balance_minor', '<', 0)
            ->orderBy('currency')
            ->get(['currency', 'balance_minor']);

        if ($overdrawn->isNotEmpty()) {
            $problems['wallet_overdrawn'] = [
                'customer_id' => $customer->id,
                'balances' => $overdrawn->map(fn (WalletBalance $b): array => ['currency' => $b->currency, 'balance_minor' => $b->balance_minor])->all(),
            ];
        }

        return $problems;
    }

    /**
     * WAL-03, ADR 0032 part 3: the part of the sale the wallet paid goes
     * back to the wallet before any other way.
     *
     * @return array<string, array<string, mixed>>
     */
    private function notReturned(Refund $refund, Sale $sale): array
    {
        $sale->loadMissing('tenders');
        $paid = 0;

        foreach ($sale->tenders as $tender) {
            $paid += $tender->kind === TenderKind::Wallet ? $tender->in_sale_currency_minor : 0;
        }

        if ($paid === 0) {
            return [];
        }

        $before = 0;
        $earlier = RefundPayout::query()
            ->whereIn('refund_id', Refund::query()->where('sale_id', $sale->id)->storedBefore($refund)->select('id'))
            ->where('kind', PayoutKind::Wallet->value)
            ->get(['in_sale_currency_minor']);

        foreach ($earlier as $payout) {
            $before += $payout->in_sale_currency_minor;
        }

        $now = 0;

        foreach ($refund->payouts as $payout) {
            $now += $payout->kind === PayoutKind::Wallet ? $payout->in_sale_currency_minor : 0;
        }

        try {
            $due = Wallet::refundToWallet(
                Money::ofMinor($refund->total_minor, $refund->currency),
                Money::ofMinor($paid, $sale->currency),
                Money::ofMinor($before, $sale->currency),
            );
        } catch (MoneyRuleViolation) {
            // Another currency than the sale's: already flagged not_the_sale_terms.
            return [];
        }

        $dueMinor = $due->getMinorAmount()->toInt();

        return $dueMinor > $now
            ? ['wallet_not_returned' => ['due_minor' => $dueMinor, 'returned_minor' => $now]]
            : [];
    }

    private function post(string $customerId, SaleTender|SaleChangePart|RefundPayout $line, int $sign, WalletEntryKind $kind, string $sourceType, string $sourceId, Sale|Refund|SaleVoid $record, CarbonInterface $at): WalletPost
    {
        $amount = Money::ofMinor($line->amount_minor, $line->currency);

        return new WalletPost(
            customerId: $customerId,
            amount: $sign < 0 ? $amount->negated() : $amount,
            kind: $kind,
            sourceType: $sourceType,
            sourceId: $sourceId,
            sourceLineId: $line->id,
            occurredAt: $at,
            storeId: $record->store_id,
            deviceId: $record->device_id,
            membershipId: $record->cashier_membership_id,
        );
    }

    /**
     * The customer, or the one they were merged into (ADR 0031). Null when
     * the server does not have them.
     */
    private static function survivor(string $customerId): ?Customer
    {
        $customer = Customer::query()->find($customerId);

        for ($hops = 0; $customer !== null && $customer->merged_into_id !== null && $hops < 5; $hops++) {
            $customer = Customer::query()->find($customer->merged_into_id);
        }

        return $customer;
    }
}

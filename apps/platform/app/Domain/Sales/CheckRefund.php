<?php

namespace App\Domain\Sales;

use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Money\Balance;
use App\Domain\Money\ExchangeRates;
use App\Domain\Money\Refund\Refund as RefundRule;
use App\Domain\Money\Refund\RefundableLine;
use App\Domain\Money\Refund\RefundProblem;
use App\Domain\Money\Refund\RefundRefused;
use App\Domain\Money\Settlement\PayoutKind;
use App\Domain\Sales\Models\Refund;
use App\Domain\Sales\Models\RefundLine;
use App\Domain\Sales\Models\RefundPayout;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleLine;
use App\Domain\Sales\Models\SaleVoid;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Money\Exception\MoneyException;
use Brick\Money\Money;
use InvalidArgumentException;

/**
 * Checks an uploaded refund (LPV-07, RET-01 to RET-06, ADR 0026) and reports
 * what it finds. Nothing is corrected: the refund already happened.
 *
 * - Without its sale, only what the refund says about itself is checked:
 *   approval, references, wallet payouts and its balance.
 * - With its sale: the same currency and rate as the sale; each line
 *   recomputed with the money kernel from the sale's stored lines and every
 *   refund of the sale stored before this one; payouts at the sale's
 *   stored rates (a currency the sale did not use at the rate recorded).
 */
final class CheckRefund
{
    public function __construct(private readonly CheckReferences $references = new CheckReferences) {}

    /**
     * @return array<string, array<string, mixed>> Details keyed by ReversalFlagReason value.
     */
    public function handle(Refund $refund, ?Sale $sale, bool $walletEnabled): array
    {
        $refund->loadMissing(['lines', 'payouts']);
        $problems = [];

        if ($sale === null) {
            $problems[ReversalFlagReason::OriginalMissing->value] = ['sale_id' => $refund->sale_id];
        } else {
            $problems += $this->againstSale($refund, $sale);
        }

        if (! $this->isApproved($refund)) {
            $problems[ReversalFlagReason::ApprovalMissing->value] = ['total_minor' => $refund->total_minor];
        }

        $references = $this->missingReferences($refund);

        if ($references !== []) {
            $problems[ReversalFlagReason::ReferenceMissing->value] = ['payouts' => $references];
        }

        if (! $walletEnabled && $refund->payouts->contains(fn (RefundPayout $p): bool => $p->kind === PayoutKind::Wallet)) {
            $problems[ReversalFlagReason::WalletNotEnabled->value] = ['refund_id' => $refund->id];
        }

        if (! $this->isPaidOut($refund)) {
            $problems[ReversalFlagReason::Unbalanced->value] = [
                'total_minor' => $refund->total_minor,
                'rounding_minor' => $refund->rounding_minor,
                'paid_minor' => $refund->payouts->sum('in_sale_currency_minor'),
            ];
        }

        return $problems;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function againstSale(Refund $refund, Sale $sale): array
    {
        $problems = [];

        if (SaleVoid::query()->where('sale_id', $sale->id)->exists()) {
            $problems[ReversalFlagReason::RefundOfVoidedSale->value] = ['sale_id' => $sale->id];
        }

        if ($refund->currency !== $sale->currency || $refund->base_currency !== $sale->base_currency
            || ! BigDecimal::of($refund->rate)->isEqualTo($sale->rate)) {
            $problems[ReversalFlagReason::NotTheSaleTerms->value] = [
                'refund' => [$refund->currency, $refund->rate],
                'sale' => [$sale->currency, $sale->rate],
            ];

            return $problems;
        }

        $problems += $this->totals($refund, $sale);

        $conversions = $this->conversionDifferences($refund, $sale);

        if ($conversions !== []) {
            $problems[ReversalFlagReason::ConversionMismatch->value] = $conversions;
        }

        return $problems;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function totals(Refund $refund, Sale $sale): array
    {
        $sale->loadMissing('lines');
        $adjustments = $sale->lines->filter(fn (SaleLine $line): bool => $line->kind?->isAdjustment() === true)->pluck('id')->all();
        $picked = [];

        foreach ($refund->lines as $line) {
            if (! in_array($line->sale_line_id, $adjustments, true)) {
                $picked[$line->sale_line_id] = (string) BigDecimal::of($picked[$line->sale_line_id] ?? '0')->plus($line->quantity);
            }
        }

        try {
            $computed = RefundRule::lines(
                $sale->currency,
                array_values($sale->lines->map(fn (SaleLine $line): RefundableLine => RefundableLine::of(
                    id: $line->id,
                    adjustment: $line->kind?->isAdjustment() ?? false,
                    quantity: $line->quantity,
                    total: Money::ofMinor($line->total_minor, $sale->currency),
                    tax: Money::ofMinor($line->tax_minor, $sale->currency),
                ))->all()),
                $this->refundedBefore($refund),
                $picked,
            );
        } catch (RefundRefused $e) {
            $reason = $e->problem === RefundProblem::OverRefunded ? ReversalFlagReason::OverRefunded : ReversalFlagReason::TotalsMismatch;

            return [$reason->value => ['error' => $e->problem->value]];
        }

        $stored = [];

        foreach ($refund->lines as $line) {
            $stored[$line->sale_line_id][] = $line;
        }

        $differences = [];

        foreach ($computed->lines as $line) {
            $mine = $stored[$line->id] ?? [];
            unset($stored[$line->id]);
            $total = array_sum(array_map(fn (RefundLine $l): int => $l->total_minor, $mine));
            $tax = array_sum(array_map(fn (RefundLine $l): int => $l->tax_minor, $mine));

            if ($total !== $line->total->getMinorAmount()->toInt() || $tax !== $line->tax->getMinorAmount()->toInt()) {
                $differences['lines'][$line->id] = [
                    'stored' => [$total, $tax],
                    'computed' => [$line->total->getMinorAmount()->toInt(), $line->tax->getMinorAmount()->toInt()],
                ];
            }
        }

        foreach (array_keys($stored) as $extra) {
            $differences['lines'][$extra] = ['stored' => 'not expected'];
        }

        foreach (['total_minor' => $computed->total, 'tax_minor' => $computed->tax] as $field => $value) {
            if ($refund->{$field} !== $value->getMinorAmount()->toInt()) {
                $differences[$field] = ['stored' => $refund->{$field}, 'computed' => $value->getMinorAmount()->toInt()];
            }
        }

        return $differences === [] ? [] : [ReversalFlagReason::TotalsMismatch->value => $differences];
    }

    /**
     * Quantities of each sale line given back by refunds of the same sale
     * stored before this one (in the order the server stored them).
     *
     * @return array<string, string>
     */
    private function refundedBefore(Refund $refund): array
    {
        $earlier = RefundLine::query()
            ->whereIn('refund_id', Refund::query()->where('sale_id', $refund->sale_id)->storedBefore($refund)->select('id'))
            ->get(['sale_line_id', 'quantity']);

        $before = [];

        foreach ($earlier as $line) {
            $before[$line->sale_line_id] = (string) BigDecimal::of($before[$line->sale_line_id] ?? '0')->plus($line->quantity);
        }

        return $before;
    }

    /**
     * @return array<string, mixed>
     */
    private function conversionDifferences(Refund $refund, Sale $sale): array
    {
        $stored = SaleRates::of($sale);

        if (is_string($stored)) {
            return ['error' => $stored];
        }

        $differences = [];

        foreach ($refund->payouts as $payout) {
            $known = $stored->supports($payout->currency);

            if ($known && ! $stored->rateFor($payout->currency)->isEqualTo($payout->rate)) {
                $differences[$payout->id] = ['rate' => $payout->rate, 'stored_rate' => (string) $stored->rateFor($payout->currency)];

                continue;
            }

            try {
                $rates = $known ? $stored : $stored->withFallback(ExchangeRates::of($sale->base_currency, [$payout->currency => $payout->rate]));
                $computed = $rates->convert(Money::ofMinor($payout->amount_minor, $payout->currency), $sale->currency)->getMinorAmount()->toInt();
            } catch (InvalidArgumentException|MathException|MoneyException) {
                $computed = null;
            }

            if ($computed !== $payout->in_sale_currency_minor) {
                $differences[$payout->id] = ['stored' => $payout->in_sale_currency_minor, 'computed' => $computed];
            }
        }

        return $differences;
    }

    /**
     * RET-06, EMP-05: the cashier may refund this much alone (the refund
     * permission and a limit that covers it), or the refund names an
     * approver who may give approvals with a limit that covers it.
     */
    private function isApproved(Refund $refund): bool
    {
        $cashier = $this->member($refund->cashier_membership_id);

        if ($cashier !== null && $cashier->can(Permission::Refund) && $this->withinLimit($refund, $cashier)) {
            return true;
        }

        $approver = $this->member($refund->approved_by_membership_id);

        return $approver !== null && $approver->can(Permission::ApproveOverrides) && $this->withinLimit($refund, $approver);
    }

    private function withinLimit(Refund $refund, Membership $person): bool
    {
        $limit = $person->role->limits['refund_limit_minor'] ?? null;

        try {
            return RefundRule::withinLimit(
                Money::ofMinor($refund->total_minor, $refund->currency),
                $refund->rate,
                $limit === null ? null : Money::ofMinor($limit, $refund->base_currency),
            );
        } catch (MathException|MoneyException) {
            return false;
        }
    }

    /**
     * @return array<string, string|null>
     */
    private function missingReferences(Refund $refund): array
    {
        $missing = [];

        foreach ($refund->payouts as $payout) {
            if ($payout->kind === PayoutKind::Electronic && ! CheckReferences::isFilled($payout->reference)
                && $this->references->needsReference($payout->payment_method_id, $payout->method)) {
                $missing[$payout->id] = $payout->method;
            }
        }

        return $missing;
    }

    private function isPaidOut(Refund $refund): bool
    {
        try {
            return Balance::isPaidOut(
                Money::ofMinor($refund->total_minor, $refund->currency),
                array_values($refund->payouts->map(fn (RefundPayout $p): Money => Money::ofMinor($p->in_sale_currency_minor, $refund->currency))->all()),
                Money::ofMinor($refund->rounding_minor, $refund->currency),
            );
        } catch (MoneyException) {
            return false;
        }
    }

    private function member(?string $id): ?Membership
    {
        return $id === null ? null : Membership::query()->with('role')->find($id);
    }
}

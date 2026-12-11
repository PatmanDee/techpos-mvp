<?php

namespace App\Domain\Sales\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Identity\Models\Membership;
use App\Domain\Sales\Models\Refund;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleVoid;
use Brick\Money\Money;

/**
 * LPV-03, ADR 0026: one audit entry for every refund and void that arrives,
 * and one for every refund a manager approved, naming the receipts and the
 * people. Whether the approval was allowed is CheckRefund's question; this
 * records what the till says happened.
 */
final readonly class AuditReversals
{
    public function __construct(private Audit $audit) {}

    public function refund(Refund $refund, ?Sale $sale): void
    {
        $total = (string) Money::ofMinor($refund->total_minor, $refund->currency);
        $after = [
            'receipt' => $refund->receipt_number,
            'sale_receipt' => $sale?->receipt_number,
            'total' => $total,
            'cashier' => $this->name($refund->cashier_membership_id),
        ];

        $this->audit->record('refund.created', $refund, after: $after);

        if ($refund->approved_by_membership_id !== null) {
            $this->audit->record('refund.approved', $refund, after: $after + [
                'approver' => $this->name($refund->approved_by_membership_id),
            ]);
        }
    }

    public function void(SaleVoid $void, ?Sale $sale): void
    {
        $this->audit->record('sale.voided', $void, after: [
            'receipt' => $sale?->receipt_number,
            'total' => $sale === null ? null : (string) Money::ofMinor($sale->total_minor, $sale->currency),
            'cashier' => $this->name($void->cashier_membership_id),
            'approver' => $this->name($void->approved_by_membership_id),
        ]);
    }

    private function name(?string $membershipId): ?string
    {
        if ($membershipId === null) {
            return null;
        }

        $name = Membership::query()->whereKey($membershipId)->value('display_name');

        return is_string($name) ? $name : null;
    }
}

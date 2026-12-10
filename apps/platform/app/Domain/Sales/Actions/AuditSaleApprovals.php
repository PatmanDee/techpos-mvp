<?php

namespace App\Domain\Sales\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Identity\Models\Membership;
use App\Domain\Sales\Models\Sale;
use Brick\Money\Money;

/**
 * LPV-03, ADR 0025: when a sale arrives, one audit entry for every price
 * override (POS-10) and for every discount or price level a manager
 * approved at the till (POS-05, POS-12), naming the receipt and the
 * approver. Whether the approval was allowed is CheckApprovals' question;
 * this records what the till says happened.
 */
final readonly class AuditSaleApprovals
{
    public function __construct(private Audit $audit) {}

    public function handle(Sale $sale): void
    {
        $sale->loadMissing('lines');
        $receipt = $sale->receipt_number;
        $money = fn (int $minor): string => (string) Money::ofMinor($minor, $sale->currency);

        foreach ($sale->lines as $line) {
            $approver = $this->name($line->approved_by_membership_id);

            if ($line->list_price_minor !== null && $line->list_price_minor !== $line->unit_price_minor) {
                $this->audit->record('sale.price_overridden', $line, after: [
                    'receipt' => $receipt,
                    'item' => $line->name,
                    'from' => $money($line->list_price_minor),
                    'to' => $money($line->unit_price_minor),
                    'approver' => $approver,
                ]);
            }

            if ($line->approved_by_membership_id !== null && $line->discount_minor > 0) {
                $this->audit->record('sale.discount_approved', $line, after: [
                    'receipt' => $receipt,
                    'item' => $line->name,
                    'discount' => $money($line->discount_minor),
                    'approver' => $approver,
                ]);
            }
        }

        if ($sale->cart_discount_approved_by_membership_id !== null && $sale->cart_discount_minor > 0) {
            $this->audit->record('sale.cart_discount_approved', $sale, after: [
                'receipt' => $receipt,
                'discount' => $money($sale->cart_discount_minor),
                'approver' => $this->name($sale->cart_discount_approved_by_membership_id),
            ]);
        }

        if ($sale->price_level_approved_by_membership_id !== null && $sale->price_level_id !== null) {
            $this->audit->record('sale.price_level_approved', $sale, after: [
                'receipt' => $receipt,
                'level' => PriceLevel::query()->whereKey($sale->price_level_id)->value('name') ?? '',
                'approver' => $this->name($sale->price_level_approved_by_membership_id),
            ]);
        }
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

<?php

namespace App\Domain\Sales;

use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Customers\CustomerPriceLevel;
use App\Domain\Customers\Models\Customer;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Money\Cart\CartTotals;
use App\Domain\Money\Cart\Discount;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleLine;
use Brick\Money\Money;

/**
 * POS-05, POS-10, POS-12, ADR 0025: what a cashier may do alone at the till,
 * checked again when the sale arrives. A price override needs the cashier's
 * "Override prices" permission; a discount needs "Apply discounts" and must
 * be within the role's maximum percentage of what it applies to; a price
 * level other than Retail needs "Change price level", unless it is the
 * level the sale's customer buys at (CUS-04, ADR 0031). Otherwise the sale
 * must name an approver who holds "Give approvals" (and, for a discount, a
 * maximum that covers it). The till asks for that person's PIN offline.
 *
 * Roles are read as they are now, not as they were when the sale was made.
 */
final class CheckApprovals
{
    /** @var array<string, Membership|null> */
    private array $members = [];

    /**
     * @return array<string, mixed> What lacks an approval; empty when nothing does.
     */
    public function problems(Sale $sale, ?CartTotals $computed): array
    {
        $this->members = [];
        $cashier = $this->member($sale->cashier_membership_id);
        $problems = [];

        foreach ($sale->lines->values() as $i => $line) {
            $gross = $computed?->lines[$i]->gross ?? null;
            $reason = $this->lineProblem($sale, $line, $cashier, $gross);

            if ($reason !== null) {
                $problems['lines'][$line->id] = $reason;
            }
        }

        if ($sale->cart_discount_minor > 0 && $computed !== null) {
            $discount = Money::ofMinor($sale->cart_discount_minor, $sale->currency);
            $base = $this->cartDiscountBase($sale, $computed);

            if (! $this->mayDiscount($cashier, $discount, $base, needsApprover: false)
                && ! $this->mayDiscount($this->member($sale->cart_discount_approved_by_membership_id), $discount, $base, needsApprover: true)) {
                $problems['cart_discount'] = 'discount';
            }
        }

        if ($sale->price_level_id !== null && ! $this->isRetail($sale->price_level_id)
            && ! $this->isCustomersLevel($sale)
            && ! $this->holds($cashier, Permission::ChangePriceLevel)
            && ! $this->holds($this->member($sale->price_level_approved_by_membership_id), Permission::ApproveOverrides)) {
            $problems['price_level'] = 'price_level';
        }

        return $problems;
    }

    private function lineProblem(Sale $sale, SaleLine $line, ?Membership $cashier, ?Money $gross): ?string
    {
        $approver = $this->member($line->approved_by_membership_id);

        if ($line->list_price_minor !== null && $line->list_price_minor !== $line->unit_price_minor
            && ! $this->holds($cashier, Permission::OverridePrice)
            && ! $this->holds($approver, Permission::ApproveOverrides)) {
            return 'price_override';
        }

        if ($line->discount_minor > 0 && $gross !== null) {
            $discount = Money::ofMinor($line->discount_minor, $sale->currency);

            if (! $this->mayDiscount($cashier, $discount, $gross, needsApprover: false)
                && ! $this->mayDiscount($approver, $discount, $gross, needsApprover: true)) {
                return 'discount';
            }
        }

        return null;
    }

    /**
     * Whether a person may give (or, as an approver, approve) a discount:
     * the permission, and a role maximum that covers it.
     */
    private function mayDiscount(?Membership $person, Money $discount, Money $base, bool $needsApprover): bool
    {
        $permission = $needsApprover ? Permission::ApproveOverrides : Permission::ApplyDiscount;

        if ($person === null || ! $this->holds($person, $permission)) {
            return false;
        }

        $max = $person->role->limits['max_discount_percent'] ?? '0';

        return Discount::withinLimit($discount, $base, $max);
    }

    /**
     * What the cart discount applies to: the item lines after their own
     * discounts. Adjustment lines take no share of it (ADR 0025).
     */
    private function cartDiscountBase(Sale $sale, CartTotals $computed): Money
    {
        $base = Money::zero($sale->currency);

        foreach ($sale->lines->values() as $i => $line) {
            if ($line->kind?->isAdjustment() !== true) {
                $base = $base->plus($computed->lines[$i]->amount)->plus($computed->lines[$i]->cartDiscount);
            }
        }

        return $base;
    }

    private function holds(?Membership $person, Permission $permission): bool
    {
        return $person !== null && $person->can($permission);
    }

    private function member(?string $id): ?Membership
    {
        if ($id === null) {
            return null;
        }

        if (! array_key_exists($id, $this->members)) {
            $this->members[$id] = Membership::query()->with('role')->find($id);
        }

        return $this->members[$id];
    }

    /**
     * POS-12: the customer is assigned this level (their own, or their
     * group's), read as the customer is now, like roles.
     */
    private function isCustomersLevel(Sale $sale): bool
    {
        if ($sale->customer_id === null) {
            return false;
        }

        $customer = Customer::query()->find($sale->customer_id);

        return $customer !== null && (new CustomerPriceLevel)->of($customer) === $sale->price_level_id;
    }

    private function isRetail(string $levelId): bool
    {
        return PriceLevel::query()->whereKey($levelId)->value('key') === 'retail';
    }
}

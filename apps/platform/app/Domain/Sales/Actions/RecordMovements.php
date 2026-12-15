<?php

namespace App\Domain\Sales\Actions;

use App\Domain\Cash\Models\CashMovement;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Money\Settlement\Drawer;
use App\Domain\Money\Settlement\PayoutKind;
use App\Domain\Money\Settlement\TenderKind;
use App\Domain\Sales\Models\Refund;
use App\Domain\Sales\Models\RefundLine;
use App\Domain\Sales\Models\RefundPayout;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleChangePart;
use App\Domain\Sales\Models\SaleLine;
use App\Domain\Sales\Models\SaleTender;
use App\Domain\Sales\Models\SaleVoid;
use App\Domain\Stock\StockLedger;
use App\Domain\Stock\StockMove;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Brick\Money\Money;
use Carbon\CarbonInterface;

/**
 * Stock and cash movements for what the tills recorded (spec 6.6 and 6.9,
 * ADR 0004, ADR 0026). Each is written once: a movement for the same line
 * (stock) or the same currency (cash) of the same record is never written
 * again, so a re-check or a repeated upload changes nothing.
 *
 * - A sale takes its items out of stock (a pack as factor x quantity) and
 *   puts its net cash per currency in the drawer.
 * - A refund puts back what was not marked damaged and takes its cash
 *   payouts out of the drawer. It uses its own copies of the variant and
 *   pack, so it moves stock even before its sale arrives.
 * - A void undoes its sale exactly: every item back, the sale's drawer
 *   effects reversed.
 *
 * Stock goes through StockLedger, which keeps the levels (ADR 0027), as
 * the person who moved it: the cashier, or for a void its cashier and else
 * its approver. Each movement records the item's cost when it arrives (the
 * weighted average cost then, ADR 0028), for the cost of goods sold; null
 * for an item whose cost is not known.
 */
final readonly class RecordMovements
{
    public function __construct(private StockLedger $ledger) {}

    public function forSale(Sale $sale): void
    {
        $sale->loadMissing(['lines', 'tenders', 'changeParts']);

        foreach ($sale->lines as $line) {
            $units = $this->units($line);

            if ($line->item_id !== null && $units !== null) {
                $this->stock($sale->store_id, $line->item_id, $units->negated(), 'sale', $sale->id, $line->id, $sale->device_created_at, $sale->cashier_membership_id);
            }
        }

        foreach ($this->saleDrawer($sale) as $currency => $amount) {
            $this->cash($sale->store_id, $sale->device_id, $currency, $amount, 'sale', $sale->id, $sale->device_created_at, $sale->shift_id);
        }
    }

    public function forRefund(Refund $refund): void
    {
        $refund->loadMissing(['lines', 'payouts']);

        foreach ($refund->lines as $line) {
            $units = $this->units($line);

            if ($line->restock && $line->item_id !== null && $units !== null) {
                $this->stock($refund->store_id, $line->item_id, $units, 'refund', $refund->id, $line->id, $refund->device_created_at, $refund->cashier_membership_id);
            }
        }

        $cashOut = $refund->payouts
            ->filter(fn (RefundPayout $p): bool => $p->kind === PayoutKind::Cash)
            ->map(fn (RefundPayout $p): Money => Money::ofMinor($p->amount_minor, $p->currency));

        foreach (Drawer::effects([], array_values($cashOut->all())) as $currency => $amount) {
            $this->cash($refund->store_id, $refund->device_id, $currency, $amount, 'refund', $refund->id, $refund->device_created_at, $refund->shift_id);
        }
    }

    public function forVoid(SaleVoid $void, Sale $sale): void
    {
        $sale->loadMissing(['lines', 'tenders', 'changeParts']);

        foreach ($sale->lines as $line) {
            $units = $this->units($line);

            if ($line->item_id !== null && $units !== null) {
                $this->stock($sale->store_id, $line->item_id, $units, 'void', $void->id, $line->id, $void->device_created_at, $void->cashier_membership_id ?? $void->approved_by_membership_id);
            }
        }

        foreach (Drawer::reversed($this->saleDrawer($sale)) as $currency => $amount) {
            $this->cash($sale->store_id, $void->device_id, $currency, $amount, 'void', $void->id, $void->device_created_at, $void->shift_id);
        }
    }

    /**
     * @return array<string, Money>
     */
    private function saleDrawer(Sale $sale): array
    {
        return Drawer::effects(
            array_values($sale->tenders
                ->filter(fn (SaleTender $t): bool => $t->kind === TenderKind::Cash)
                ->map(fn (SaleTender $t): Money => Money::ofMinor($t->amount_minor, $t->currency))->all()),
            array_values($sale->changeParts
                ->filter(fn (SaleChangePart $c): bool => $c->kind === PayoutKind::Cash)
                ->map(fn (SaleChangePart $c): Money => Money::ofMinor($c->amount_minor, $c->currency))->all()),
        );
    }

    /**
     * Base units on a line: the quantity, times the pack's factor for a
     * pack. Null for nothing to move.
     */
    private function units(SaleLine|RefundLine $line): ?BigDecimal
    {
        $units = BigDecimal::of($line->quantity)
            ->multipliedBy($line->pack_factor ?? '1')
            ->toScale(3, RoundingMode::HalfUp);

        return $units->isPositive() ? $units : null;
    }

    private function stock(string $storeId, string $variantId, BigDecimal $quantity, string $type, string $sourceId, string $lineId, CarbonInterface $at, ?string $membershipId): void
    {
        $this->ledger->move(new StockMove(
            storeId: $storeId,
            variantId: $variantId,
            quantity: $quantity,
            reason: $type,
            sourceType: $type,
            sourceId: $sourceId,
            sourceLineId: $lineId,
            occurredAt: $at,
            membershipId: $membershipId,
            unitCostMinor: self::cost(ProductVariant::query()->whereKey($variantId)->value('cost_minor')),
        ));
    }

    private static function cost(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }

    /**
     * ADR 0034: into the shift the record was made in, null before shifts.
     */
    private function cash(string $storeId, string $deviceId, string $currency, Money $amount, string $type, string $sourceId, CarbonInterface $at, ?string $shiftId): void
    {
        CashMovement::query()->firstOrCreate(
            ['source_type' => $type, 'source_id' => $sourceId, 'currency' => $currency],
            [
                'store_id' => $storeId,
                'device_id' => $deviceId,
                'shift_id' => $shiftId,
                'amount_minor' => $amount->getMinorAmount()->toInt(),
                'reason' => $type,
                'occurred_at' => $at,
            ],
        );
    }
}

<?php

namespace App\Domain\Stock\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Money\StockValue;
use App\Domain\Stock\AdjustmentFlagReason;
use App\Domain\Stock\AdjustmentMode;
use App\Domain\Stock\AdjustmentPreview;
use App\Domain\Stock\Data\AdjustmentData;
use App\Domain\Stock\Data\AdjustmentLineData;
use App\Domain\Stock\Data\TillAdjustmentData;
use App\Domain\Stock\Data\TillAdjustmentLineData;
use App\Domain\Stock\Models\StockAdjustment;
use App\Domain\Stock\Models\StockAdjustmentFlag;
use App\Domain\Stock\Models\StockAdjustmentLine;
use App\Domain\Stock\Models\StockLevel;
use App\Domain\Stock\Quantity;
use App\Domain\Stock\StockItems;
use App\Domain\Stock\StockLedger;
use App\Domain\Stock\StockMove;
use App\Domain\Tenancy\Models\Store;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * INV-03, ADR 0027: adjusts stock in one shop, with a reason. Each line
 * adds, removes or sets the count; a count becomes the difference from the
 * level the server holds, read under a row lock so a sale stored at the
 * same moment is not cancelled out. Lines record the unit cost at the time.
 * One transaction and one audit entry; the same id saves nothing twice.
 * Works in the current business.
 *
 * A till's adjustment (fromTill, ADR 0027 part 8) only adds or removes. It
 * is never refused for what it says: what the back office would refuse is
 * stored and flagged for the owner, and stock moves wherever the item can
 * hold stock, because the goods really moved.
 */
final readonly class AdjustStock
{
    public const int MAX_LINES = 200;

    public function __construct(
        private StockLedger $ledger,
        private Audit $audit,
    ) {}

    /**
     * What the adjustment would do, saving nothing.
     */
    public function preview(AdjustmentData $data, string $baseCurrency): AdjustmentPreview
    {
        $this->store($data);
        $variants = $this->variants($data);
        $levels = StockLevel::query()
            ->where('store_id', $data->storeId)
            ->whereIn('variant_id', array_map(fn (AdjustmentLineData $line): string => $line->variantId, $data->lines))
            ->pluck('quantity', 'variant_id');

        $rows = [];
        $costed = [];
        $uncosted = 0;

        foreach ($data->lines as $line) {
            $variant = $variants[$line->variantId];
            $now = BigDecimal::of(self::text($levels->get($line->variantId)) ?? '0');
            $change = self::change($line, $now);
            $cost = $variant->cost_minor === null ? null : Money::ofMinor($variant->cost_minor, $baseCurrency);

            if ($cost === null) {
                $uncosted++;
            } else {
                $costed[] = [$change, $cost];
            }

            $rows[] = [
                'variant_id' => $variant->id,
                'name' => StockItems::name($variant),
                'sku' => $variant->sku,
                'unit' => $variant->unit->value,
                'now' => Quantity::show($now),
                'change' => Quantity::show($change),
                'after' => Quantity::show($now->plus($change)),
                'value' => $cost === null ? null : (string) StockValue::of($change, $cost)->getAmount(),
            ];
        }

        return new AdjustmentPreview(
            $rows,
            $costed === [] ? null : (string) StockValue::total($costed, $baseCurrency)->getAmount(),
            $uncosted,
            $baseCurrency,
        );
    }

    public function handle(AdjustmentData $data, Membership $by): StockAdjustment
    {
        return DB::transaction(function () use ($data, $by): StockAdjustment {
            $existing = StockAdjustment::query()->find($data->id);

            if ($existing !== null) {
                return $existing;
            }

            $store = $this->store($data);
            $variants = $this->variants($data);

            $adjustment = new StockAdjustment([
                'store_id' => $store->id,
                'membership_id' => $by->id,
                'reason' => $data->reason,
                'note' => $data->note,
                'occurred_at' => now(),
            ]);
            $adjustment->id = $data->id;
            $adjustment->save();

            foreach ($data->lines as $position => $line) {
                $variant = $variants[$line->variantId];
                $counted = $line->mode === AdjustmentMode::Set ? BigDecimal::of($line->quantity) : null;
                $change = $counted === null
                    ? self::change($line, BigDecimal::zero())
                    : $counted->minus($this->ledger->lockedLevel($store->id, $variant->id));

                $saved = StockAdjustmentLine::query()->create([
                    'adjustment_id' => $adjustment->id,
                    'position' => $position + 1,
                    'variant_id' => $variant->id,
                    'quantity' => (string) $change,
                    'counted_quantity' => $counted === null ? null : (string) $counted,
                    'unit_cost_minor' => $variant->cost_minor,
                ]);

                if (! $change->isZero()) {
                    $this->ledger->move(new StockMove(
                        storeId: $store->id,
                        variantId: $variant->id,
                        quantity: $change,
                        reason: $data->reason->value,
                        sourceType: 'adjustment',
                        sourceId: $adjustment->id,
                        sourceLineId: $saved->id,
                        occurredAt: $adjustment->occurred_at,
                        membershipId: $by->id,
                        unitCostMinor: $variant->cost_minor,
                    ));
                }
            }

            $this->audit->record('stock.adjusted', $adjustment, after: [
                'shop' => $store->name,
                'reason' => $data->reason->value,
                'lines' => count($data->lines),
            ]);

            return $adjustment;
        });
    }

    /**
     * Writes a till's adjustment as the till made it, with its device, its
     * approver and its time, and flags what does not match. Returns the
     * flag reasons. The same id saves nothing twice.
     *
     * @return list<string>
     */
    public function fromTill(TillAdjustmentData $data): array
    {
        return DB::transaction(function () use ($data): array {
            if (StockAdjustment::query()->whereKey($data->id)->exists()) {
                return [];
            }

            /** @var array<string, list<string>> $flags Reason => the lines it is about */
            $flags = [];
            $flag = function (AdjustmentFlagReason $reason, ?string $lineId = null) use (&$flags): void {
                $flags[$reason->value] ??= [];

                if ($lineId !== null) {
                    $flags[$reason->value][] = $lineId;
                }
            };

            $store = Store::query()->find($data->storeId);

            if ($store === null || $store->archived_at !== null) {
                $flag(AdjustmentFlagReason::ShopArchived);
            }

            $person = $data->membershipId === null ? null : Membership::query()->with('role')->find($data->membershipId);
            $approver = $data->approvedById === null ? null : Membership::query()->with('role')->find($data->approvedById);

            if ($data->membershipId !== null && $person === null) {
                $flag(AdjustmentFlagReason::UnknownPerson);
            }

            if (! self::mayAdjust($person, $approver)) {
                $flag(AdjustmentFlagReason::ApprovalMissing);
            }

            if ($data->reason->needsNote() && trim($data->note ?? '') === '') {
                $flag(AdjustmentFlagReason::NoteMissing);
            }

            $adjustment = new StockAdjustment([
                'store_id' => $data->storeId,
                'device_id' => $data->deviceId,
                'membership_id' => $person?->id,
                'approved_by_membership_id' => $approver?->id,
                'reason' => $data->reason,
                'note' => $data->note,
                'occurred_at' => $data->occurredAt,
            ]);
            $adjustment->id = $data->id;
            $adjustment->save();

            $variants = ProductVariant::query()->with('product')
                ->whereIn('id', array_map(fn (TillAdjustmentLineData $line): string => $line->variantId, $data->lines))
                ->get()->keyBy('id');

            foreach ($data->lines as $line) {
                $variant = $variants->get($line->variantId);
                $change = BigDecimal::of($line->quantity);
                $moves = ! $change->isZero();

                if ($variant === null) {
                    $flag(AdjustmentFlagReason::UnknownItem, $line->id);
                    $moves = false;
                } elseif (! $variant->track_stock) {
                    $flag(AdjustmentFlagReason::NotTracked, $line->id);
                    $moves = false;
                } elseif ($variant->archived_at !== null || $variant->product->archived_at !== null) {
                    $flag(AdjustmentFlagReason::ArchivedItem, $line->id);
                }

                if ($change->isZero() || ($variant !== null && ! $variant->unit->accepts((string) $change->abs()))) {
                    $flag(AdjustmentFlagReason::InvalidQuantity, $line->id);
                }

                if (! $change->isZero() && ! $data->reason->allows($change->isPositive() ? AdjustmentMode::Add : AdjustmentMode::Remove)) {
                    $flag(AdjustmentFlagReason::ReasonMismatch, $line->id);
                }

                $saved = new StockAdjustmentLine([
                    'adjustment_id' => $adjustment->id,
                    'position' => $line->position,
                    'variant_id' => $line->variantId,
                    'quantity' => (string) $change,
                    'counted_quantity' => null,
                    'unit_cost_minor' => $variant?->cost_minor,
                ]);
                $saved->id = $line->id;
                $saved->save();

                if ($moves) {
                    $this->ledger->move(new StockMove(
                        storeId: $data->storeId,
                        variantId: $line->variantId,
                        quantity: $change,
                        reason: $data->reason->value,
                        sourceType: 'adjustment',
                        sourceId: $adjustment->id,
                        sourceLineId: $saved->id,
                        occurredAt: $data->occurredAt,
                        membershipId: $person?->id,
                        unitCostMinor: $variant->cost_minor,
                    ));
                }
            }

            $this->audit->record('stock.adjusted', $adjustment, after: [
                'shop' => $store?->name,
                'reason' => $data->reason->value,
                'lines' => count($data->lines),
                'till' => self::text(Device::query()->whereKey($data->deviceId)->value('name')),
                'approver' => $approver?->display_name,
            ]);

            foreach ($flags as $reason => $lines) {
                StockAdjustmentFlag::query()->create([
                    'adjustment_id' => $adjustment->id,
                    'reason' => $reason,
                    'details' => ['lines' => $lines],
                ]);
            }

            return array_keys($flags);
        });
    }

    /**
     * EMP-05: the person may adjust stock, or someone who may adjust stock
     * and give approvals approved it.
     */
    private static function mayAdjust(?Membership $person, ?Membership $approver): bool
    {
        return ($person !== null && $person->can(Permission::AdjustStock))
            || ($approver !== null && $approver->can(Permission::AdjustStock) && $approver->can(Permission::ApproveOverrides));
    }

    /**
     * The change a line makes from a level: the quantity added or removed,
     * or for a count, the count less the level.
     */
    private static function change(AdjustmentLineData $line, BigDecimal $now): BigDecimal
    {
        $quantity = BigDecimal::of($line->quantity);

        return match ($line->mode) {
            AdjustmentMode::Add => $quantity,
            AdjustmentMode::Remove => $quantity->negated(),
            AdjustmentMode::Set => $quantity->minus($now),
        };
    }

    private function store(AdjustmentData $data): Store
    {
        $store = Store::query()->whereKey($data->storeId)->whereNull('archived_at')->first();

        if ($store === null) {
            throw ValidationException::withMessages(['store_id' => __('Choose one of your open shops.')]);
        }

        return $store;
    }

    /**
     * The lines' variants by id, checked: active, tracking stock, and with
     * a quantity their unit takes (whole for items sold each). A count may
     * be zero; anything added or removed is above zero.
     *
     * @return array<string, ProductVariant>
     */
    private function variants(AdjustmentData $data): array
    {
        $ids = array_map(fn (AdjustmentLineData $line): string => $line->variantId, $data->lines);
        $found = ProductVariant::query()->with('product')->whereIn('id', $ids)->get()->keyBy('id');
        $errors = [];

        foreach ($data->lines as $i => $line) {
            $variant = $found->get($line->variantId);

            if ($variant === null || $variant->archived_at !== null || $variant->product->archived_at !== null) {
                $errors["lines.{$i}.variant_id"] = __('This item is not in your products, or is archived.');
            } elseif (! $variant->track_stock) {
                $errors["lines.{$i}.variant_id"] = __('This item does not keep stock. Turn on "Track stock" on the product first.');
            } elseif (! ($line->mode === AdjustmentMode::Set && BigDecimal::of($line->quantity)->isZero()) && ! $variant->unit->accepts($line->quantity)) {
                $errors["lines.{$i}.quantity"] = $variant->unit->allowsFractions()
                    ? __('Enter a quantity above zero, with up to 3 decimals.')
                    : __('Enter a whole number above zero.');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        /** @var array<string, ProductVariant> */
        return $found->all();
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}

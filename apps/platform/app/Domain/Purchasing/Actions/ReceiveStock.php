<?php

namespace App\Domain\Purchasing\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Catalogue\Models\PriceChange;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantPack;
use App\Domain\Identity\Models\Membership;
use App\Domain\Money\ExchangeRates;
use App\Domain\Money\PurchaseCost;
use App\Domain\Money\WeightedAverageCost;
use App\Domain\Purchasing\Data\PreparedLine;
use App\Domain\Purchasing\Data\ReceiptData;
use App\Domain\Purchasing\Data\ReceiptLineData;
use App\Domain\Purchasing\Data\ReversalData;
use App\Domain\Purchasing\Models\GoodsReceipt;
use App\Domain\Purchasing\Models\GoodsReceiptLine;
use App\Domain\Purchasing\Models\PurchaseOrder;
use App\Domain\Purchasing\Models\Supplier;
use App\Domain\Purchasing\Models\SupplierItem;
use App\Domain\Stock\Models\StockLevel;
use App\Domain\Stock\Quantity;
use App\Domain\Stock\StockItems;
use App\Domain\Stock\StockLedger;
use App\Domain\Stock\StockMove;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\BusinessCurrency;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Brick\Money\Exception\MoneyException;
use Brick\Money\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * SUP-03, SUP-04, ADR 0028: goods received into one shop. Each line adds
 * its base units through the stock ledger at its cost per base unit, and
 * sets the item's cost to its weighted average over the stock in every
 * shop, worked out from the line's base total once, when it is saved, and
 * never again. The item rows are locked while that happens, so two
 * receipts for the same item take turns.
 *
 * A receipt is never edited. reverse() undoes chosen lines in full with a
 * new receipt, at the original's stored rate and amounts, each line at most
 * once; it takes the line's value back out of the average. One transaction
 * and one audit entry each; the same id saves nothing twice. Works in the
 * current business.
 */
final readonly class ReceiveStock
{
    public const int MAX_LINES = 200;

    public function __construct(
        private StockLedger $ledger,
        private Audit $audit,
        private TenantContext $tenant,
    ) {}

    /**
     * What the receipt would do, saving nothing. Costs only when asked for.
     *
     * @return array<string, mixed>
     */
    public function preview(ReceiptData $data, bool $withCosts): array
    {
        $base = $this->baseCurrency();
        $this->store($data->storeId);
        $this->supplier($data->supplierId);
        $lines = $this->prepare($data, $base);
        $ids = array_values(array_unique(array_map(fn (PreparedLine $line): string => $line->variant->id, $lines)));
        $shopLevels = StockLevel::query()->where('store_id', $data->storeId)->whereIn('variant_id', $ids)->pluck('quantity', 'variant_id');
        $onHand = $this->onHand($ids);
        $costs = [];
        $rows = [];

        foreach ($lines as $line) {
            $id = $line->variant->id;
            $now = BigDecimal::of(self::text($shopLevels->get($id)) ?? '0');
            $before = array_key_exists($id, $costs) ? $costs[$id] : self::money($line->variant->cost_minor, $base);
            $after = WeightedAverageCost::afterReceipt($onHand[$id] ?? '0', $before, $line->units, $line->totalInBase);
            $costs[$id] = $after;
            $onHand[$id] = BigDecimal::of($onHand[$id] ?? '0')->plus($line->units);
            $shopLevels->put($id, (string) $now->plus($line->units));

            $rows[] = [
                'variant_id' => $id,
                'name' => StockItems::name($line->variant),
                'sku' => $line->variant->sku,
                'unit' => $line->variant->unit->value,
                'pack' => $line->pack?->name,
                'quantity' => Quantity::show($line->quantity),
                'units' => Quantity::show($line->units),
                'now' => Quantity::show($now),
                'after' => Quantity::show($now->plus($line->units)),
                'total' => (string) $line->total->getAmount(),
                'cost_now' => $withCosts && $before !== null ? (string) $before->getAmount() : null,
                'cost_after' => $withCosts ? (string) $after->getAmount() : null,
            ];
        }

        return [
            'lines' => $rows,
            'total' => (string) PurchaseCost::total(array_map(fn (PreparedLine $line): Money => $line->total, $lines), $data->currency)->getAmount(),
            'total_in_base' => $withCosts ? (string) PurchaseCost::total(array_map(fn (PreparedLine $line): Money => $line->totalInBase, $lines), $base)->getAmount() : null,
            'currency' => $data->currency,
            'base_currency' => $base,
        ];
    }

    public function handle(ReceiptData $data, Membership $by): GoodsReceipt
    {
        return DB::transaction(function () use ($data, $by): GoodsReceipt {
            $existing = GoodsReceipt::query()->find($data->id);

            if ($existing !== null) {
                return $existing;
            }

            $base = $this->baseCurrency();
            $store = $this->store($data->storeId);
            $supplier = $this->supplier($data->supplierId);
            $order = $this->order($data->purchaseOrderId, $store, $supplier);
            $lines = $this->prepare($data, $base);
            $variants = $this->lockVariants(array_map(fn (PreparedLine $line): string => $line->variant->id, $lines));

            $receipt = new GoodsReceipt([
                'number' => $this->nextNumber(),
                'store_id' => $store->id,
                'supplier_id' => $supplier?->id,
                'supplier_invoice' => $data->supplierInvoice,
                'invoice_date' => $data->invoiceDate,
                'currency' => $data->currency,
                'rate_to_base' => $data->currency === $base ? '1' : $data->rate,
                'total_minor' => self::minor(PurchaseCost::total(array_map(fn (PreparedLine $line): Money => $line->total, $lines), $data->currency)),
                'total_base_minor' => self::minor(PurchaseCost::total(array_map(fn (PreparedLine $line): Money => $line->totalInBase, $lines), $base)),
                'membership_id' => $by->id,
                'note' => $data->note,
                'purchase_order_id' => $order?->id,
                'occurred_at' => now(),
            ]);
            $receipt->id = $data->id;
            $receipt->save();

            $costsChanged = 0;

            foreach ($lines as $position => $line) {
                $variant = $variants[$line->variant->id];
                $before = self::money($variant->cost_minor, $base);
                $after = WeightedAverageCost::afterReceipt($this->onHand([$variant->id])[$variant->id] ?? '0', $before, $line->units, $line->totalInBase);

                $saved = GoodsReceiptLine::query()->create([
                    'receipt_id' => $receipt->id,
                    'position' => $position + 1,
                    'variant_id' => $variant->id,
                    'pack_id' => $line->pack?->id,
                    'pack_factor' => (string) $line->factor,
                    'quantity' => (string) $line->quantity,
                    'base_quantity' => (string) $line->units,
                    'unit_cost_minor' => self::minor($line->unitCost),
                    'total_minor' => self::minor($line->total),
                    'total_base_minor' => self::minor($line->totalInBase),
                    'base_unit_cost_minor' => self::minor($line->unitCostInBase),
                    'cost_before_minor' => $variant->cost_minor,
                    'cost_after_minor' => self::minor($after),
                    'supplier_code' => $line->line->supplierCode,
                ]);

                $this->ledger->move(new StockMove(
                    storeId: $store->id,
                    variantId: $variant->id,
                    quantity: $line->units,
                    reason: 'received',
                    sourceType: 'goods_receipt',
                    sourceId: $receipt->id,
                    sourceLineId: $saved->id,
                    occurredAt: $receipt->occurred_at,
                    membershipId: $by->id,
                    unitCostMinor: self::minor($line->unitCostInBase),
                ));

                $costsChanged += $this->setCost($variant, self::minor($after), $base) ? 1 : 0;

                if ($supplier !== null) {
                    $this->remember($supplier, $line);
                }
            }

            $this->audit->record('stock.received', $receipt, after: [
                'number' => $receipt->label(),
                'shop' => $store->name,
                'supplier' => $supplier?->name,
                'lines' => count($lines),
                'currency' => $data->currency,
                'costs_changed' => $costsChanged,
            ]);

            return $receipt;
        });
    }

    /**
     * Reverses chosen lines of a receipt in full with a new receipt.
     */
    public function reverse(GoodsReceipt $original, ReversalData $data, Membership $by): GoodsReceipt
    {
        return DB::transaction(function () use ($original, $data, $by): GoodsReceipt {
            $existing = GoodsReceipt::query()->find($data->id);

            if ($existing !== null) {
                return $existing;
            }

            if ($original->reverses_receipt_id !== null) {
                throw ValidationException::withMessages(['line_ids' => __('A reversal cannot be reversed. Receive the goods again instead.')]);
            }

            $lines = GoodsReceiptLine::query()
                ->where('receipt_id', $original->id)
                ->whereIn('id', $data->lineIds)
                ->orderBy('position')
                ->get();

            if ($lines->count() !== count(array_unique($data->lineIds))) {
                throw ValidationException::withMessages(['line_ids' => __('Choose lines of this receipt.')]);
            }

            $variants = $this->lockVariants(array_values(array_unique(
                $lines->map(fn (GoodsReceiptLine $line): string => $line->variant_id)->all(),
            )));

            if (GoodsReceiptLine::query()->whereIn('reverses_line_id', $lines->pluck('id'))->exists()) {
                throw ValidationException::withMessages(['line_ids' => __('A line you chose has already been reversed.')]);
            }

            $base = $this->baseCurrency();

            $reversal = new GoodsReceipt([
                'number' => $this->nextNumber(),
                'store_id' => $original->store_id,
                'supplier_id' => $original->supplier_id,
                'supplier_invoice' => $original->supplier_invoice,
                'invoice_date' => $original->invoice_date,
                'currency' => $original->currency,
                'rate_to_base' => $original->rate_to_base,
                'total_minor' => self::takenBack(array_values($lines->map(fn (GoodsReceiptLine $line): int => $line->total_minor)->all()), $original->currency),
                'total_base_minor' => self::takenBack(array_values($lines->map(fn (GoodsReceiptLine $line): int => $line->total_base_minor)->all()), $base),
                'membership_id' => $by->id,
                'note' => $data->note,
                'reverses_receipt_id' => $original->id,
                'occurred_at' => now(),
            ]);
            $reversal->id = $data->id;
            $reversal->save();

            foreach ($lines->values() as $position => $line) {
                $variant = $variants[$line->variant_id] ?? null;
                $before = self::money($variant?->cost_minor, $base);
                $after = $variant === null ? null : WeightedAverageCost::afterReversal(
                    $this->onHand([$variant->id])[$variant->id] ?? '0',
                    $before,
                    $line->base_quantity,
                    Money::ofMinor($line->total_base_minor, $base),
                );

                $saved = GoodsReceiptLine::query()->create([
                    'receipt_id' => $reversal->id,
                    'position' => $position + 1,
                    'variant_id' => $line->variant_id,
                    'pack_id' => $line->pack_id,
                    'pack_factor' => $line->pack_factor,
                    'quantity' => (string) BigDecimal::of($line->quantity)->negated(),
                    'base_quantity' => (string) BigDecimal::of($line->base_quantity)->negated(),
                    'unit_cost_minor' => $line->unit_cost_minor,
                    'total_minor' => self::minor(Money::ofMinor($line->total_minor, $original->currency)->negated()),
                    'total_base_minor' => self::minor(Money::ofMinor($line->total_base_minor, $base)->negated()),
                    'base_unit_cost_minor' => $line->base_unit_cost_minor,
                    'cost_before_minor' => $variant?->cost_minor,
                    'cost_after_minor' => $after === null ? $variant?->cost_minor : self::minor($after),
                    'supplier_code' => $line->supplier_code,
                    'reverses_line_id' => $line->id,
                ]);

                $this->ledger->move(new StockMove(
                    storeId: $original->store_id,
                    variantId: $line->variant_id,
                    quantity: BigDecimal::of($line->base_quantity)->negated(),
                    reason: 'receipt_reversed',
                    sourceType: 'goods_receipt',
                    sourceId: $reversal->id,
                    sourceLineId: $saved->id,
                    occurredAt: $reversal->occurred_at,
                    membershipId: $by->id,
                    unitCostMinor: $line->base_unit_cost_minor,
                ));

                if ($variant !== null && $after !== null) {
                    $this->setCost($variant, self::minor($after), $base);
                }
            }

            $this->audit->record('stock.receipt_reversed', $reversal, after: [
                'number' => $reversal->label(),
                'reverses' => $original->label(),
                'shop' => self::text(Store::query()->whereKey($original->store_id)->value('name')),
                'lines' => $lines->count(),
            ]);

            return $reversal;
        });
    }

    /**
     * The lines checked against the catalogue and costed. Refuses, naming
     * the field, an item that is archived, unknown or not tracked; a pack
     * that is not a bought pack of the item; a quantity its unit or pack
     * does not take; a cost the currency cannot hold; a currency the
     * business does not take, or no rate for one that is not the base.
     *
     * @return list<PreparedLine>
     */
    private function prepare(ReceiptData $data, string $base): array
    {
        $rates = $this->rates($data, $base);
        $found = ProductVariant::query()->with('product')
            ->whereIn('id', array_map(fn (ReceiptLineData $line): string => $line->variantId, $data->lines))
            ->get()->keyBy('id');
        $packs = VariantPack::query()
            ->whereIn('id', array_values(array_filter(array_map(fn (ReceiptLineData $line): ?string => $line->packId, $data->lines))))
            ->get()->keyBy('id');
        $errors = [];
        $prepared = [];

        foreach ($data->lines as $i => $line) {
            $variant = $found->get($line->variantId);
            $pack = $line->packId === null ? null : $packs->get($line->packId);

            if ($variant === null || $variant->archived_at !== null || $variant->product->archived_at !== null) {
                $errors["lines.{$i}.variant_id"] = __('This item is not in your products, or is archived.');

                continue;
            }

            if (! $variant->track_stock) {
                $errors["lines.{$i}.variant_id"] = __('This item does not keep stock. Turn on "Track stock" on the product first.');

                continue;
            }

            if ($line->packId !== null && ($pack === null || $pack->variant_id !== $variant->id || ! $pack->bought || $pack->archived_at !== null)) {
                $errors["lines.{$i}.pack_id"] = __('Choose a pack this item is bought in.');

                continue;
            }

            $quantityOk = $pack === null ? $variant->unit->accepts($line->quantity) : self::wholeAboveZero($line->quantity);

            if (! $quantityOk) {
                $errors["lines.{$i}.quantity"] = $pack === null && $variant->unit->allowsFractions()
                    ? __('Enter a quantity above zero, with up to 3 decimals.')
                    : __('Enter a whole number above zero.');

                continue;
            }

            try {
                $unitCost = Money::of($line->unitCost, $data->currency);
            } catch (MathException|MoneyException) {
                $errors["lines.{$i}.unit_cost"] = __('Enter a cost of zero or more, in :currency.', ['currency' => $data->currency]);

                continue;
            }

            $factor = $pack === null ? BigDecimal::one() : BigDecimal::of($pack->factor);
            $quantity = BigDecimal::of($line->quantity);
            $units = $quantity->multipliedBy($factor)->toScale(3, RoundingMode::Unnecessary);
            $total = PurchaseCost::lineTotal($quantity, $unitCost);
            $totalInBase = PurchaseCost::inBase($total, $rates);

            $prepared[] = new PreparedLine(
                line: $line,
                variant: $variant,
                pack: $pack,
                factor: $factor,
                quantity: $quantity,
                units: $units,
                unitCost: $unitCost,
                total: $total,
                totalInBase: $totalInBase,
                unitCostInBase: PurchaseCost::perUnit($totalInBase, $units),
            );
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $prepared;
    }

    private function rates(ReceiptData $data, string $base): ExchangeRates
    {
        if ($data->currency === $base) {
            return ExchangeRates::of($base, []);
        }

        if (! BusinessCurrency::query()->whereNull('archived_at')->where('currency', $data->currency)->exists()) {
            throw ValidationException::withMessages(['currency' => __('Choose a currency your business takes.')]);
        }

        $rate = $data->rate === null ? null : BigDecimal::of($data->rate);

        if ($rate === null || ! $rate->isPositive()) {
            throw ValidationException::withMessages(['rate' => __('Enter the rate: how many :currency make 1 :base.', ['currency' => $data->currency, 'base' => $base])]);
        }

        return ExchangeRates::of($base, [$data->currency => $rate]);
    }

    private function store(string $storeId): Store
    {
        $store = Store::query()->whereKey($storeId)->whereNull('archived_at')->first();

        if ($store === null) {
            throw ValidationException::withMessages(['store_id' => __('Choose one of your open shops.')]);
        }

        return $store;
    }

    private function supplier(?string $supplierId): ?Supplier
    {
        if ($supplierId === null) {
            return null;
        }

        $supplier = Supplier::query()->active()->whereKey($supplierId)->first();

        if ($supplier === null) {
            throw ValidationException::withMessages(['supplier_id' => __('Choose one of your suppliers, or none.')]);
        }

        return $supplier;
    }

    /**
     * SUP-09: the order the goods were ordered on, from the same supplier
     * for the same shop.
     */
    private function order(?string $orderId, Store $store, ?Supplier $supplier): ?PurchaseOrder
    {
        if ($orderId === null) {
            return null;
        }

        $order = PurchaseOrder::query()->find($orderId);

        if ($order === null || $order->store_id !== $store->id || $order->supplier_id !== $supplier?->id) {
            throw ValidationException::withMessages(['purchase_order_id' => __('backoffice.receipts.create.order_mismatch')]);
        }

        return $order;
    }

    /**
     * The items, locked in a fixed order until the transaction ends, so two
     * receipts that share items never wait on each other in a circle.
     *
     * @param  list<string>  $ids
     * @return array<string, ProductVariant>
     */
    private function lockVariants(array $ids): array
    {
        /** @var array<string, ProductVariant> */
        return ProductVariant::query()
            ->whereIn('id', array_values(array_unique($ids)))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id')
            ->all();
    }

    /**
     * Each item's stock in every shop, as the server holds it now.
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function onHand(array $ids): array
    {
        /** @var Collection<string, mixed> $sums */
        $sums = StockLevel::query()
            ->whereIn('variant_id', $ids)
            ->groupBy('variant_id')
            ->selectRaw('variant_id, sum(quantity) as on_hand')
            ->pluck('on_hand', 'variant_id');

        return array_map(fn (mixed $sum): string => self::text($sum) ?? '0', $sums->all());
    }

    /**
     * The next GRV number in the business. An advisory lock held until the
     * transaction ends makes two receipts at once take turns.
     */
    private function nextNumber(): int
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['goods_receipts:'.$this->tenant->requireBusinessId()]);
        $highest = GoodsReceipt::query()->max('number');

        return (is_numeric($highest) ? (int) $highest : 0) + 1;
    }

    /**
     * Sets the item's cost and records the change in the price history
     * (PRD-10). Returns whether it changed.
     */
    private function setCost(ProductVariant $variant, int $cost, string $base): bool
    {
        $old = $variant->cost_minor;

        if ($old === $cost) {
            return false;
        }

        $variant->cost_minor = $cost;
        $variant->save();

        PriceChange::query()->create([
            'variant_id' => $variant->id,
            'kind' => PriceChange::COST,
            'currency' => $base,
            'old_minor' => $old,
            'new_minor' => $cost,
            'changed_by_user_id' => $this->tenant->userId(),
        ]);

        return true;
    }

    /**
     * SUP-02: what the supplier sells, learned from the receipt. A line
     * without a code keeps the code already known.
     */
    private function remember(Supplier $supplier, PreparedLine $line): void
    {
        $item = SupplierItem::query()->firstOrNew(['supplier_id' => $supplier->id, 'variant_id' => $line->variant->id]);
        $item->fill([
            'supplier_code' => $line->line->supplierCode ?? $item->supplier_code,
            'pack_id' => $line->pack?->id,
            'last_received_at' => now(),
        ]);
        $item->save();
    }

    private function baseCurrency(): string
    {
        return Business::query()->findOrFail($this->tenant->requireBusinessId())->base_currency;
    }

    private static function wholeAboveZero(string $quantity): bool
    {
        return preg_match('/^\d{1,9}(\.0+)?$/D', $quantity) === 1 && BigDecimal::of($quantity)->isPositive();
    }

    private static function money(?int $minor, string $currency): ?Money
    {
        return $minor === null ? null : Money::ofMinor($minor, $currency);
    }

    /**
     * What reversed lines came to, taken back out: the sum of their totals
     * in one currency, negated.
     *
     * @param  list<int>  $minors
     */
    private static function takenBack(array $minors, string $currency): int
    {
        return self::minor(PurchaseCost::total(
            array_map(fn (int $minor): Money => Money::ofMinor($minor, $currency), $minors),
            $currency,
        )->negated());
    }

    private static function minor(Money $money): int
    {
        return $money->getMinorAmount()->toInt();
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) || is_int($value) ? (string) $value : null;
    }
}

<?php

namespace App\Domain\Purchasing\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantPack;
use App\Domain\Identity\Models\Membership;
use App\Domain\Purchasing\Data\OrderData;
use App\Domain\Purchasing\Data\OrderLineData;
use App\Domain\Purchasing\Models\PurchaseOrder;
use App\Domain\Purchasing\Models\PurchaseOrderLine;
use App\Domain\Purchasing\Models\Supplier;
use App\Domain\Purchasing\Models\SupplierItem;
use App\Domain\Stock\Models\StockLevel;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * SUP-09, ADR 0028 part 10: an order list for one supplier and one shop,
 * saved before the owner opens it in their own WhatsApp. Each line keeps
 * the pack asked for and its factor, the supplier's code (SUP-02) and the
 * shop's level and low-stock level at the time, so the order reads the same
 * later. No prices and no money. One transaction and one audit entry; the
 * same id saves nothing twice. Works in the current business.
 */
final readonly class OrderFromSupplier
{
    public const int MAX_LINES = 100;

    public function __construct(
        private Audit $audit,
        private TenantContext $tenant,
    ) {}

    public function handle(OrderData $data, Membership $by): PurchaseOrder
    {
        return DB::transaction(function () use ($data, $by): PurchaseOrder {
            $existing = PurchaseOrder::query()->find($data->id);

            if ($existing !== null) {
                return $existing;
            }

            $store = $this->store($data->storeId);
            $supplier = $this->supplier($data->supplierId);
            $lines = $this->prepare($data);
            $ids = array_values(array_unique(array_map(fn (array $line): string => $line['variant']->id, $lines)));
            $codes = SupplierItem::query()->where('supplier_id', $supplier->id)->whereIn('variant_id', $ids)->pluck('supplier_code', 'variant_id');
            $levels = StockLevel::query()->where('store_id', $store->id)->whereIn('variant_id', $ids)->pluck('quantity', 'variant_id');

            $order = new PurchaseOrder([
                'number' => $this->nextNumber(),
                'store_id' => $store->id,
                'supplier_id' => $supplier->id,
                'status' => PurchaseOrder::SENT,
                'sent_via' => PurchaseOrder::WHATSAPP,
                'sent_to' => $supplier->whatsapp,
                'membership_id' => $by->id,
                'note' => $data->note,
                'sent_at' => now(),
            ]);
            $order->id = $data->id;
            $order->save();

            foreach ($lines as $position => $line) {
                $variant = $line['variant'];
                $code = $codes->get($variant->id);
                $level = $levels->get($variant->id);

                PurchaseOrderLine::query()->create([
                    'order_id' => $order->id,
                    'position' => $position + 1,
                    'variant_id' => $variant->id,
                    'pack_id' => $line['pack']?->id,
                    'pack_factor' => (string) $line['factor'],
                    'quantity' => (string) $line['quantity'],
                    'base_quantity' => (string) $line['quantity']->multipliedBy($line['factor'])->toScale(3, RoundingMode::Unnecessary),
                    'supplier_code' => is_string($code) ? $code : null,
                    'level' => is_string($level) || is_int($level) ? (string) $level : '0',
                    'low_stock_at' => $variant->low_stock_at,
                ]);
            }

            $this->audit->record('supplier.order_sent', $order, after: [
                'number' => $order->label(),
                'supplier' => $supplier->name,
                'shop' => $store->name,
                'lines' => count($lines),
            ]);

            return $order;
        });
    }

    /**
     * The lines checked against the catalogue. Refuses, naming the field, an
     * item that is archived, unknown or not tracked; a pack that is not a
     * bought pack of the item; a quantity its unit or pack does not take.
     *
     * @return list<array{variant: ProductVariant, pack: VariantPack|null, factor: BigDecimal, quantity: BigDecimal}>
     */
    private function prepare(OrderData $data): array
    {
        $found = ProductVariant::query()->with('product')
            ->whereIn('id', array_map(fn (OrderLineData $line): string => $line->variantId, $data->lines))
            ->get()->keyBy('id');
        $packs = VariantPack::query()
            ->whereIn('id', array_values(array_filter(array_map(fn (OrderLineData $line): ?string => $line->packId, $data->lines))))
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

            $prepared[] = [
                'variant' => $variant,
                'pack' => $pack,
                'factor' => $pack === null ? BigDecimal::one() : BigDecimal::of($pack->factor),
                'quantity' => BigDecimal::of($line->quantity),
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $prepared;
    }

    private function store(string $storeId): Store
    {
        $store = Store::query()->whereKey($storeId)->whereNull('archived_at')->first();

        if ($store === null) {
            throw ValidationException::withMessages(['store_id' => __('Choose one of your open shops.')]);
        }

        return $store;
    }

    private function supplier(string $supplierId): Supplier
    {
        $supplier = Supplier::query()->active()->whereKey($supplierId)->first();

        if ($supplier === null) {
            throw ValidationException::withMessages(['supplier_id' => __('backoffice.orders.errors.supplier')]);
        }

        return $supplier;
    }

    /**
     * The next PO number in the business. An advisory lock held until the
     * transaction ends makes two orders at once take turns.
     */
    private function nextNumber(): int
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['purchase_orders:'.$this->tenant->requireBusinessId()]);
        $highest = PurchaseOrder::query()->max('number');

        return (is_numeric($highest) ? (int) $highest : 0) + 1;
    }

    private static function wholeAboveZero(string $quantity): bool
    {
        return preg_match('/^\d{1,9}(\.0+)?$/D', $quantity) === 1 && BigDecimal::of($quantity)->isPositive();
    }
}

<?php

namespace App\Domain\Purchasing;

use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantPack;
use App\Domain\Licensing\LicenceState;
use App\Domain\Purchasing\Actions\OrderFromSupplier;
use App\Domain\Purchasing\Models\GoodsReceiptLine;
use App\Domain\Purchasing\Models\SupplierItem;
use App\Domain\Stock\Quantity;
use App\Domain\Stock\StockItems;
use App\Domain\Stock\StockSearch;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;

/**
 * SUP-09, ADR 0028 part 10: what to put on an order to a supplier for one
 * shop. Items the supplier has delivered before (SUP-02) that are below
 * zero, out or low there (INV-05), by name. Each starts in the pack and
 * quantity last received from that supplier, with their code, and names
 * the item's other suppliers. Reads the current business.
 */
final class OrderSuggestions
{
    /**
     * @return list<array{variant_id: string, name: string, sku: string|null, unit: string, fractions: bool, status: string|null, level: string, low_at: string|null, packs: list<array{id: string, name: string, factor: string}>, pack_id: string|null, quantity: string|null, supplier_code: string|null, others: list<array{name: string, last_at: string}>}>
     */
    public static function for(string $supplierId, string $storeId): array
    {
        $query = StockSearch::query($storeId, status: StockSearch::TO_ORDER)
            ->whereExists(fn (QueryBuilder $item) => $item
                ->from('supplier_items')
                ->whereColumn('supplier_items.variant_id', 'product_variants.id')
                ->where('supplier_items.supplier_id', $supplierId));

        /** @var Collection<int, ProductVariant> $variants */
        $variants = StockSearch::sorted($query, 'name', false)->limit(OrderFromSupplier::MAX_LINES)->get();
        $ids = array_values($variants->map(fn (ProductVariant $variant): string => $variant->id)->all());

        if ($ids === []) {
            return [];
        }

        $packs = VariantPack::query()->whereIn('variant_id', $ids)->where('bought', true)->whereNull('archived_at')->orderBy('position')->get();
        $codes = SupplierItem::query()->where('supplier_id', $supplierId)->whereIn('variant_id', $ids)->pluck('supplier_code', 'variant_id');
        $last = self::lastReceived($supplierId, $ids);
        $others = self::otherSuppliers($supplierId, $ids);

        return array_values($variants->map(function (ProductVariant $variant) use ($packs, $codes, $last, $others): array {
            $onHand = self::text($variant->getAttribute('on_hand')) ?? '0';
            $bought = $packs->where('variant_id', $variant->id)->values();
            $line = $last[$variant->id] ?? null;
            // The pack last received, if the item is still bought in it.
            $usable = $line !== null && ($line->pack_id === null || $bought->contains('id', $line->pack_id));
            $code = $codes->get($variant->id);

            return [
                'variant_id' => $variant->id,
                'name' => StockItems::name($variant),
                'sku' => $variant->sku,
                'unit' => $variant->unit->value,
                'fractions' => $variant->unit->allowsFractions(),
                'status' => StockSearch::status($onHand, $variant->low_stock_at),
                'level' => Quantity::show($onHand),
                'low_at' => $variant->low_stock_at === null ? null : Quantity::show($variant->low_stock_at),
                'packs' => array_values($bought->map(fn (VariantPack $pack): array => [
                    'id' => $pack->id,
                    'name' => $pack->name,
                    'factor' => Quantity::show($pack->factor),
                ])->all()),
                'pack_id' => $usable ? $line->pack_id : null,
                'quantity' => $usable ? Quantity::show($line->quantity) : null,
                'supplier_code' => is_string($code) ? $code : null,
                'others' => $others[$variant->id] ?? [],
            ];
        })->all());
    }

    /**
     * Each item's line on the latest receipt from the supplier, reversals
     * left out.
     *
     * @param  list<string>  $ids
     * @return array<string, GoodsReceiptLine>
     */
    private static function lastReceived(string $supplierId, array $ids): array
    {
        $lines = GoodsReceiptLine::query()
            ->join('goods_receipts', 'goods_receipts.id', '=', 'goods_receipt_lines.receipt_id')
            ->where('goods_receipts.supplier_id', $supplierId)
            ->whereNull('goods_receipts.reverses_receipt_id')
            ->whereIn('goods_receipt_lines.variant_id', $ids)
            ->orderByDesc('goods_receipts.occurred_at')
            ->orderByDesc('goods_receipts.number')
            ->orderByDesc('goods_receipt_lines.position')
            ->select('goods_receipt_lines.*')
            ->get();
        $latest = [];

        foreach ($lines as $line) {
            $latest[$line->variant_id] ??= $line;
        }

        return $latest;
    }

    /**
     * The item's other active suppliers, the latest first, with the day in
     * Harare it was last received from each.
     *
     * @param  list<string>  $ids
     * @return array<string, list<array{name: string, last_at: string}>>
     */
    private static function otherSuppliers(string $supplierId, array $ids): array
    {
        $rows = SupplierItem::query()
            ->join('suppliers', 'suppliers.id', '=', 'supplier_items.supplier_id')
            ->whereNull('suppliers.archived_at')
            ->where('supplier_items.supplier_id', '!=', $supplierId)
            ->whereIn('supplier_items.variant_id', $ids)
            ->orderByDesc('supplier_items.last_received_at')
            ->select('supplier_items.*', 'suppliers.name as supplier_name')
            ->get();
        $others = [];

        foreach ($rows as $row) {
            $others[$row->variant_id][] = [
                'name' => self::text($row->getAttribute('supplier_name')) ?? '',
                'last_at' => $row->last_received_at->setTimezone(LicenceState::timezone())->toDateString(),
            ];
        }

        return $others;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) || is_int($value) ? (string) $value : null;
    }
}

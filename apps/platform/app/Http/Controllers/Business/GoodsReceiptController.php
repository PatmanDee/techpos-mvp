<?php

namespace App\Http\Controllers\Business;

use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantBarcode;
use App\Domain\Catalogue\Models\VariantPack;
use App\Domain\Currency\CurrentRates;
use App\Domain\Licensing\LicenceState;
use App\Domain\Purchasing\Actions\ReceiveStock;
use App\Domain\Purchasing\Models\GoodsReceipt;
use App\Domain\Purchasing\Models\GoodsReceiptLine;
use App\Domain\Purchasing\Models\PurchaseOrder;
use App\Domain\Purchasing\Models\Supplier;
use App\Domain\Purchasing\Models\SupplierItem;
use App\Domain\Stock\Models\StockLevel;
use App\Domain\Stock\Quantity;
use App\Domain\Stock\StockItems;
use App\Domain\Stock\StockPeople;
use App\Domain\Stock\StockSearch;
use App\Domain\Tenancy\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Http\Requests\Business\GoodsReceiptRequest;
use App\Http\Requests\Business\ReceiptReversalRequest;
use App\Http\Requests\Business\SupplierRequest;
use App\Models\User;
use App\Policies\StockPolicy;
use App\Support\Http\Pagination;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * SUP-03, SUP-04, ADR 0028: goods received in the back office. The list (25
 * to a page, by shop and supplier), one receipt with its lines and what
 * reversed them, the form (shop, supplier, invoice, currency and rate, then
 * items found by name, SKU, barcode or the supplier's code; a review, then
 * save) and reversing chosen lines. Costs and amounts only for people who
 * may see costs.
 */
class GoodsReceiptController extends Controller
{
    public const int PER_PAGE = 25;

    /** At most this many items come back from a lookup. */
    private const int LOOKUP = 8;

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', GoodsReceipt::class);

        $seesCosts = $this->seesCosts($request);
        $storeId = self::uuid($request->string('store_id')->value());
        $supplierId = self::uuid($request->string('supplier_id')->value());

        $query = GoodsReceipt::query()
            ->withCount('lines')
            ->when($storeId !== null, fn ($query) => $query->where('store_id', $storeId))
            ->when($supplierId !== null, fn ($query) => $query->where('supplier_id', $supplierId))
            ->latest('occurred_at')
            ->latest('number');

        $page = Pagination::query($query, Pagination::perPage($request, self::PER_PAGE));
        $receipts = $page->getCollection();
        $people = StockPeople::names($receipts->pluck('membership_id'));
        $shops = Store::query()->pluck('name', 'id');
        $suppliers = Supplier::query()->pluck('name', 'id');
        $reversed = GoodsReceipt::query()->whereIn('id', $receipts->pluck('reverses_receipt_id')->filter()->unique()->values())->get()->keyBy('id');

        return Inertia::render('business/stock/receipts/index', [
            'receipts' => array_values($receipts->map(fn (GoodsReceipt $receipt): array => [
                'id' => $receipt->id,
                'number' => $receipt->label(),
                'at' => $receipt->occurred_at->toIso8601String(),
                'shop' => self::text($shops->get($receipt->store_id)),
                'supplier' => $receipt->supplier_id === null ? null : self::text($suppliers->get($receipt->supplier_id)),
                'supplier_invoice' => $receipt->supplier_invoice,
                'currency' => $receipt->currency,
                'total' => $seesCosts ? self::amount($receipt->total_minor, $receipt->currency) : null,
                'lines' => self::count($receipt->getAttribute('lines_count')),
                'by' => $receipt->membership_id === null ? null : ($people[$receipt->membership_id] ?? null),
                'reverses' => $receipt->reverses_receipt_id === null ? null : $reversed->get($receipt->reverses_receipt_id)?->label(),
            ])->all()),
            'pagination' => Pagination::props($page),
            'filters' => ['store_id' => $storeId, 'supplier_id' => $supplierId],
            'shops' => $this->shops(false),
            'suppliers' => array_values(Supplier::query()->orderBy('name')->get()
                ->map(fn (Supplier $supplier): array => ['id' => $supplier->id, 'name' => $supplier->name])->all()),
            'canReceive' => Gate::allows('receive', GoodsReceipt::class),
            'canSeeCosts' => $seesCosts,
        ]);
    }

    public function create(Request $request, CurrentRates $currentRates): Response
    {
        Gate::authorize('receive', GoodsReceipt::class);

        $business = SetTenantContext::requireMembership($request)->business;
        $shops = $this->shops(true);
        $supplierId = self::uuid($request->string('supplier_id')->value());
        $orderId = self::uuid($request->string('order_id')->value());
        $order = $orderId === null ? null : PurchaseOrder::query()->find($orderId);
        $supplierId = $order !== null ? $order->supplier_id : $supplierId;
        $rates = [];

        foreach ($shops as $shop) {
            $rates[$shop['id']] = [];

            foreach ($currentRates->inForce($shop['id']) as $currency => $row) {
                if ($row->rate !== null) {
                    $rates[$shop['id']][$currency] = (string) BigDecimal::of($row->rate)->strippedOfTrailingZeros();
                }
            }
        }

        return Inertia::render('business/stock/receipts/create', [
            'shops' => $shops,
            'suppliers' => $this->activeSuppliers(),
            'currencies' => SupplierRequest::currencies(),
            'baseCurrency' => $business->base_currency,
            'rates' => $rates,
            'start' => [
                'supplier_id' => $supplierId !== null && Supplier::query()->active()->whereKey($supplierId)->exists() ? $supplierId : null,
                'order' => $order === null ? null : $this->orderToReceive($order),
            ],
            'maxLines' => ReceiveStock::MAX_LINES,
            'canSeeCosts' => $this->seesCosts($request),
        ]);
    }

    public function preview(GoodsReceiptRequest $request, ReceiveStock $receive): RedirectResponse
    {
        Inertia::flash('receipt_preview', $receive->preview($request->toData(), $this->seesCosts($request)));

        return back();
    }

    public function store(GoodsReceiptRequest $request, ReceiveStock $receive): RedirectResponse
    {
        $receipt = $receive->handle($request->toData(), SetTenantContext::requireMembership($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Stock received.')]);

        return to_route('business.stock.receipts.show', $receipt);
    }

    public function reverse(ReceiptReversalRequest $request, GoodsReceipt $receipt, ReceiveStock $receive): RedirectResponse
    {
        $reversal = $receive->reverse($receipt, $request->toData(), SetTenantContext::requireMembership($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Lines reversed.')]);

        return to_route('business.stock.receipts.show', $reversal);
    }

    public function show(Request $request, GoodsReceipt $receipt): Response
    {
        Gate::authorize('viewAny', GoodsReceipt::class);

        $business = SetTenantContext::requireMembership($request)->business;
        $base = $business->base_currency;
        $seesCosts = $this->seesCosts($request);
        $receipt->load('lines');
        $variants = ProductVariant::query()->with('product')->whereIn('id', $receipt->lines->pluck('variant_id'))->get()->keyBy('id');
        $packs = VariantPack::query()->whereIn('id', $receipt->lines->pluck('pack_id')->filter())->pluck('name', 'id');
        $reversedLines = GoodsReceiptLine::query()->whereIn('reverses_line_id', $receipt->lines->pluck('id'))->pluck('reverses_line_id')->all();
        $people = StockPeople::names([$receipt->membership_id]);
        $original = $receipt->reverses_receipt_id === null ? null : GoodsReceipt::query()->find($receipt->reverses_receipt_id);
        $order = $receipt->purchase_order_id === null ? null : PurchaseOrder::query()->find($receipt->purchase_order_id);
        $cost = fn (?int $minor, string $currency): ?string => $seesCosts && $minor !== null ? self::amount($minor, $currency) : null;
        $canReverse = Gate::allows('reverse', GoodsReceipt::class)
            && $receipt->reverses_receipt_id === null
            && count($reversedLines) < $receipt->lines->count();

        return Inertia::render('business/stock/receipts/show', [
            'receipt' => [
                'id' => $receipt->id,
                'number' => $receipt->label(),
                'at' => $receipt->occurred_at->toIso8601String(),
                'shop' => self::text(Store::query()->whereKey($receipt->store_id)->value('name')),
                'supplier' => $receipt->supplier_id === null ? null : self::text(Supplier::query()->whereKey($receipt->supplier_id)->value('name')),
                'supplier_invoice' => $receipt->supplier_invoice,
                'invoice_date' => $receipt->invoice_date?->toDateString(),
                'currency' => $receipt->currency,
                'rate' => $receipt->currency === $base ? null : (string) BigDecimal::of($receipt->rate_to_base)->strippedOfTrailingZeros(),
                'note' => $receipt->note,
                'by' => $receipt->membership_id === null ? null : ($people[$receipt->membership_id] ?? null),
                'reverses' => $original === null ? null : ['id' => $original->id, 'number' => $original->label()],
                'order' => $order === null ? null : ['id' => $order->id, 'number' => $order->label(), 'date' => self::harareDay($order)],
                'reversed_by' => array_values(GoodsReceipt::query()->where('reverses_receipt_id', $receipt->id)->orderBy('number')->get()
                    ->map(fn (GoodsReceipt $reversal): string => $reversal->label())->all()),
                'lines' => array_values($receipt->lines->map(function (GoodsReceiptLine $line) use ($variants, $packs, $reversedLines, $receipt, $base, $cost): array {
                    $variant = $variants->get($line->variant_id);

                    return [
                        'id' => $line->id,
                        'variant_id' => $line->variant_id,
                        'name' => $variant === null ? null : StockItems::name($variant),
                        'sku' => $variant?->sku,
                        'unit' => $variant?->unit->value,
                        'pack' => $line->pack_id === null ? null : self::text($packs->get($line->pack_id)),
                        'quantity' => Quantity::show($line->quantity),
                        'units' => Quantity::show($line->base_quantity),
                        'unit_cost' => $cost($line->unit_cost_minor, $receipt->currency),
                        'total' => $cost($line->total_minor, $receipt->currency),
                        'cost_before' => $cost($line->cost_before_minor, $base),
                        'cost_after' => $cost($line->cost_after_minor, $base),
                        'supplier_code' => $line->supplier_code,
                        'reversed' => in_array($line->id, $reversedLines, true),
                    ];
                })->all()),
                'total' => $cost($receipt->total_minor, $receipt->currency),
                'total_in_base' => $receipt->currency === $base ? null : $cost($receipt->total_base_minor, $base),
            ],
            'canReverse' => $canReverse,
            'canSeeCosts' => $seesCosts,
            'baseCurrency' => $base,
        ]);
    }

    /**
     * Items to receive: active products that keep stock, by name, SKU,
     * barcode (a pack's barcode picks that pack) or the supplier's code,
     * with their level in the shop and the packs they are bought in. An
     * item the supplier has sold before starts in the pack last bought.
     */
    public function lookup(Request $request): JsonResponse
    {
        Gate::authorize('receive', GoodsReceipt::class);

        $q = trim($request->string('q')->value());
        $storeId = self::uuid($request->string('store_id')->value());
        $supplierId = self::uuid($request->string('supplier_id')->value());

        if ($q === '' || $storeId === null) {
            return response()->json(['items' => []]);
        }

        $variants = ProductVariant::query()->with('product')
            ->where(function (Builder $inner) use ($q, $supplierId): void {
                StockSearch::matching($inner, $q);

                if ($supplierId !== null) {
                    $inner->orWhereExists(fn (QueryBuilder $item) => $item
                        ->from('supplier_items')
                        ->whereColumn('supplier_items.variant_id', 'product_variants.id')
                        ->where('supplier_items.supplier_id', $supplierId)
                        ->where('supplier_items.supplier_code', 'ilike', addcslashes($q, '%_\\').'%'));
                }
            })
            ->where('track_stock', true)
            ->whereNull('archived_at')
            ->whereHas('product', fn ($product) => $product->whereNull('archived_at'))
            ->limit(self::LOOKUP)
            ->get()
            ->sortBy(fn (ProductVariant $variant): string => StockItems::name($variant))
            ->values();
        $ids = $variants->pluck('id');
        $levels = StockLevel::query()->where('store_id', $storeId)->whereIn('variant_id', $ids)->pluck('quantity', 'variant_id');
        $packs = VariantPack::query()->whereIn('variant_id', $ids)->where('bought', true)->whereNull('archived_at')->orderBy('position')->get();
        $scanned = VariantBarcode::query()->where('barcode', $q)->whereNotNull('pack_id')->first();
        // Without a supplier, nothing is known: whereIn on no ids finds no rows.
        $known = SupplierItem::query()->whereIn('supplier_id', array_filter([$supplierId]))->whereIn('variant_id', $ids)->get()->keyBy('variant_id');

        return response()->json(['items' => array_values($variants->map(function (ProductVariant $variant) use ($levels, $packs, $scanned, $known): array {
            $bought = $packs->where('variant_id', $variant->id)->values();
            $item = $known->get($variant->id);
            $packId = $scanned !== null && $scanned->variant_id === $variant->id ? $scanned->pack_id : $item?->pack_id;

            return [
                'variant_id' => $variant->id,
                'name' => StockItems::name($variant),
                'sku' => $variant->sku,
                'unit' => $variant->unit->value,
                'fractions' => $variant->unit->allowsFractions(),
                'level' => Quantity::show(self::text($levels->get($variant->id)) ?? '0'),
                'packs' => array_values($bought->map(fn (VariantPack $pack): array => [
                    'id' => $pack->id,
                    'name' => $pack->name,
                    'factor' => Quantity::show($pack->factor),
                ])->all()),
                'pack_id' => $packId !== null && $bought->contains('id', $packId) ? $packId : null,
                'supplier_code' => $item?->supplier_code,
            ];
        })->all())])->header('Cache-Control', 'no-store, private');
    }

    /**
     * SUP-09: an order to receive against, its lines as the form adds found
     * items: in the pack and quantity asked for, with the item's level in
     * the order's shop now. Items no longer kept, and packs no longer bought,
     * are left out.
     *
     * @return array<string, mixed>
     */
    private function orderToReceive(PurchaseOrder $order): array
    {
        $order->load('lines');
        $ids = $order->lines->pluck('variant_id');
        $variants = ProductVariant::query()->with('product')->whereIn('id', $ids)
            ->where('track_stock', true)->whereNull('archived_at')
            ->whereHas('product', fn ($product) => $product->whereNull('archived_at'))
            ->get()->keyBy('id');
        $levels = StockLevel::query()->where('store_id', $order->store_id)->whereIn('variant_id', $ids)->pluck('quantity', 'variant_id');
        $packs = VariantPack::query()->whereIn('variant_id', $ids)->where('bought', true)->whereNull('archived_at')->orderBy('position')->get();
        $lines = [];

        foreach ($order->lines as $line) {
            $variant = $variants->get($line->variant_id);

            if ($variant === null) {
                continue;
            }

            $bought = $packs->where('variant_id', $variant->id)->values();
            $packId = $line->pack_id !== null && $bought->contains('id', $line->pack_id) ? $line->pack_id : null;

            $lines[] = [
                'item' => [
                    'variant_id' => $variant->id,
                    'name' => StockItems::name($variant),
                    'sku' => $variant->sku,
                    'unit' => $variant->unit->value,
                    'fractions' => $variant->unit->allowsFractions(),
                    'level' => Quantity::show(self::text($levels->get($variant->id)) ?? '0'),
                    'packs' => array_values($bought->map(fn (VariantPack $pack): array => [
                        'id' => $pack->id,
                        'name' => $pack->name,
                        'factor' => Quantity::show($pack->factor),
                    ])->all()),
                    'pack_id' => $packId,
                    'supplier_code' => $line->supplier_code,
                ],
                'pack_id' => $packId,
                // A pack no longer bought: the same stock in single units.
                'quantity' => Quantity::show($packId === $line->pack_id ? $line->quantity : $line->base_quantity),
                'supplier_code' => $line->supplier_code,
            ];
        }

        return [
            'id' => $order->id,
            'number' => $order->label(),
            'store_id' => $order->store_id,
            'date' => self::harareDay($order),
            'lines' => $lines,
        ];
    }

    private static function harareDay(PurchaseOrder $order): string
    {
        return $order->sent_at->setTimezone(LicenceState::timezone())->toDateString();
    }

    /**
     * @return list<array{id: string, name: string, currency: string|null}>
     */
    private function activeSuppliers(): array
    {
        return array_values(Supplier::query()->active()->orderBy('name')->get()
            ->map(fn (Supplier $supplier): array => ['id' => $supplier->id, 'name' => $supplier->name, 'currency' => $supplier->currency])
            ->all());
    }

    /**
     * @return list<array{id: string, name: string, code: string}>
     */
    private function shops(bool $openOnly): array
    {
        return array_values(Store::query()
            ->when($openOnly, fn ($query) => $query->whereNull('archived_at'))
            ->orderBy('name')
            ->get()
            ->map(fn (Store $shop): array => ['id' => $shop->id, 'name' => $shop->name, 'code' => $shop->code])
            ->all());
    }

    private function seesCosts(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User && StockPolicy::seesCosts($user);
    }

    private static function amount(int $minor, string $currency): string
    {
        return (string) Money::ofMinor($minor, $currency)->getAmount();
    }

    private static function uuid(string $value): ?string
    {
        return Str::isUuid($value) ? $value : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /** A count from withCount(), which the driver may give as a string. */
    private static function count(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}

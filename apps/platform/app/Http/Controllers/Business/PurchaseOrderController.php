<?php

namespace App\Http\Controllers\Business;

use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantPack;
use App\Domain\Purchasing\Actions\OrderFromSupplier;
use App\Domain\Purchasing\Models\GoodsReceipt;
use App\Domain\Purchasing\Models\PurchaseOrder;
use App\Domain\Purchasing\Models\PurchaseOrderLine;
use App\Domain\Purchasing\Models\Supplier;
use App\Domain\Purchasing\OrderSuggestions;
use App\Domain\Purchasing\SupplierOrderMessage;
use App\Domain\Stock\Quantity;
use App\Domain\Stock\StockItems;
use App\Domain\Stock\StockPeople;
use App\Domain\Tenancy\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Http\Requests\Business\PurchaseOrderRequest;
use App\Support\Http\Pagination;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * SUP-09, ADR 0028 part 10: orders to suppliers in the back office. The list
 * (25 to a page, by shop and supplier), the form (a supplier and a shop,
 * then what they sell that is low there, in their pack and code, and any
 * other item), and one order with its WhatsApp message and link, and the
 * deliveries received against it. No prices.
 */
class PurchaseOrderController extends Controller
{
    public const int PER_PAGE = 25;

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', PurchaseOrder::class);

        $storeId = self::uuid($request->string('store_id')->value());
        $supplierId = self::uuid($request->string('supplier_id')->value());

        $query = PurchaseOrder::query()
            ->withCount('lines')
            ->when($storeId !== null, fn ($query) => $query->where('store_id', $storeId))
            ->when($supplierId !== null, fn ($query) => $query->where('supplier_id', $supplierId))
            ->latest('sent_at')
            ->latest('number');

        $page = Pagination::query($query, Pagination::perPage($request, self::PER_PAGE));
        $orders = $page->getCollection();
        $people = StockPeople::names($orders->pluck('membership_id'));
        $shops = Store::query()->pluck('name', 'id');
        $suppliers = Supplier::query()->pluck('name', 'id');
        $receipts = GoodsReceipt::query()->whereIn('purchase_order_id', $orders->pluck('id'))->orderBy('number')->get();

        return Inertia::render('business/stock/orders/index', [
            'orders' => array_values($orders->map(fn (PurchaseOrder $order): array => [
                'id' => $order->id,
                'number' => $order->label(),
                'at' => $order->sent_at->toIso8601String(),
                'shop' => self::text($shops->get($order->store_id)),
                'supplier' => self::text($suppliers->get($order->supplier_id)),
                'lines' => self::count($order->getAttribute('lines_count')),
                'by' => $order->membership_id === null ? null : ($people[$order->membership_id] ?? null),
                'received' => array_values($receipts->where('purchase_order_id', $order->id)->map(fn (GoodsReceipt $receipt): string => $receipt->label())->all()),
            ])->all()),
            'pagination' => Pagination::props($page),
            'filters' => ['store_id' => $storeId, 'supplier_id' => $supplierId],
            'shops' => $this->shops(false),
            'suppliers' => array_values(Supplier::query()->orderBy('name')->get()
                ->map(fn (Supplier $supplier): array => ['id' => $supplier->id, 'name' => $supplier->name])->all()),
            'canOrder' => Gate::allows('receive', PurchaseOrder::class),
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('receive', PurchaseOrder::class);

        $shops = $this->shops(true);
        $suppliers = Supplier::query()->active()->orderBy('name')->get();
        $supplierId = self::uuid($request->string('supplier_id')->value());
        $supplierId = $supplierId !== null && $suppliers->contains('id', $supplierId) ? $supplierId : null;
        $storeId = self::uuid($request->string('store_id')->value());
        $storeId = $storeId !== null && in_array($storeId, array_column($shops, 'id'), true)
            ? $storeId
            : (count($shops) === 1 ? $shops[0]['id'] : null);

        return Inertia::render('business/stock/orders/create', [
            'shops' => $shops,
            'suppliers' => array_values($suppliers
                ->map(fn (Supplier $supplier): array => ['id' => $supplier->id, 'name' => $supplier->name, 'whatsapp' => $supplier->whatsapp])
                ->all()),
            'start' => ['supplier_id' => $supplierId, 'store_id' => $storeId],
            'suggestions' => $supplierId === null || $storeId === null ? [] : OrderSuggestions::for($supplierId, $storeId),
            'maxLines' => OrderFromSupplier::MAX_LINES,
        ]);
    }

    public function store(PurchaseOrderRequest $request, OrderFromSupplier $order): RedirectResponse
    {
        $saved = $order->handle($request->toData(), SetTenantContext::requireMembership($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('backoffice.orders.saved')]);

        return to_route('business.stock.orders.show', $saved);
    }

    public function show(PurchaseOrder $order): Response
    {
        Gate::authorize('viewAny', PurchaseOrder::class);

        $order->load('lines');
        $variants = ProductVariant::query()->with('product')->whereIn('id', $order->lines->pluck('variant_id'))->get()->keyBy('id');
        $packs = VariantPack::query()->whereIn('id', $order->lines->pluck('pack_id')->filter())->pluck('name', 'id');
        $people = StockPeople::names([$order->membership_id]);
        $supplier = Supplier::query()->find($order->supplier_id);
        $message = SupplierOrderMessage::text($order);

        return Inertia::render('business/stock/orders/show', [
            'order' => [
                'id' => $order->id,
                'number' => $order->label(),
                'at' => $order->sent_at->toIso8601String(),
                'shop' => self::text(Store::query()->whereKey($order->store_id)->value('name')),
                'supplier' => $supplier === null ? null : ['id' => $supplier->id, 'name' => $supplier->name],
                'sent_to' => $order->sent_to,
                'note' => $order->note,
                'by' => $order->membership_id === null ? null : ($people[$order->membership_id] ?? null),
                'lines' => array_values($order->lines->map(function (PurchaseOrderLine $line) use ($variants, $packs): array {
                    $variant = $variants->get($line->variant_id);

                    return [
                        'id' => $line->id,
                        'variant_id' => $line->variant_id,
                        'name' => $variant === null ? null : StockItems::name($variant),
                        'sku' => $variant?->sku,
                        'unit' => $variant?->unit->value,
                        'pack' => $line->pack_id === null ? null : self::text($packs->get($line->pack_id)),
                        'factor' => Quantity::show($line->pack_factor),
                        'quantity' => Quantity::show($line->quantity),
                        'units' => Quantity::show($line->base_quantity),
                        'supplier_code' => $line->supplier_code,
                        'level' => Quantity::show($line->level),
                        'low_at' => $line->low_stock_at === null ? null : Quantity::show($line->low_stock_at),
                    ];
                })->all()),
                'receipts' => array_values(GoodsReceipt::query()->where('purchase_order_id', $order->id)->orderBy('number')->get()
                    ->map(fn (GoodsReceipt $receipt): array => ['id' => $receipt->id, 'number' => $receipt->label()])->all()),
            ],
            'message' => $message,
            'link' => SupplierOrderMessage::link($order->sent_to, $message),
            'canReceive' => Gate::allows('receive', GoodsReceipt::class),
        ]);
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

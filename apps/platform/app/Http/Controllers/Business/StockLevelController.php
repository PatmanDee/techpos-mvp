<?php

namespace App\Http\Controllers\Business;

use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Licensing\LicenceState;
use App\Domain\Money\StockValue;
use App\Domain\Purchasing\Models\GoodsReceipt;
use App\Domain\Purchasing\Models\PurchaseOrder;
use App\Domain\Sales\Models\Refund;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleVoid;
use App\Domain\Stock\AdjustmentReason;
use App\Domain\Stock\Models\StockAdjustment;
use App\Domain\Stock\Models\StockCount;
use App\Domain\Stock\Models\StockLevel;
use App\Domain\Stock\Models\StockMovement;
use App\Domain\Stock\Quantity;
use App\Domain\Stock\StockItems;
use App\Domain\Stock\StockPeople;
use App\Domain\Stock\StockSearch;
use App\Domain\Tenancy\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Models\User;
use App\Policies\StockPolicy;
use App\Support\Http\Pagination;
use App\Support\Http\Sorting;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * INV-01, INV-05, INV-06, INV-07, INV-08, LOC-03, ADR 0027: stock on hand
 * in one shop or all shops together, 50 to a page, with the figures above
 * it; and one item's stock in each shop with its movements, filtered by
 * shop, type, person and dates (days in Harare), 25 to a page. Values only
 * for people who may see costs, at the stored cost.
 */
class StockLevelController extends Controller
{
    public const int PER_PAGE = 50;

    public const int MOVEMENTS_PER_PAGE = 25;

    /** The movement types the history filters by. */
    private const array TYPES = ['sale', 'refund', 'void', 'adjustment', 'goods_receipt', 'stock_count'];

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', StockLevel::class);

        $business = SetTenantContext::requireMembership($request)->business;
        $seesCosts = $this->seesCosts($request);
        $shops = $this->shops();
        $storeId = $this->shopFilter($request, $shops);
        $q = trim($request->string('q')->value());
        $categoryId = $request->string('category_id')->value();
        $categoryId = Str::isUuid($categoryId) ? $categoryId : null;
        $status = $request->string('status')->value();
        $status = in_array($status, StockSearch::STATUSES, true) ? $status : null;
        $sorting = Sorting::from($request, StockSearch::SORTS, 'name');

        $page = Pagination::query(
            StockSearch::sorted(StockSearch::query($storeId, $q, $categoryId, $status), $sorting->key, $sorting->descending),
            Pagination::perPage($request, self::PER_PAGE),
        );

        $props = [
            'items' => array_values(array_map(function (ProductVariant $variant) use ($seesCosts, $business): array {
                $onHand = self::text($variant->getAttribute('on_hand')) ?? '0';
                $lastMoved = $variant->getAttribute('last_moved_at');

                return [
                    'variant_id' => $variant->id,
                    'product_id' => $variant->product_id,
                    'name' => StockItems::name($variant),
                    'category' => $variant->product->category?->name,
                    'sku' => $variant->sku,
                    'unit' => $variant->unit->value,
                    'on_hand' => Quantity::show($onHand),
                    'low_stock_at' => $variant->low_stock_at === null ? null : Quantity::show($variant->low_stock_at),
                    'status' => StockSearch::status($onHand, $variant->low_stock_at),
                    'last_moved_at' => is_string($lastMoved) ? CarbonImmutable::parse($lastMoved)->toIso8601String() : null,
                    'value' => $seesCosts && $variant->cost_minor !== null
                        ? (string) StockValue::of($onHand, Money::ofMinor($variant->cost_minor, $business->base_currency))->getAmount()
                        : null,
                ];
            }, $page->items())),
            'pagination' => Pagination::props($page),
            'sort' => $sorting->props(),
            'summary' => StockSearch::counts($storeId),
            'shops' => $shops,
            'categories' => array_values(Category::query()->whereNull('archived_at')->orderBy('name')->get()
                ->map(fn (Category $category): array => ['id' => $category->id, 'name' => $category->name])->all()),
            'filters' => [
                'store_id' => $storeId,
                'q' => $q,
                'category_id' => $categoryId,
                'status' => $status,
            ],
            'canAdjust' => Gate::allows('adjust', StockAdjustment::class),
            // SUP-09: order what is low from a supplier.
            'canOrder' => Gate::allows('receive', PurchaseOrder::class),
            'canSeeCosts' => $seesCosts,
            'baseCurrency' => $business->base_currency,
        ];

        if ($seesCosts) {
            // Every item's stock at its cost: loaded after the page shows.
            $props['stockValue'] = Inertia::defer(fn (): array => $this->stockValue($storeId, $business->base_currency));
        }

        return Inertia::render('business/stock/index', $props);
    }

    public function show(Request $request, ProductVariant $variant): Response
    {
        Gate::authorize('viewAny', StockLevel::class);

        $business = SetTenantContext::requireMembership($request)->business;
        $seesCosts = $this->seesCosts($request);
        $variant->load('product');
        $shops = $this->shops();
        $levels = StockLevel::query()->where('variant_id', $variant->id)->get()->keyBy('store_id');

        $storeId = $request->string('store_id')->value();
        $storeId = in_array($storeId, array_column($shops, 'id'), true) ? $storeId : null;
        $type = $request->string('type')->value();
        $type = in_array($type, self::TYPES, true) ? $type : null;
        $person = $request->string('person')->value();
        $person = Str::isUuid($person) ? $person : null;
        $from = self::day($request->string('from')->value());
        $to = self::day($request->string('to')->value());

        $query = StockMovement::query()
            ->where('variant_id', $variant->id)
            ->when($storeId !== null, fn ($query) => $query->where('store_id', $storeId))
            ->when($type !== null, fn ($query) => $query->where('source_type', $type))
            ->when($person !== null, fn ($query) => $query->where('membership_id', $person))
            ->when($from !== null, fn ($query) => $query->where('occurred_at', '>=', $from?->utc()))
            ->when($to !== null, fn ($query) => $query->where('occurred_at', '<', $to?->addDay()->utc()))
            ->latest('occurred_at')
            ->latest('id');

        $page = Pagination::query($query, Pagination::perPage($request, self::MOVEMENTS_PER_PAGE));

        return Inertia::render('business/stock/show', [
            'item' => [
                'variant_id' => $variant->id,
                'product_id' => $variant->product_id,
                'name' => StockItems::name($variant),
                'sku' => $variant->sku,
                'unit' => $variant->unit->value,
                'track_stock' => $variant->track_stock,
                'low_stock_at' => $variant->low_stock_at === null ? null : Quantity::show($variant->low_stock_at),
                'archived' => $variant->archived_at !== null || $variant->product->archived_at !== null,
            ],
            'levels' => array_map(function (array $shop) use ($levels, $variant): array {
                $level = $levels->get($shop['id']);
                $onHand = $level->quantity ?? '0';

                return [
                    ...$shop,
                    'on_hand' => Quantity::show($onHand),
                    'status' => StockSearch::status($onHand, $variant->low_stock_at),
                    'last_moved_at' => $level?->last_moved_at->toIso8601String(),
                ];
            }, $shops),
            'total' => Quantity::show((string) array_reduce(
                $levels->all(),
                fn (BigDecimal $sum, StockLevel $level): BigDecimal => in_array($level->store_id, array_column($shops, 'id'), true) ? $sum->plus($level->quantity) : $sum,
                BigDecimal::zero(),
            )),
            'value' => $seesCosts && $variant->cost_minor !== null
                ? (string) StockValue::onHand(
                    $levels->filter(fn (StockLevel $level): bool => in_array($level->store_id, array_column($shops, 'id'), true))
                        ->map(fn (StockLevel $level): array => [$level->quantity, Money::ofMinor((int) $variant->cost_minor, $business->base_currency)])
                        ->values()
                        ->all(),
                    $business->base_currency,
                )->getAmount()
                : null,
            'movements' => $this->movements($page->getCollection(), $shops),
            'pagination' => Pagination::props($page),
            'filters' => [
                'store_id' => $storeId,
                'type' => $type,
                'person' => $person,
                'from' => $from?->toDateString(),
                'to' => $to?->toDateString(),
            ],
            'types' => self::TYPES,
            'people' => StockPeople::everyone(),
            'canAdjust' => Gate::allows('adjust', StockAdjustment::class),
            'canSeeCosts' => $seesCosts,
            'baseCurrency' => $business->base_currency,
        ]);
    }

    /**
     * The page's movements, each with what it came from: the receipt of a
     * sale, refund or void, the adjustment with its note, or the goods
     * received number.
     *
     * @param  Collection<int, StockMovement>  $movements
     * @param  list<array{id: string, name: string, code: string}>  $shops
     * @return list<array<string, string|null>>
     */
    private function movements(Collection $movements, array $shops): array
    {
        $ids = fn (string $type): array => $movements->where('source_type', $type)->pluck('source_id')->unique()->values()->all();
        $sales = Sale::query()->whereIn('id', $ids('sale'))->pluck('receipt_number', 'id');
        $refunds = Refund::query()->whereIn('id', $ids('refund'))->pluck('receipt_number', 'id');
        $voids = SaleVoid::query()->whereIn('id', $ids('void'))->pluck('sale_id', 'id');
        $voidedSales = Sale::query()->whereIn('id', $voids->values()->all())->pluck('receipt_number', 'id');
        $adjustments = StockAdjustment::query()->whereIn('id', $ids('adjustment'))->get(['id', 'note'])->keyBy('id');
        $receipts = GoodsReceipt::query()->whereIn('id', $ids('goods_receipt'))->get()->keyBy('id');
        $counts = StockCount::query()->whereIn('id', $ids('stock_count'))->get()->keyBy('id');
        $people = StockPeople::names($movements->pluck('membership_id'));
        $shopNames = array_column($shops, 'name', 'id');

        return array_values($movements->map(function (StockMovement $movement) use ($sales, $refunds, $voids, $voidedSales, $adjustments, $receipts, $counts, $people, $shopNames): array {
            $reference = match ($movement->source_type) {
                'sale' => self::text($sales->get($movement->source_id)),
                'refund' => self::text($refunds->get($movement->source_id)),
                'void' => self::text($voidedSales->get(self::text($voids->get($movement->source_id)) ?? '')),
                default => null,
            };

            return [
                'id' => $movement->id,
                'at' => $movement->occurred_at->toIso8601String(),
                'type' => $movement->source_type,
                'reason' => match ($movement->source_type) {
                    'adjustment' => AdjustmentReason::tryFrom($movement->reason)?->value,
                    'goods_receipt', 'stock_count' => $movement->reason,
                    default => null,
                },
                'shop' => $shopNames[$movement->store_id] ?? null,
                'by' => $movement->membership_id === null ? null : ($people[$movement->membership_id] ?? null),
                'change' => Quantity::show($movement->quantity),
                'receipt' => $reference,
                'adjustment_id' => $movement->source_type === 'adjustment' ? $movement->source_id : null,
                'note' => $movement->source_type === 'adjustment' ? $adjustments->get($movement->source_id)?->note : null,
                // ADR 0028: goods received, and their reversals.
                'goods_receipt_id' => $movement->source_type === 'goods_receipt' ? $movement->source_id : null,
                'goods_receipt' => $movement->source_type === 'goods_receipt' ? $receipts->get($movement->source_id)?->label() : null,
                // ADR 0029: count corrections, with the count.
                'stock_count_id' => $movement->source_type === 'stock_count' ? $movement->source_id : null,
                'stock_count' => $movement->source_type === 'stock_count' ? $counts->get($movement->source_id)?->label() : null,
            ];
        })->all());
    }

    /**
     * The value of the stock held (above zero) at each item's cost, and
     * how many items with stock have no cost.
     *
     * @return array{value: string, uncosted: int}
     */
    private function stockValue(?string $storeId, string $currency): array
    {
        $lines = [];
        $uncosted = 0;

        StockSearch::query($storeId)->reorder()->orderBy('product_variants.id')->chunk(500, function (Collection $variants) use (&$lines, &$uncosted, $currency): void {
            foreach ($variants as $variant) {
                $onHand = self::text($variant->getAttribute('on_hand')) ?? '0';

                if ($variant->cost_minor === null) {
                    $uncosted += BigDecimal::of($onHand)->isPositive() ? 1 : 0;

                    continue;
                }

                $lines[] = [$onHand, Money::ofMinor($variant->cost_minor, $currency)];
            }
        });

        return ['value' => (string) StockValue::onHand($lines, $currency)->getAmount(), 'uncosted' => $uncosted];
    }

    /**
     * @return list<array{id: string, name: string, code: string}>
     */
    private function shops(): array
    {
        return array_values(Store::query()->whereNull('archived_at')->orderBy('name')->get()
            ->map(fn (Store $shop): array => ['id' => $shop->id, 'name' => $shop->name, 'code' => $shop->code])->all());
    }

    /**
     * The shop asked for; with one shop, that shop; else null for all shops.
     *
     * @param  list<array{id: string, name: string, code: string}>  $shops
     */
    private function shopFilter(Request $request, array $shops): ?string
    {
        if (count($shops) === 1) {
            return $shops[0]['id'];
        }

        $asked = $request->string('store_id')->value();

        return in_array($asked, array_column($shops, 'id'), true) ? $asked : null;
    }

    private function seesCosts(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User && StockPolicy::seesCosts($user);
    }

    /**
     * The start of a Y-m-d day in Harare, or null for anything else.
     */
    private static function day(string $value): ?CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            return null;
        }

        // Days are in Harare; the query is given UTC, as times are bound without their offset.
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $value, LicenceState::timezone());

        return $day instanceof CarbonImmutable && $day->format('Y-m-d') === $value ? $day : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) || is_numeric($value) ? (string) $value : null;
    }
}

<?php

namespace App\Http\Controllers\Business;

use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Devices\Models\Device;
use App\Domain\Money\StockValue;
use App\Domain\Stock\Actions\AdjustStock;
use App\Domain\Stock\AdjustmentMode;
use App\Domain\Stock\AdjustmentReason;
use App\Domain\Stock\Models\StockAdjustment;
use App\Domain\Stock\Models\StockAdjustmentFlag;
use App\Domain\Stock\Models\StockAdjustmentLine;
use App\Domain\Stock\Models\StockLevel;
use App\Domain\Stock\Quantity;
use App\Domain\Stock\StockItems;
use App\Domain\Stock\StockPeople;
use App\Domain\Stock\StockSearch;
use App\Domain\Tenancy\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Http\Requests\Business\StockAdjustmentRequest;
use App\Models\User;
use App\Policies\StockPolicy;
use App\Support\Http\Pagination;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * INV-03, ADR 0027: stock adjustments in the back office. The list (25 to a
 * page, by shop and reason), one adjustment's lines, and the form: choose
 * a shop and reason, find items, review what changes, then save. Values
 * only for people who may see costs.
 */
class StockAdjustmentController extends Controller
{
    public const int PER_PAGE = 25;

    /** At most this many items come back from a lookup. */
    private const int LOOKUP = 8;

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', StockAdjustment::class);

        $business = SetTenantContext::requireMembership($request)->business;
        $seesCosts = $this->seesCosts($request);
        $storeId = $request->string('store_id')->value();
        $storeId = Str::isUuid($storeId) ? $storeId : null;
        $reason = AdjustmentReason::tryFrom($request->string('reason')->value());

        $query = StockAdjustment::query()
            ->with('lines')
            ->when($storeId !== null, fn ($query) => $query->where('store_id', $storeId))
            ->when($reason !== null, fn ($query) => $query->where('reason', $reason))
            ->latest('occurred_at')
            ->latest('id');

        $page = Pagination::query($query, Pagination::perPage($request, self::PER_PAGE));
        $adjustments = $page->getCollection();
        $people = StockPeople::names($adjustments->pluck('membership_id'));
        $shops = Store::query()->pluck('name', 'id');
        $devices = Device::query()->whereIn('id', $adjustments->pluck('device_id')->filter()->unique()->values())->pluck('name', 'id');
        $flagged = StockAdjustmentFlag::query()->whereIn('adjustment_id', $adjustments->pluck('id'))->get()
            ->mapWithKeys(fn (StockAdjustmentFlag $flag): array => [$flag->adjustment_id => true]);

        return Inertia::render('business/stock/adjustments/index', [
            'adjustments' => array_values($adjustments->map(fn (StockAdjustment $adjustment): array => [
                'id' => $adjustment->id,
                'at' => $adjustment->occurred_at->toIso8601String(),
                'shop' => self::text($shops->get($adjustment->store_id)),
                'reason' => $adjustment->reason->value,
                'note' => $adjustment->note,
                'lines' => $adjustment->lines->count(),
                'by' => $adjustment->membership_id === null ? null : ($people[$adjustment->membership_id] ?? null),
                'via' => $adjustment->device_id === null ? null : self::text($devices->get($adjustment->device_id)),
                'value' => $seesCosts ? $this->value($adjustment->lines, $business->base_currency) : null,
                // ADR 0027 part 8: a till's adjustment the server flagged.
                'flagged' => $flagged->has($adjustment->id),
            ])->all()),
            'pagination' => Pagination::props($page),
            'filters' => ['store_id' => $storeId, 'reason' => $reason?->value],
            'shops' => $this->shops(false),
            'reasons' => $this->reasons(),
            'canAdjust' => Gate::allows('adjust', StockAdjustment::class),
            'canSeeCosts' => $seesCosts,
            'baseCurrency' => $business->base_currency,
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('adjust', StockAdjustment::class);

        $business = SetTenantContext::requireMembership($request)->business;
        $variantId = $request->string('variant_id')->value();
        $start = Str::isUuid($variantId)
            ? ProductVariant::query()->with('product')->whereKey($variantId)->where('track_stock', true)->whereNull('archived_at')->first()
            : null;

        return Inertia::render('business/stock/adjustments/create', [
            'shops' => $this->shops(true),
            'reasons' => $this->reasons(),
            'start' => $start === null ? null : [
                'variant_id' => $start->id,
                'name' => StockItems::name($start),
                'sku' => $start->sku,
                'unit' => $start->unit->value,
            ],
            'maxLines' => AdjustStock::MAX_LINES,
            'canSeeCosts' => $this->seesCosts($request),
            'baseCurrency' => $business->base_currency,
        ]);
    }

    public function preview(StockAdjustmentRequest $request, AdjustStock $adjust): RedirectResponse
    {
        $business = SetTenantContext::requireMembership($request)->business;

        Inertia::flash('adjustment_preview', $adjust->preview($request->toData(), $business->base_currency)->toArray($this->seesCosts($request)));

        return back();
    }

    public function store(StockAdjustmentRequest $request, AdjustStock $adjust): RedirectResponse
    {
        $adjustment = $adjust->handle($request->toData(), SetTenantContext::requireMembership($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Stock adjusted.')]);

        return to_route('business.stock.adjustments.show', $adjustment);
    }

    public function show(Request $request, StockAdjustment $adjustment): Response
    {
        Gate::authorize('viewAny', StockAdjustment::class);

        $business = SetTenantContext::requireMembership($request)->business;
        $seesCosts = $this->seesCosts($request);
        $adjustment->load('lines');
        $variants = ProductVariant::query()->with('product')->whereIn('id', $adjustment->lines->pluck('variant_id'))->get()->keyBy('id');
        $people = StockPeople::names([$adjustment->membership_id, $adjustment->approved_by_membership_id]);
        $amount = fn (StockAdjustmentLine $line): ?string => ! $seesCosts || $line->unit_cost_minor === null
            ? null
            : (string) StockValue::of($line->quantity, Money::ofMinor($line->unit_cost_minor, $business->base_currency))->getAmount();

        return Inertia::render('business/stock/adjustments/show', [
            'adjustment' => [
                'id' => $adjustment->id,
                'at' => $adjustment->occurred_at->toIso8601String(),
                'shop' => self::text(Store::query()->whereKey($adjustment->store_id)->value('name')),
                'reason' => $adjustment->reason->value,
                'note' => $adjustment->note,
                'by' => $adjustment->membership_id === null ? null : ($people[$adjustment->membership_id] ?? null),
                'approved_by' => $adjustment->approved_by_membership_id === null ? null : ($people[$adjustment->approved_by_membership_id] ?? null),
                'via' => $adjustment->device_id === null ? null : self::text(Device::query()->whereKey($adjustment->device_id)->value('name')),
                'lines' => array_values($adjustment->lines->map(function (StockAdjustmentLine $line) use ($variants, $amount): array {
                    $variant = $variants->get($line->variant_id);

                    return [
                        'variant_id' => $line->variant_id,
                        'name' => $variant === null ? null : StockItems::name($variant),
                        'sku' => $variant?->sku,
                        'unit' => $variant?->unit->value,
                        'change' => Quantity::show($line->quantity),
                        'counted' => $line->counted_quantity === null ? null : Quantity::show($line->counted_quantity),
                        'value' => $amount($line),
                    ];
                })->all()),
                'value' => $seesCosts ? $this->value($adjustment->lines, $business->base_currency) : null,
                'uncosted' => $adjustment->lines->whereNull('unit_cost_minor')->count(),
                'flags' => array_values(StockAdjustmentFlag::query()->where('adjustment_id', $adjustment->id)->orderBy('reason')->get()
                    ->map(fn (StockAdjustmentFlag $flag): array => ['reason' => $flag->reason->value, 'label' => $flag->reason->label()])
                    ->all()),
            ],
            'canSeeCosts' => $seesCosts,
            'baseCurrency' => $business->base_currency,
        ]);
    }

    /**
     * Items to adjust: active products that keep stock, by name, SKU or
     * barcode (as the products list matches), with their level in the shop.
     */
    public function lookup(Request $request): JsonResponse
    {
        Gate::authorize('adjust', StockAdjustment::class);

        $q = trim($request->string('q')->value());
        $storeId = $request->string('store_id')->value();

        if ($q === '' || ! Str::isUuid($storeId)) {
            return response()->json(['items' => []]);
        }

        $variants = StockSearch::matching(ProductVariant::query()->with('product'), $q)
            ->where('track_stock', true)
            ->whereNull('archived_at')
            ->whereHas('product', fn ($product) => $product->whereNull('archived_at'))
            ->limit(self::LOOKUP)
            ->get()
            ->sortBy(fn (ProductVariant $variant): string => StockItems::name($variant))
            ->values();
        $levels = StockLevel::query()->where('store_id', $storeId)->whereIn('variant_id', $variants->pluck('id'))->pluck('quantity', 'variant_id');

        return response()->json(['items' => array_values($variants->map(fn (ProductVariant $variant): array => [
            'variant_id' => $variant->id,
            'name' => StockItems::name($variant),
            'sku' => $variant->sku,
            'unit' => $variant->unit->value,
            'fractions' => $variant->unit->allowsFractions(),
            'level' => Quantity::show(self::text($levels->get($variant->id)) ?? '0'),
        ])->all())])->header('Cache-Control', 'no-store, private');
    }

    /**
     * @param  Collection<int, StockAdjustmentLine>  $lines
     */
    private function value(Collection $lines, string $currency): ?string
    {
        $costed = $lines->whereNotNull('unit_cost_minor')
            ->map(fn (StockAdjustmentLine $line): array => [$line->quantity, Money::ofMinor((int) $line->unit_cost_minor, $currency)])
            ->values()
            ->all();

        return $costed === [] ? null : (string) StockValue::total($costed, $currency)->getAmount();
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

    /**
     * @return list<array{value: string, label: string, modes: list<string>, needs_note: bool}>
     */
    private function reasons(): array
    {
        return array_map(fn (AdjustmentReason $reason): array => [
            'value' => $reason->value,
            'label' => $reason->label(),
            'modes' => array_map(fn (AdjustmentMode $mode): string => $mode->value, $reason->modes()),
            'needs_note' => $reason->needsNote(),
        ], AdjustmentReason::cases());
    }

    private function seesCosts(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User && StockPolicy::seesCosts($user);
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}

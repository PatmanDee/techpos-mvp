<?php

namespace App\Http\Controllers\Business;

use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Devices\Models\Device;
use App\Domain\Money\StockValue;
use App\Domain\Money\StockVariances;
use App\Domain\Purchasing\Models\Supplier;
use App\Domain\Stock\Actions\RunStockCount;
use App\Domain\Stock\CountKind;
use App\Domain\Stock\CountRow;
use App\Domain\Stock\CountStatus;
use App\Domain\Stock\Models\StockCount;
use App\Domain\Stock\Models\StockCountEntry;
use App\Domain\Stock\Models\StockCountItem;
use App\Domain\Stock\Models\StockCountLine;
use App\Domain\Stock\Quantity;
use App\Domain\Stock\StockCountReport;
use App\Domain\Stock\StockItems;
use App\Domain\Stock\StockPeople;
use App\Domain\Stock\StockSearch;
use App\Domain\Tenancy\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Http\Requests\Business\StockCountEntryRequest;
use App\Http\Requests\Business\StockCountRequest;
use App\Models\User;
use App\Policies\StockPolicy;
use App\Support\Http\Pagination;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * CNT-01 to CNT-08, ADR 0029: stock counts in the back office. The list (25
 * to a page, by shop and status), the set-up form, and one count: its items
 * while counting (refreshed by the page), the differences in review with
 * recounts, and the stored results once posted.
 *
 * Expected quantities and differences are hidden on a blind count until
 * review (CNT-04), and in review from people who may not adjust stock.
 * Values only for people who may see costs.
 */
class StockCountController extends Controller
{
    public const int PER_PAGE = 25;

    /** At most this many items come back from a lookup. */
    private const int LOOKUP = 8;

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', StockCount::class);

        $storeId = self::uuid($request->string('store_id')->value());
        $status = CountStatus::tryFrom($request->string('status')->value());

        $query = StockCount::query()
            ->withCount('items')
            ->when($storeId !== null, fn ($query) => $query->where('store_id', $storeId))
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->latest('number');

        $page = Pagination::query($query, Pagination::perPage($request, self::PER_PAGE));
        $counts = $page->getCollection();
        $people = StockPeople::names($counts->pluck('started_by_membership_id')->merge($counts->pluck('created_by_membership_id')));
        $shops = Store::query()->pluck('name', 'id');
        $counted = self::countedItems(array_values($counts->map(fn (StockCount $count): string => $count->id)->all()));

        return Inertia::render('business/stock/counts/index', [
            'counts' => array_values($counts->map(fn (StockCount $count): array => [
                'id' => $count->id,
                'number' => $count->label(),
                'shop' => self::text($shops->get($count->store_id)),
                'kind' => $count->kind->value,
                'status' => $count->status->value,
                'blind' => $count->blind,
                'items' => self::count($count->getAttribute('items_count')),
                'counted' => $counted[$count->id] ?? 0,
                'at' => ($count->posted_at ?? $count->cancelled_at ?? $count->started_at ?? $count->created_at)->toIso8601String(),
                'by' => $people[$count->started_by_membership_id ?? $count->created_by_membership_id ?? ''] ?? null,
            ])->all()),
            'pagination' => Pagination::props($page),
            'filters' => ['store_id' => $storeId, 'status' => $status?->value],
            'shops' => $this->shops(false),
            'statuses' => array_map(fn (CountStatus $status): string => $status->value, CountStatus::cases()),
            'canCount' => Gate::allows('count', StockCount::class),
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('count', StockCount::class);

        return $this->form($request, null);
    }

    public function store(StockCountRequest $request, RunStockCount $run): RedirectResponse
    {
        $count = $run->create($request->toData(), SetTenantContext::requireMembership($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('backoffice.counts.toasts.created')]);

        return to_route('business.stock.counts.show', $count);
    }

    public function edit(Request $request, StockCount $count): Response
    {
        Gate::authorize('count', StockCount::class);

        return $this->form($request, $count);
    }

    public function update(StockCountRequest $request, StockCount $count, RunStockCount $run): RedirectResponse
    {
        $run->update($count, $request->toData());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('backoffice.counts.toasts.updated')]);

        return to_route('business.stock.counts.show', $count);
    }

    public function start(Request $request, StockCount $count, RunStockCount $run): RedirectResponse
    {
        Gate::authorize('count', StockCount::class);
        $run->start($count, SetTenantContext::requireMembership($request));

        return $this->done($count, 'started');
    }

    public function entries(StockCountEntryRequest $request, StockCount $count, RunStockCount $run): RedirectResponse
    {
        $run->record($count, $request->toData(), SetTenantContext::requireMembership($request));

        return back();
    }

    public function finish(Request $request, StockCount $count, RunStockCount $run): RedirectResponse
    {
        Gate::authorize('count', StockCount::class);
        $run->finish($count, SetTenantContext::requireMembership($request));

        return $this->done($count, 'finished');
    }

    public function reopen(Request $request, StockCount $count, RunStockCount $run): RedirectResponse
    {
        Gate::authorize('approveCount', StockCount::class);
        $run->reopen($count, SetTenantContext::requireMembership($request));

        return $this->done($count, 'reopened');
    }

    public function recount(Request $request, StockCount $count, RunStockCount $run): RedirectResponse
    {
        Gate::authorize('approveCount', StockCount::class);
        $request->validate([
            'variant_ids' => ['required', 'array', 'min:1', 'max:5000'],
            'variant_ids.*' => ['uuid', 'distinct'],
        ]);
        $run->recount($count, array_values(array_filter($request->array('variant_ids'), is_string(...))), SetTenantContext::requireMembership($request));

        return $this->done($count, 'recount');
    }

    public function cancel(Request $request, StockCount $count, RunStockCount $run): RedirectResponse
    {
        Gate::authorize($count->status === CountStatus::Draft ? 'count' : 'approveCount', StockCount::class);
        $run->cancel($count, SetTenantContext::requireMembership($request));

        return $this->done($count, 'cancelled');
    }

    public function post(Request $request, StockCount $count, RunStockCount $run): RedirectResponse
    {
        Gate::authorize('approveCount', StockCount::class);
        $membership = SetTenantContext::requireMembership($request);
        $run->post($count, $membership, $membership->business->base_currency);

        return $this->done($count, 'posted');
    }

    public function show(Request $request, StockCount $count, StockCountReport $report): Response
    {
        Gate::authorize('viewAny', StockCount::class);

        $membership = SetTenantContext::requireMembership($request);
        $base = $membership->business->base_currency;
        $reviewer = Gate::allows('approveCount', StockCount::class);
        $seesCosts = $this->seesCosts($request);
        $showVariance = match ($count->status) {
            CountStatus::Posted => true,
            CountStatus::Review => $reviewer || ! $count->blind,
            CountStatus::Counting => ! $count->blind,
            default => false,
        };

        if ($count->status === CountStatus::Posted) {
            [$items, $totals] = $this->posted($count, $base, $seesCosts);
            $unsynced = [];
        } else {
            $rows = in_array($count->status, CountStatus::open(), true) ? $report->rows($count, $base) : [];
            $items = $this->open($count, $rows, $membership->id, $showVariance, $seesCosts);
            $totals = $showVariance && $seesCosts && $count->status === CountStatus::Review ? self::totals(StockCountReport::totals($rows, $base), $base) : null;
            $unsynced = $reviewer ? $this->unsynced($count, $rows) : [];
        }

        $people = StockPeople::names([$count->created_by_membership_id, $count->started_by_membership_id, $count->posted_by_membership_id, $count->cancelled_by_membership_id]);
        $person = fn (?string $id): ?string => $id === null ? null : ($people[$id] ?? null);

        return Inertia::render('business/stock/counts/show', [
            'count' => [
                'id' => $count->id,
                'number' => $count->label(),
                'status' => $count->status->value,
                'kind' => $count->kind->value,
                'blind' => $count->blind,
                'shop' => self::text(Store::query()->whereKey($count->store_id)->value('name')),
                'note' => $count->note,
                'scope' => $this->scope($count),
                'recount_over_quantity' => $count->recount_over_quantity === null ? null : Quantity::show($count->recount_over_quantity),
                'recount_over_value' => $count->recount_over_value_minor === null || ! $seesCosts ? null : (string) Money::ofMinor($count->recount_over_value_minor, $base)->getAmount(),
                'created_at' => $count->created_at->toIso8601String(),
                'created_by' => $person($count->created_by_membership_id),
                'started_at' => $count->started_at?->toIso8601String(),
                'started_by' => $person($count->started_by_membership_id),
                'posted_at' => $count->posted_at?->toIso8601String(),
                'posted_by' => $person($count->posted_by_membership_id),
                'cancelled_at' => $count->cancelled_at?->toIso8601String(),
                'cancelled_by' => $person($count->cancelled_by_membership_id),
            ],
            'items' => $items,
            'progress' => [
                'counted' => count(array_filter($items, fn (array $item): bool => $item['counted'] !== null)),
                'total' => count($items),
            ],
            'totals' => $totals,
            'unsynced' => $unsynced,
            'notCounted' => $this->notCounted($count),
            'showVariance' => $showVariance,
            'canCount' => Gate::allows('count', StockCount::class),
            'canReview' => $reviewer,
            'canSeeCosts' => $seesCosts,
            'baseCurrency' => $base,
        ]);
    }

    /**
     * Items to count: active products that keep stock, by name, SKU or
     * barcode. An exact barcode or SKU is marked, so a scan adds it at once.
     */
    public function lookup(Request $request): JsonResponse
    {
        Gate::authorize('count', StockCount::class);

        $q = trim($request->string('q')->value());

        if ($q === '') {
            return response()->json(['items' => []]);
        }

        $variants = StockSearch::matching(ProductVariant::query()->with('product', 'barcodes'), $q)
            ->where('track_stock', true)
            ->whereNull('archived_at')
            ->whereHas('product', fn (Builder $product) => $product->whereNull('archived_at'))
            ->limit(self::LOOKUP)
            ->get()
            ->sortBy(fn (ProductVariant $variant): string => StockItems::name($variant))
            ->values();

        return response()->json(['items' => array_values($variants->map(fn (ProductVariant $variant): array => [
            'variant_id' => $variant->id,
            'name' => StockItems::name($variant),
            'sku' => $variant->sku,
            'unit' => $variant->unit->value,
            'fractions' => $variant->unit->allowsFractions(),
            'exact' => strcasecmp($variant->sku ?? '', $q) === 0 || $variant->barcodes->contains('barcode', $q),
        ])->all())])->header('Cache-Control', 'no-store, private');
    }

    private function form(Request $request, ?StockCount $count): Response
    {
        $business = SetTenantContext::requireMembership($request)->business;
        $scope = $count === null ? [] : $count->scope;
        $chosen = ProductVariant::query()->with('product')->whereIn('id', $scope['variant_ids'] ?? [])->get();

        return Inertia::render('business/stock/counts/create', [
            'count' => $count === null ? null : [
                'id' => $count->id,
                'number' => $count->label(),
                'store_id' => $count->store_id,
                'kind' => $count->kind->value,
                'category_ids' => $scope['category_ids'] ?? [],
                'supplier_ids' => $scope['supplier_ids'] ?? [],
                'variant_ids' => $scope['variant_ids'] ?? [],
                'size' => $scope['size'] ?? null,
                'blind' => $count->blind,
                'recount_over_quantity' => $count->recount_over_quantity === null ? null : Quantity::show($count->recount_over_quantity),
                'recount_over_value' => $count->recount_over_value_minor === null ? null : (string) Money::ofMinor($count->recount_over_value_minor, $business->base_currency)->getAmount(),
                'note' => $count->note,
            ],
            'chosen' => array_values($chosen->map(fn (ProductVariant $variant): array => [
                'variant_id' => $variant->id,
                'name' => StockItems::name($variant),
                'sku' => $variant->sku,
            ])->all()),
            'shops' => $this->shops(true),
            'categories' => array_values(Category::query()->whereNull('archived_at')->orderBy('name')->get()
                ->map(fn (Category $category): array => ['id' => $category->id, 'name' => $category->name])->all()),
            'suppliers' => array_values(Supplier::query()->active()->orderBy('name')->get()
                ->map(fn (Supplier $supplier): array => ['id' => $supplier->id, 'name' => $supplier->name])->all()),
            'baseCurrency' => $business->base_currency,
            'cycleSize' => RunStockCount::DEFAULT_CYCLE,
            'maxCycle' => RunStockCount::MAX_CYCLE,
            'canSeeCosts' => $this->seesCosts($request),
        ]);
    }

    /**
     * The items of a count being counted or reviewed, with what the person
     * looking counted themselves.
     *
     * @param  list<CountRow>  $rows
     * @return list<array<string, mixed>>
     */
    private function open(StockCount $count, array $rows, string $membershipId, bool $showVariance, bool $seesCosts): array
    {
        $mine = [];

        foreach (StockCountEntry::query()->where('count_id', $count->id)->where('membership_id', $membershipId)->whereNull('flag')
            ->groupBy('variant_id', 'round')->selectRaw('variant_id, round, sum(quantity) as quantity')->toBase()->get() as $row) {
            if (is_string($row->variant_id ?? null) && is_numeric($row->round ?? null) && is_numeric($row->quantity ?? null)) {
                $mine[$row->variant_id.'|'.$row->round] = (string) $row->quantity;
            }
        }

        $showExpected = $count->status === CountStatus::Counting ? ! $count->blind : $showVariance;

        return array_map(fn (CountRow $row): array => [
            ...self::item($row->variant, $row->item->variant_id),
            'round' => $row->item->round,
            'added' => $row->item->added_during_count,
            'recount' => $row->item->recount_requested_at !== null,
            'counted' => $row->counted === null ? null : Quantity::show($row->counted),
            'mine' => isset($mine[$row->item->variant_id.'|'.$row->item->round]) ? Quantity::show($mine[$row->item->variant_id.'|'.$row->item->round]) : null,
            'counted_at' => $row->countedAt?->toIso8601String(),
            'expected' => $showExpected ? Quantity::show($row->expected) : null,
            'variance' => $showVariance && $row->variance !== null ? Quantity::show($row->variance) : null,
            'value' => $showVariance && $seesCosts && $row->value !== null ? (string) $row->value->getAmount() : null,
            'over' => $showVariance && $row->overThreshold,
        ], $rows);
    }

    /**
     * A posted count as stored: each counted item's result, and the items
     * not counted, which were left as they were.
     *
     * @return array{0: list<array<string, mixed>>, 1: array<string, int|string>|null}
     */
    private function posted(StockCount $count, string $base, bool $seesCosts): array
    {
        $items = StockCountItem::query()->where('count_id', $count->id)->get();
        $lines = StockCountLine::query()->where('count_id', $count->id)->get()->keyBy('variant_id');
        $variants = ProductVariant::query()->with('product')->whereIn('id', $items->pluck('variant_id'))->get()->keyBy('id');
        $rows = [];
        $costed = [];
        $uncosted = 0;

        foreach ($items as $item) {
            $line = $lines->get($item->variant_id);
            $cost = $line?->unit_cost_minor === null ? null : Money::ofMinor($line->unit_cost_minor, $base);

            if ($line !== null) {
                if ($cost === null) {
                    $uncosted++;
                } else {
                    $costed[] = [$line->variance, $cost];
                }
            }

            $rows[] = [
                ...self::item($variants->get($item->variant_id), $item->variant_id),
                'round' => $item->round,
                'added' => $item->added_during_count,
                'recount' => $item->recount_requested_at !== null,
                'counted' => $line === null ? null : Quantity::show($line->counted),
                'mine' => null,
                'counted_at' => $line?->counted_at->toIso8601String(),
                'expected' => $line === null ? null : Quantity::show($line->expected),
                'variance' => $line === null ? null : Quantity::show($line->variance),
                'value' => $seesCosts && $line?->variance_value_minor !== null ? (string) Money::ofMinor($line->variance_value_minor, $base)->getAmount() : null,
                'over' => false,
            ];
        }

        usort($rows, fn (array $a, array $b): int => strcasecmp(self::text($a['name']) ?? '', self::text($b['name']) ?? ''));

        return [$rows, $seesCosts ? self::totals(['totals' => StockValue::variances($costed, $base), 'uncosted' => $uncosted], $base) : null];
    }

    /**
     * @param  array{totals: StockVariances, uncosted: int}  $totals
     * @return array<string, int|string>
     */
    private static function totals(array $totals, string $base): array
    {
        return [
            'gains' => (string) $totals['totals']->gains->getAmount(),
            'losses' => (string) $totals['totals']->losses->getAmount(),
            'net' => (string) $totals['totals']->net->getAmount(),
            'uncosted' => $totals['uncosted'],
            'currency' => $base,
        ];
    }

    /**
     * @return array{variant_id: string, name: string|null, sku: string|null, unit: string|null, fractions: bool}
     */
    private static function item(?ProductVariant $variant, string $variantId): array
    {
        return [
            'variant_id' => $variantId,
            'name' => $variant === null ? null : StockItems::name($variant),
            'sku' => $variant?->sku,
            'unit' => $variant?->unit->value,
            'fractions' => $variant?->unit->allowsFractions() ?? false,
        ];
    }

    /**
     * Till entries stored with a flag, which the count ignores (ADR 0029
     * part 4b): how many for each reason.
     *
     * @return list<array{reason: string, entries: int}>
     */
    private function notCounted(StockCount $count): array
    {
        $rows = StockCountEntry::query()->where('count_id', $count->id)->whereNotNull('flag')
            ->groupBy('flag')->orderBy('flag')->selectRaw('flag, count(*) as entries')->toBase()->get();
        $out = [];

        foreach ($rows as $row) {
            if (is_string($row->flag ?? null) && is_numeric($row->entries ?? null)) {
                $out[] = ['reason' => $row->flag, 'entries' => (int) $row->entries];
            }
        }

        return $out;
    }

    /**
     * The shop's tills that have not synced since the last item was counted:
     * sales they made before then may still change what was expected.
     *
     * @param  list<CountRow>  $rows
     * @return list<string>
     */
    private function unsynced(StockCount $count, array $rows): array
    {
        $latest = null;

        foreach ($rows as $row) {
            if ($row->countedAt !== null && ($latest === null || $row->countedAt->greaterThan($latest))) {
                $latest = $row->countedAt;
            }
        }

        if (! $latest instanceof CarbonImmutable) {
            return [];
        }

        /** @var list<string> */
        return Device::query()
            ->where('store_id', $count->store_id)
            ->where('status', Device::ACTIVE)
            ->where(fn (Builder $inner) => $inner->whereNull('last_sync_at')->orWhere('last_sync_at', '<', $latest->utc()))
            ->orderBy('name')
            ->pluck('name')
            ->all();
    }

    /**
     * What the count covers, by name.
     *
     * @return array{categories: list<string>, suppliers: list<string>, items: int, size: int|null}
     */
    private function scope(StockCount $count): array
    {
        $scope = $count->scope;

        /** @var list<string> $categories */
        $categories = Category::query()->whereIn('id', $scope['category_ids'] ?? [])->orderBy('name')->pluck('name')->all();
        /** @var list<string> $suppliers */
        $suppliers = Supplier::query()->whereIn('id', $scope['supplier_ids'] ?? [])->orderBy('name')->pluck('name')->all();

        return [
            'categories' => $categories,
            'suppliers' => $suppliers,
            'items' => count($scope['variant_ids'] ?? []),
            'size' => $count->kind === CountKind::Cycle ? ($scope['size'] ?? RunStockCount::DEFAULT_CYCLE) : null,
        ];
    }

    /**
     * How many items of each count have been counted in their round.
     *
     * @param  list<string>  $ids
     * @return array<string, int>
     */
    private static function countedItems(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $counted = [];
        $rows = StockCountItem::query()->toBase()
            ->whereIn('count_id', $ids)
            ->whereExists(fn (QueryBuilder $entry) => $entry->from('stock_count_entries')
                ->whereColumn('stock_count_entries.count_id', 'stock_count_items.count_id')
                ->whereColumn('stock_count_entries.variant_id', 'stock_count_items.variant_id')
                ->whereColumn('stock_count_entries.round', 'stock_count_items.round')
                ->whereNull('stock_count_entries.flag'))
            ->groupBy('count_id')
            ->select('count_id', DB::raw('count(*) as counted'))
            ->get();

        foreach ($rows as $row) {
            if (is_string($row->count_id ?? null) && is_numeric($row->counted ?? null)) {
                $counted[$row->count_id] = (int) $row->counted;
            }
        }

        return $counted;
    }

    private function done(StockCount $count, string $what): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __('backoffice.counts.toasts.'.$what)]);

        return to_route('business.stock.counts.show', $count);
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

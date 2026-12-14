<?php

namespace App\Domain\Stock\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Identity\Models\Membership;
use App\Domain\Purchasing\Models\Supplier;
use App\Domain\Stock\CountEntryFlag;
use App\Domain\Stock\CountKind;
use App\Domain\Stock\CountRow;
use App\Domain\Stock\CountStatus;
use App\Domain\Stock\Data\CountData;
use App\Domain\Stock\Data\CountEntryData;
use App\Domain\Stock\Data\TillCountEntryData;
use App\Domain\Stock\Models\StockCount;
use App\Domain\Stock\Models\StockCountEntry;
use App\Domain\Stock\Models\StockCountItem;
use App\Domain\Stock\Models\StockCountLine;
use App\Domain\Stock\StockCountReport;
use App\Domain\Stock\StockLedger;
use App\Domain\Stock\StockMove;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock takes (CNT-01 to CNT-08, ADR 0029), from set-up to posting.
 *
 * - create() and update() set up a draft: a shop, what to count (CNT-01),
 *   blind or not (CNT-04) and the recount thresholds (CNT-07).
 * - start() fixes the items to count. No item may be in two open counts in
 *   the same shop, or both would correct it.
 * - record() adds what one person counted of one item (CNT-02, CNT-03).
 *   Entries add up within the item's round; a mistake is taken back with a
 *   negative entry. An item outside the scope is added to the count.
 * - fromTill() does the same for an entry a till counted offline (ADR 0029
 *   part 4b): never refused, but flagged when it cannot count.
 * - finish() sends the count to review; reopen() and recount() send it back
 *   to counting, recount() with the chosen items in their next round.
 * - post() writes each counted item's result and, where it differs from
 *   what the ledger held when it was counted (CNT-05), a count_correction
 *   movement dated then (CNT-08). Items not counted are left as they are.
 * - cancel() ends a count that is not posted, changing no stock.
 *
 * Each step that changes the count is audited. The same id saves nothing
 * twice. Works in the current business.
 */
final readonly class RunStockCount
{
    public const int MAX_CYCLE = 200;

    public const int DEFAULT_CYCLE = 20;

    public function __construct(
        private StockLedger $ledger,
        private StockCountReport $report,
        private Audit $audit,
        private TenantContext $tenant,
    ) {}

    public function create(CountData $data, Membership $by): StockCount
    {
        return DB::transaction(function () use ($data, $by): StockCount {
            $existing = StockCount::query()->find($data->id);

            if ($existing !== null) {
                return $existing;
            }

            $store = $this->check($data);
            $count = new StockCount([
                'number' => $this->nextNumber(),
                'store_id' => $store->id,
                'status' => CountStatus::Draft,
                'created_by_membership_id' => $by->id,
                ...self::settings($data),
            ]);
            $count->id = $data->id;
            $count->save();

            $this->audit('stock.count_created', $count, $store);

            return $count;
        });
    }

    public function update(StockCount $count, CountData $data): StockCount
    {
        return DB::transaction(function () use ($count, $data): StockCount {
            $count = $this->locked($count, [CountStatus::Draft]);
            $store = $this->check($data);
            $count->fill(['store_id' => $store->id, ...self::settings($data)])->save();

            $this->audit('stock.count_updated', $count, $store);

            return $count;
        });
    }

    public function start(StockCount $count, Membership $by): StockCount
    {
        return DB::transaction(function () use ($count, $by): StockCount {
            $count = $this->locked($count, [CountStatus::Draft]);
            $this->lockShop($count->store_id);
            $ids = $this->scope($count);

            if ($ids === []) {
                throw ValidationException::withMessages(['count' => __('backoffice.counts.errors.nothing_to_count')]);
            }

            $this->refuseOverlap($count, $ids);

            foreach ($ids as $id) {
                StockCountItem::query()->create(['count_id' => $count->id, 'variant_id' => $id, 'round' => 1, 'added_during_count' => false]);
            }

            $count->forceFill([
                'status' => CountStatus::Counting,
                'started_at' => now(),
                'started_by_membership_id' => $by->id,
            ])->save();

            $this->audit('stock.count_started', $count, null, ['items' => count($ids)]);

            return $count;
        });
    }

    public function record(StockCount $count, CountEntryData $data, Membership $by): StockCountEntry
    {
        return DB::transaction(function () use ($count, $data, $by): StockCountEntry {
            $existing = StockCountEntry::query()->find($data->id);

            if ($existing !== null) {
                return $existing;
            }

            $count = $this->locked($count, [CountStatus::Counting]);
            $item = StockCountItem::query()->where('count_id', $count->id)->where('variant_id', $data->variantId)->first()
                ?? $this->addItem($count, $data->variantId);
            $variant = ProductVariant::query()->findOrFail($item->variant_id);

            try {
                $quantity = BigDecimal::of($data->quantity);
            } catch (MathException) {
                throw ValidationException::withMessages(['quantity' => __('backoffice.counts.errors.quantity')]);
            }

            if (! $quantity->isZero() && ! $variant->unit->accepts((string) $quantity->abs())) {
                throw ValidationException::withMessages(['quantity' => $variant->unit->allowsFractions()
                    ? __('backoffice.counts.errors.quantity')
                    : __('backoffice.counts.errors.whole')]);
            }

            $sum = StockCountEntry::query()->where('count_id', $count->id)->where('variant_id', $item->variant_id)
                ->where('round', $item->round)->whereNull('flag')->sum('quantity');

            if (BigDecimal::of((string) $sum)->plus($quantity)->isNegative()) {
                throw ValidationException::withMessages(['quantity' => __('backoffice.counts.errors.below_zero')]);
            }

            $entry = new StockCountEntry([
                'count_id' => $count->id,
                'variant_id' => $item->variant_id,
                'round' => $item->round,
                'quantity' => (string) $quantity,
                'membership_id' => $by->id,
                'occurred_at' => now(),
            ]);
            $entry->id = $data->id;
            $entry->save();

            return $entry;
        });
    }

    /**
     * An entry a till counted, perhaps offline and days ago (ADR 0029 part
     * 4b, ADR 0006). It is stored as the till made it, dated by the till's
     * clock, and adds up with everyone's in the item's round. What cannot
     * count is stored with a flag and ignored by the count; nothing is
     * refused except an entry for a count the business does not have, which
     * returns null (there is nothing to store it against). An entry counted
     * while the count was counting but arriving in review counts: the
     * manager has not posted yet. The same id saves nothing twice.
     */
    public function fromTill(TillCountEntryData $data): ?StockCountEntry
    {
        return DB::transaction(function () use ($data): ?StockCountEntry {
            $existing = StockCountEntry::query()->find($data->id);

            if ($existing !== null) {
                return $existing;
            }

            $count = StockCount::query()->whereKey($data->countId)->lockForUpdate()->first();

            if ($count === null) {
                return null;
            }

            $person = $data->membershipId === null ? null : Membership::query()->find($data->membershipId);

            $entry = new StockCountEntry([
                'count_id' => $count->id,
                'variant_id' => $data->variantId,
                'round' => $data->round,
                'quantity' => (string) BigDecimal::of($data->quantity),
                'membership_id' => $person?->id,
                'device_id' => $data->deviceId,
                'flag' => $this->tillFlag($count, $data)?->value,
                'occurred_at' => $data->occurredAt,
            ]);
            $entry->id = $data->id;
            $entry->save();

            return $entry;
        });
    }

    /**
     * Why a till's entry cannot count, or null when it counts. An item not on
     * the count is added to it here, as record() does, when it may be.
     */
    private function tillFlag(StockCount $count, TillCountEntryData $data): ?CountEntryFlag
    {
        if ($count->store_id !== $data->storeId) {
            return CountEntryFlag::OtherShop;
        }

        $byStatus = match ($count->status) {
            CountStatus::Draft => CountEntryFlag::NotStarted,
            CountStatus::Posted => CountEntryFlag::Late,
            CountStatus::Cancelled => CountEntryFlag::Cancelled,
            CountStatus::Counting, CountStatus::Review => null,
        };

        if ($byStatus !== null) {
            return $byStatus;
        }

        $item = StockCountItem::query()->where('count_id', $count->id)->where('variant_id', $data->variantId)->first();

        if ($item === null) {
            $variant = ProductVariant::query()->with('product')->find($data->variantId);

            if ($variant === null || $variant->archived_at !== null || $variant->product->archived_at !== null) {
                return CountEntryFlag::UnknownItem;
            }

            if (! $variant->track_stock) {
                return CountEntryFlag::NotTracked;
            }

            $this->lockShop($count->store_id);

            if ($this->overlapping($count, [$variant->id]) !== null) {
                return CountEntryFlag::OtherCount;
            }

            $item = StockCountItem::query()->create(['count_id' => $count->id, 'variant_id' => $variant->id, 'round' => 1, 'added_during_count' => true]);
        } else {
            $variant = ProductVariant::query()->findOrFail($item->variant_id);
        }

        if ($data->round < $item->round) {
            return CountEntryFlag::OldRound;
        }

        if ($data->round > $item->round) {
            return CountEntryFlag::UnknownRound;
        }

        $quantity = BigDecimal::of($data->quantity);

        if (! $quantity->isZero() && ! $variant->unit->accepts((string) $quantity->abs())) {
            return CountEntryFlag::InvalidQuantity;
        }

        $sum = StockCountEntry::query()->where('count_id', $count->id)->where('variant_id', $item->variant_id)
            ->where('round', $item->round)->whereNull('flag')->sum('quantity');

        return BigDecimal::of((string) $sum)->plus($quantity)->isNegative() ? CountEntryFlag::BelowZero : null;
    }

    public function finish(StockCount $count, Membership $by): StockCount
    {
        return $this->move($count, [CountStatus::Counting], CountStatus::Review, 'stock.count_finished', ['finished_at' => now()]);
    }

    public function reopen(StockCount $count, Membership $by): StockCount
    {
        return $this->move($count, [CountStatus::Review], CountStatus::Counting, 'stock.count_reopened');
    }

    /**
     * CNT-07: the chosen items start their next round, and the count goes
     * back to counting.
     *
     * @param  list<string>  $variantIds
     */
    public function recount(StockCount $count, array $variantIds, Membership $by): StockCount
    {
        return DB::transaction(function () use ($count, $variantIds, $by): StockCount {
            $count = $this->locked($count, [CountStatus::Review]);
            $items = StockCountItem::query()->where('count_id', $count->id)->whereIn('variant_id', $variantIds)->get();

            if ($items->isEmpty() || $items->count() !== count(array_unique($variantIds))) {
                throw ValidationException::withMessages(['variant_ids' => __('backoffice.counts.errors.recount_items')]);
            }

            foreach ($items as $item) {
                $item->forceFill([
                    'round' => $item->round + 1,
                    'recount_requested_at' => now(),
                    'recount_requested_by_membership_id' => $by->id,
                ])->save();
            }

            $count->forceFill(['status' => CountStatus::Counting])->save();
            $this->audit('stock.count_recount', $count, null, ['items' => $items->count()]);

            return $count;
        });
    }

    public function cancel(StockCount $count, Membership $by): StockCount
    {
        return $this->move($count, [CountStatus::Draft, CountStatus::Counting, CountStatus::Review], CountStatus::Cancelled, 'stock.count_cancelled', [
            'cancelled_at' => now(),
            'cancelled_by_membership_id' => $by->id,
        ]);
    }

    /**
     * CNT-05, CNT-06, CNT-08: writes the result of every counted item and
     * corrects the ledger by the difference, as of the moment each item was
     * counted. Posting twice posts once.
     */
    public function post(StockCount $count, Membership $by, string $baseCurrency): StockCount
    {
        return DB::transaction(function () use ($count, $by, $baseCurrency): StockCount {
            $count = $this->lockedRow($count);

            if ($count->status === CountStatus::Posted) {
                return $count;
            }

            $count = $this->locked($count, [CountStatus::Review]);
            $rows = array_values(array_filter($this->report->rows($count, $baseCurrency), fn (CountRow $row): bool => $row->isCounted()));
            $changed = 0;

            foreach ($rows as $row) {
                if ($row->counted === null || $row->variance === null || $row->countedAt === null) {
                    continue;
                }

                $line = StockCountLine::query()->create([
                    'count_id' => $count->id,
                    'variant_id' => $row->item->variant_id,
                    'round' => $row->item->round,
                    'counted_at' => $row->countedAt,
                    'expected' => (string) $row->expected,
                    'counted' => (string) $row->counted,
                    'variance' => (string) $row->variance,
                    'unit_cost_minor' => $row->variant?->cost_minor,
                    'variance_value_minor' => $row->value === null ? null : $row->value->getMinorAmount()->toInt(),
                ]);

                if (! $row->variance->isZero()) {
                    $changed++;
                    $this->ledger->move(new StockMove(
                        storeId: $count->store_id,
                        variantId: $row->item->variant_id,
                        quantity: $row->variance,
                        reason: 'count_correction',
                        sourceType: 'stock_count',
                        sourceId: $count->id,
                        sourceLineId: $line->id,
                        occurredAt: $row->countedAt,
                        membershipId: $by->id,
                        unitCostMinor: $row->variant?->cost_minor,
                    ));
                }
            }

            $count->forceFill([
                'status' => CountStatus::Posted,
                'posted_at' => now(),
                'posted_by_membership_id' => $by->id,
            ])->save();

            $this->audit('stock.counted', $count, null, ['items' => count($rows), 'changed' => $changed]);

            return $count;
        });
    }

    /**
     * @param  list<CountStatus>  $from
     * @param  array<string, mixed>  $extra
     */
    private function move(StockCount $count, array $from, CountStatus $to, string $action, array $extra = []): StockCount
    {
        return DB::transaction(function () use ($count, $from, $to, $action, $extra): StockCount {
            $count = $this->locked($count, $from);
            $count->forceFill(['status' => $to, ...$extra])->save();
            $this->audit($action, $count);

            return $count;
        });
    }

    /**
     * The count, locked, in one of the states the step needs.
     *
     * @param  list<CountStatus>  $states
     */
    private function locked(StockCount $count, array $states): StockCount
    {
        $count = $this->lockedRow($count);

        if (! in_array($count->status, $states, true)) {
            throw ValidationException::withMessages(['count' => __('backoffice.counts.errors.state.'.$count->status->value)]);
        }

        return $count;
    }

    private function lockedRow(StockCount $count): StockCount
    {
        return StockCount::query()->whereKey($count->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Two counts in a shop start one at a time, so neither misses the
     * other's items.
     */
    private function lockShop(string $storeId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['stock_counts:'.$storeId]);
    }

    /**
     * An item counted that was not in the scope: added to the count, if it
     * keeps stock and no other open count in the shop holds it.
     */
    private function addItem(StockCount $count, string $variantId): StockCountItem
    {
        $variant = self::countable()->whereKey($variantId)->first();

        if ($variant === null) {
            throw ValidationException::withMessages(['variant_id' => __('backoffice.counts.errors.item')]);
        }

        $this->lockShop($count->store_id);
        $this->refuseOverlap($count, [$variant->id]);

        return StockCountItem::query()->create(['count_id' => $count->id, 'variant_id' => $variant->id, 'round' => 1, 'added_during_count' => true]);
    }

    /**
     * @param  list<string>  $ids
     */
    private function refuseOverlap(StockCount $count, array $ids): void
    {
        $other = $this->overlapping($count, $ids);

        if ($other !== null) {
            throw ValidationException::withMessages(['count' => __('backoffice.counts.errors.overlap', ['number' => $other->label()])]);
        }
    }

    /**
     * Another open count in the shop that holds any of these items.
     *
     * @param  list<string>  $ids
     */
    private function overlapping(StockCount $count, array $ids): ?StockCount
    {
        return StockCount::query()
            ->where('store_id', $count->store_id)
            ->whereKeyNot($count->id)
            ->whereIn('status', CountStatus::open())
            ->whereHas('items', fn (Builder $items) => $items->whereIn('variant_id', $ids))
            ->orderBy('number')
            ->first();
    }

    /**
     * The ids of the items the count covers, from its scope, as it is now.
     *
     * @return list<string>
     */
    private function scope(StockCount $count): array
    {
        $scope = $count->scope;
        $query = self::countable();

        if ($count->kind === CountKind::Partial) {
            $categories = $scope['category_ids'] ?? [];
            $suppliers = $scope['supplier_ids'] ?? [];
            $variants = $scope['variant_ids'] ?? [];

            $query->where(fn (Builder $inner) => $inner
                ->whereIn('product_variants.id', $variants)
                ->orWhereHas('product', fn (Builder $product) => $product->whereIn('category_id', $categories))
                ->orWhereExists(fn (QueryBuilder $item) => $item
                    ->from('supplier_items')
                    ->whereColumn('supplier_items.variant_id', 'product_variants.id')
                    ->whereIn('supplier_items.supplier_id', $suppliers)));
        }

        if ($count->kind === CountKind::Cycle) {
            $categories = $scope['category_ids'] ?? [];
            $lastCounted = DB::table('stock_count_lines')
                ->join('stock_counts', 'stock_counts.id', '=', 'stock_count_lines.count_id')
                ->where('stock_counts.store_id', $count->store_id)
                ->groupBy('stock_count_lines.variant_id')
                ->selectRaw('stock_count_lines.variant_id, max(stock_count_lines.counted_at) as counted_at');

            $query->when($categories !== [], fn (Builder $inner) => $inner->whereHas('product', fn (Builder $product) => $product->whereIn('category_id', $categories)))
                ->join('products', 'products.id', '=', 'product_variants.product_id')
                ->leftJoinSub($lastCounted, 'last_counted', 'last_counted.variant_id', '=', 'product_variants.id')
                ->orderByRaw('last_counted.counted_at asc nulls first')
                ->orderBy('products.name')
                ->orderBy('product_variants.position')
                ->limit($scope['size'] ?? self::DEFAULT_CYCLE);
        }

        /** @var list<string> */
        return $query->pluck('product_variants.id')->all();
    }

    /**
     * Active variants of active products that keep stock.
     *
     * @return Builder<ProductVariant>
     */
    private static function countable(): Builder
    {
        return ProductVariant::query()
            ->where('product_variants.track_stock', true)
            ->whereNull('product_variants.archived_at')
            ->whereHas('product', fn (Builder $product) => $product->whereNull('archived_at'));
    }

    /**
     * Checks the set-up: an open shop, and categories, suppliers and items
     * of this business; a partial count names at least one.
     */
    private function check(CountData $data): Store
    {
        $store = Store::query()->whereKey($data->storeId)->whereNull('archived_at')->first();
        $errors = [];

        if ($store === null) {
            $errors['store_id'] = __('backoffice.counts.errors.shop');
        }

        if (Category::query()->whereIn('id', $data->categoryIds)->count() !== count($data->categoryIds)) {
            $errors['category_ids'] = __('backoffice.counts.errors.category');
        }

        if (Supplier::query()->whereIn('id', $data->supplierIds)->count() !== count($data->supplierIds)) {
            $errors['supplier_ids'] = __('backoffice.counts.errors.supplier');
        }

        if (self::countable()->whereIn('product_variants.id', $data->variantIds)->count() !== count($data->variantIds)) {
            $errors['variant_ids'] = __('backoffice.counts.errors.items');
        }

        if ($data->kind === CountKind::Partial && $data->categoryIds === [] && $data->supplierIds === [] && $data->variantIds === []) {
            $errors['scope'] = __('backoffice.counts.errors.scope');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $store;
    }

    /**
     * @return array<string, mixed>
     */
    private static function settings(CountData $data): array
    {
        return [
            'kind' => $data->kind,
            'scope' => match ($data->kind) {
                CountKind::Full => [],
                CountKind::Partial => ['category_ids' => $data->categoryIds, 'supplier_ids' => $data->supplierIds, 'variant_ids' => $data->variantIds],
                CountKind::Cycle => ['category_ids' => $data->categoryIds, 'size' => $data->size],
            },
            'blind' => $data->blind,
            'recount_over_quantity' => $data->recountOverQuantity,
            'recount_over_value_minor' => $data->recountOverValueMinor,
            'note' => $data->note,
        ];
    }

    /**
     * The next CNT number in the business. An advisory lock held until the
     * transaction ends keeps two counts from taking the same number.
     */
    private function nextNumber(): int
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['stock_counts:'.$this->tenant->requireBusinessId()]);
        $highest = StockCount::query()->max('number');

        return (is_numeric($highest) ? (int) $highest : 0) + 1;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function audit(string $action, StockCount $count, ?Store $store = null, array $extra = []): void
    {
        $store ??= Store::query()->find($count->store_id);

        $this->audit->record($action, $count, after: [
            'number' => $count->label(),
            'shop' => $store?->name,
            'kind' => $count->kind->value,
            ...$extra,
        ]);
    }
}

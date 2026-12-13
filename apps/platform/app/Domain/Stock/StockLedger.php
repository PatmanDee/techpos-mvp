<?php

namespace App\Domain\Stock;

use App\Domain\Stock\Models\StockLevel;
use App\Domain\Stock\Models\StockMovement;
use App\Domain\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The stock ledger (spec 6.6.1, ADR 0026, ADR 0027). The only writer of
 * stock movements and stock levels: each movement adds its quantity to its
 * shop's level in the same transaction, in one statement, so two writers
 * at once never lose an update. Works in the current business.
 */
final readonly class StockLedger
{
    public function __construct(private TenantContext $tenant) {}

    /**
     * Writes the movement and moves the level. Returns null, and changes
     * nothing, when the movement was already written.
     */
    public function move(StockMove $move): ?StockMovement
    {
        $quantity = BigDecimal::of($move->quantity)->toScale(3, RoundingMode::HalfUp);
        // Times are stored without their offset, so they go in as UTC.
        $occurredAt = CarbonImmutable::instance($move->occurredAt)->utc();

        return DB::transaction(function () use ($move, $quantity, $occurredAt): ?StockMovement {
            $movement = StockMovement::query()->firstOrCreate(
                ['source_type' => $move->sourceType, 'source_line_id' => $move->sourceLineId],
                [
                    'store_id' => $move->storeId,
                    'variant_id' => $move->variantId,
                    'quantity' => (string) $quantity,
                    'reason' => $move->reason,
                    'source_id' => $move->sourceId,
                    'occurred_at' => $occurredAt,
                    'membership_id' => $move->membershipId,
                    'unit_cost_minor' => $move->unitCostMinor,
                ],
            );

            if (! $movement->wasRecentlyCreated) {
                return null;
            }

            DB::insert(
                'insert into stock_levels (id, business_id, store_id, variant_id, quantity, last_moved_at, updated_at)
                 values (?, ?, ?, ?, ?, ?, now())
                 on conflict (business_id, store_id, variant_id) do update
                 set quantity = stock_levels.quantity + excluded.quantity,
                     last_moved_at = greatest(stock_levels.last_moved_at, excluded.last_moved_at),
                     updated_at = now()',
                [(string) Str::uuid7(), $this->tenant->requireBusinessId(), $move->storeId, $move->variantId, (string) $quantity, $occurredAt],
            );

            return $movement;
        });
    }

    /**
     * The variant's level in the shop, locked until the transaction ends so
     * a "set to" works from a level nobody else is changing. A level that
     * does not exist yet is made at zero first, so it can be locked too.
     */
    public function lockedLevel(string $storeId, string $variantId): BigDecimal
    {
        DB::insert(
            'insert into stock_levels (id, business_id, store_id, variant_id, quantity, last_moved_at, updated_at)
             values (?, ?, ?, ?, 0, now(), now())
             on conflict (business_id, store_id, variant_id) do nothing',
            [(string) Str::uuid7(), $this->tenant->requireBusinessId(), $storeId, $variantId],
        );

        $level = StockLevel::query()
            ->where('store_id', $storeId)
            ->where('variant_id', $variantId)
            ->lockForUpdate()
            ->sole();

        return BigDecimal::of($level->quantity);
    }

    /**
     * CNT-05, ADR 0029: each variant's level in the shop as of a moment, the
     * sum of its movements that happened at or before it, whenever they
     * arrived. A sale made offline before an item was counted counts once
     * it syncs, however late. Variants without movements are 0.
     *
     * @param  array<string, CarbonInterface>  $moments  Variant id => the moment
     * @return array<string, BigDecimal>
     */
    public function levelsAsOf(string $storeId, array $moments): array
    {
        $levels = [];

        foreach (array_chunk($moments, 500, true) as $chunk) {
            $values = [];
            $bindings = [];

            foreach ($chunk as $variantId => $moment) {
                $values[] = '(?::uuid, ?::timestamptz)';
                $bindings[] = $variantId;
                $bindings[] = CarbonImmutable::instance($moment)->utc()->format('Y-m-d H:i:s.uP');
                $levels[$variantId] = BigDecimal::zero();
            }

            $rows = DB::select(
                'select m.variant_id, sum(m.quantity) as quantity
                 from (values '.implode(', ', $values).') as asked (variant_id, at)
                 join stock_movements m on m.variant_id = asked.variant_id and m.store_id = ?::uuid and m.occurred_at <= asked.at
                 group by m.variant_id',
                [...$bindings, $storeId],
            );

            foreach ($rows as $row) {
                if (is_object($row) && is_string($row->variant_id ?? null) && is_numeric($row->quantity ?? null)) {
                    $levels[$row->variant_id] = BigDecimal::of((string) $row->quantity);
                }
            }
        }

        return $levels;
    }

    /**
     * Rebuilds the current business's levels from its movements. Returns
     * how many levels it holds afterwards.
     */
    public function rebuild(): int
    {
        return DB::transaction(function (): int {
            DB::delete('delete from stock_levels');

            return DB::affectingStatement(
                'insert into stock_levels (id, business_id, store_id, variant_id, quantity, last_moved_at, updated_at)
                 select gen_random_uuid(), business_id, store_id, variant_id, sum(quantity), max(occurred_at), now()
                 from stock_movements
                 group by business_id, store_id, variant_id',
            );
        });
    }
}

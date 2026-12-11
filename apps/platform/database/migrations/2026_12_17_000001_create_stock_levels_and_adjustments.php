<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 5 slice 2 (ADR 0027): stock levels and adjustments (INV-01,
 * INV-03, INV-05, INV-08). Expand only.
 *
 * - stock_levels is the running total of stock_movements per shop and
 *   variant. It is updated, never appended to, by StockLedger::move() in
 *   the same transaction as each movement, and can be rebuilt from the
 *   ledger. Built here for the movements slice 1 wrote.
 * - stock_movements gains who moved the stock and the unit cost at the
 *   time; rows already written keep nulls (the table is append-only).
 * - stock_adjustments and their lines are append-only, like the ledger.
 * - product_variants gains track_stock and low_stock_at.
 * - Every new table has forced row-level security.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->uuid('membership_id')->nullable()->comment('ADR 0027: who moved it (cashier, approver or person adjusting)');
            $table->bigInteger('unit_cost_minor')->nullable()->comment('ADR 0027: base-currency unit cost at the time; null when not known');
            $table->index(['business_id', 'variant_id', 'occurred_at']);
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->boolean('track_stock')->default(true)->comment('ADR 0027: off for services, which hold no stock');
            $table->decimal('low_stock_at', 14, 3)->nullable()->comment('INV-05: low at or below this many base units, in every shop');
        });
        DB::statement('ALTER TABLE product_variants ADD CONSTRAINT product_variants_low_stock CHECK (low_stock_at IS NULL OR low_stock_at >= 0)');

        Schema::create('stock_levels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('store_id');
            $table->uuid('variant_id')->comment('No foreign key, like stock_movements');
            $table->decimal('quantity', 14, 3)->comment('Base units: the sum of the movements');
            $table->timestampTz('last_moved_at')->comment('Device time of the latest movement');
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(['business_id', 'store_id', 'variant_id']);
            $table->index(['business_id', 'variant_id']);
            $table->foreign(['business_id', 'store_id'])->references(['business_id', 'id'])->on('stores');
        });

        Schema::create('stock_adjustments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('store_id');
            $table->uuid('device_id')->nullable()->comment('The till it came from; null from the back office');
            $table->uuid('membership_id')->nullable()->comment('Who adjusted');
            $table->uuid('approved_by_membership_id')->nullable()->comment('ADR 0027 2b: the manager who approved on a till');
            $table->string('reason', 16)->comment('opening | damaged | expired | theft | own_use | correction | other');
            $table->text('note')->nullable();
            $table->timestampTz('occurred_at')->comment('When it was made (device time from a till)');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['business_id', 'id']);
            $table->index(['business_id', 'occurred_at']);
            $table->foreign(['business_id', 'store_id'])->references(['business_id', 'id'])->on('stores');
        });
        DB::statement("ALTER TABLE stock_adjustments ADD CONSTRAINT stock_adjustments_reason CHECK (reason IN ('opening', 'damaged', 'expired', 'theft', 'own_use', 'correction', 'other'))");

        Schema::create('stock_adjustment_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('adjustment_id');
            $table->smallInteger('position');
            $table->uuid('variant_id');
            $table->decimal('quantity', 14, 3)->comment('Base units: the change, below zero when taken out');
            $table->decimal('counted_quantity', 14, 3)->nullable()->comment('The count it was set to; null for add or remove');
            $table->bigInteger('unit_cost_minor')->nullable()->comment('Base currency, at the time; null when not known');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['business_id', 'adjustment_id']);
            $table->foreign(['business_id', 'adjustment_id'])->references(['business_id', 'id'])->on('stock_adjustments');
        });

        foreach (['stock_levels', 'stock_adjustments', 'stock_adjustment_lines'] as $name) {
            RowLevelSecurity::enableFor($name);
        }

        RowLevelSecurity::makeAppendOnly('stock_adjustments');
        RowLevelSecurity::makeAppendOnly('stock_adjustment_lines');

        // The levels of the movements slice 1 wrote, each business in turn:
        // both tables have forced row-level security.
        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE
                b record;
            BEGIN
                PERFORM set_config('app.platform_operator', 'on', true);

                FOR b IN SELECT id FROM businesses LOOP
                    PERFORM set_config('app.business_id', b.id::text, true);

                    INSERT INTO stock_levels (id, business_id, store_id, variant_id, quantity, last_moved_at, updated_at)
                    SELECT gen_random_uuid(), business_id, store_id, variant_id, sum(quantity), max(occurred_at), now()
                    FROM stock_movements
                    WHERE business_id = b.id
                    GROUP BY business_id, store_id, variant_id;
                END LOOP;

                PERFORM set_config('app.business_id', '', true);
                PERFORM set_config('app.platform_operator', '', true);
            END $$;
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_adjustment_lines');
        Schema::dropIfExists('stock_adjustments');
        Schema::dropIfExists('stock_levels');

        DB::statement('ALTER TABLE product_variants DROP CONSTRAINT IF EXISTS product_variants_low_stock');

        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropColumn(['track_stock', 'low_stock_at']);
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropIndex(['business_id', 'variant_id', 'occurred_at']);
            $table->dropColumn(['membership_id', 'unit_cost_minor']);
        });
    }
};

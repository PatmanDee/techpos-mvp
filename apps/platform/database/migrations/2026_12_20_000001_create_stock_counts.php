<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 5 slice 4a (ADR 0029): stock takes, CNT-01 to CNT-08. Expand only.
 *
 * - stock_counts is a workflow record (draft, counting, review, posted,
 *   cancelled), so it is updated; every step is audited.
 * - stock_count_items is the list to count, fixed when the count starts,
 *   with each item's round (a recount starts the next one). Updated until
 *   the count is posted.
 * - stock_count_entries is append-only: what each person or device counted,
 *   one row per scan or typed amount, adding up within the item's round. A
 *   mistake is fixed by another entry. Slice 4b's tills write here too,
 *   with their device, their own id and time, and a flag set on insert.
 * - stock_count_lines is append-only: the result for each counted item,
 *   written once when the count is posted. Its id is the source line of the
 *   count_correction movement (source type stock_count).
 * - stock_movements gains an index for the expected quantity "as of" the
 *   moment each item was counted (CNT-05).
 * - Every new table has forced row-level security.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_counts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->integer('number')->comment('CNT-000001: one sequence per business');
            $table->uuid('store_id');
            $table->string('kind', 8)->comment('full | partial | cycle');
            $table->jsonb('scope')->comment('category_ids, supplier_ids, variant_ids; size for a cycle count');
            $table->boolean('blind')->default(false)->comment('CNT-04: counters never see expected quantities');
            $table->decimal('recount_over_quantity', 14, 3)->nullable()->comment('CNT-07: a difference above this many base units needs a recount');
            $table->bigInteger('recount_over_value_minor')->nullable()->comment('CNT-07: a difference worth more than this (base currency) needs a recount');
            $table->text('note')->nullable();
            $table->string('status', 10)->default('draft')->comment('draft | counting | review | posted | cancelled');
            $table->uuid('created_by_membership_id')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->uuid('started_by_membership_id')->nullable();
            $table->timestampTz('finished_at')->nullable()->comment('Last sent to review');
            $table->timestampTz('posted_at')->nullable();
            $table->uuid('posted_by_membership_id')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->uuid('cancelled_by_membership_id')->nullable();
            $table->timestampsTz();
            $table->unique(['business_id', 'id']);
            $table->unique(['business_id', 'number']);
            $table->index(['business_id', 'store_id', 'status']);
            $table->foreign(['business_id', 'store_id'])->references(['business_id', 'id'])->on('stores');
        });
        DB::statement("ALTER TABLE stock_counts ADD CONSTRAINT stock_counts_kind CHECK (kind IN ('full', 'partial', 'cycle'))");
        DB::statement("ALTER TABLE stock_counts ADD CONSTRAINT stock_counts_status CHECK (status IN ('draft', 'counting', 'review', 'posted', 'cancelled'))");
        DB::statement('ALTER TABLE stock_counts ADD CONSTRAINT stock_counts_thresholds CHECK ((recount_over_quantity IS NULL OR recount_over_quantity >= 0) AND (recount_over_value_minor IS NULL OR recount_over_value_minor >= 0))');

        Schema::create('stock_count_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('count_id');
            $table->uuid('variant_id');
            $table->smallInteger('round')->default(1)->comment('CNT-07: a recount starts the next round; only the latest counts');
            $table->boolean('added_during_count')->default(false)->comment('Counted but not in the scope when the count started');
            $table->timestampTz('recount_requested_at')->nullable();
            $table->uuid('recount_requested_by_membership_id')->nullable();
            $table->timestampsTz();
            $table->unique(['business_id', 'count_id', 'variant_id']);
            $table->index(['business_id', 'variant_id']);
            $table->foreign(['business_id', 'count_id'])->references(['business_id', 'id'])->on('stock_counts');
        });

        Schema::create('stock_count_entries', function (Blueprint $table) {
            $table->uuid('id')->primary()->comment('UUIDv7 made by the page or the till: sending it again saves nothing');
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('count_id');
            $table->uuid('variant_id');
            $table->smallInteger('round');
            $table->decimal('quantity', 14, 3)->comment('Base units, signed: below zero takes back an earlier entry');
            $table->uuid('membership_id')->nullable()->comment('Who counted');
            $table->uuid('device_id')->nullable()->comment('The till it came from (slice 4b); null from the back office');
            $table->string('flag', 16)->nullable()->comment('Set on insert, never after: late | cancelled | old_round (slice 4b)');
            $table->timestampTz('occurred_at')->comment('When it was counted (device time from a till)');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['business_id', 'count_id', 'variant_id']);
            $table->foreign(['business_id', 'count_id'])->references(['business_id', 'id'])->on('stock_counts');
        });

        Schema::create('stock_count_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('count_id');
            $table->uuid('variant_id');
            $table->smallInteger('round');
            $table->timestampTz('counted_at')->comment('The last entry of the round: when the item was counted');
            $table->decimal('expected', 14, 3)->comment('CNT-05: the ledger as of counted_at');
            $table->decimal('counted', 14, 3);
            $table->decimal('variance', 14, 3)->comment('counted - expected; the count_correction movement');
            $table->bigInteger('unit_cost_minor')->nullable()->comment('Base currency, when posted; null when not known');
            $table->bigInteger('variance_value_minor')->nullable()->comment('Base currency; null when the cost is not known');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['business_id', 'count_id', 'variant_id']);
            $table->foreign(['business_id', 'count_id'])->references(['business_id', 'id'])->on('stock_counts');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->index(['business_id', 'store_id', 'variant_id', 'occurred_at'], 'stock_movements_as_of_index');
        });

        foreach (['stock_counts', 'stock_count_items', 'stock_count_entries', 'stock_count_lines'] as $name) {
            RowLevelSecurity::enableFor($name);
        }

        RowLevelSecurity::makeAppendOnly('stock_count_entries');
        RowLevelSecurity::makeAppendOnly('stock_count_lines');
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropIndex('stock_movements_as_of_index');
        });
        Schema::dropIfExists('stock_count_lines');
        Schema::dropIfExists('stock_count_entries');
        Schema::dropIfExists('stock_count_items');
        Schema::dropIfExists('stock_counts');
    }
};

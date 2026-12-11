<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 5 slice 2b (ADR 0027 part 8): stock on the till. Expand only.
 *
 * - businesses gains negative_stock (POS-09): allow, warn (the default) or
 *   block a sale that would take an item below zero. The till enforces it;
 *   the server only flags.
 * - stock_adjustment_flags holds what the server found about an adjustment
 *   a till uploaded. The adjustment is kept as made (ADR 0006); flags are
 *   append-only, with forced row-level security.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->string('negative_stock', 8)->default('warn')->comment('POS-09: allow | warn | block a sale that takes stock below zero');
        });
        DB::statement("ALTER TABLE businesses ADD CONSTRAINT businesses_negative_stock CHECK (negative_stock IN ('allow', 'warn', 'block'))");

        Schema::create('stock_adjustment_flags', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('adjustment_id');
            $table->string('reason', 32);
            $table->jsonb('details')->comment('The lines it is about, and any facts the owner needs');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['business_id', 'adjustment_id']);
            $table->foreign(['business_id', 'adjustment_id'])->references(['business_id', 'id'])->on('stock_adjustments');
        });

        RowLevelSecurity::enableFor('stock_adjustment_flags');
        RowLevelSecurity::makeAppendOnly('stock_adjustment_flags');
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_adjustment_flags');

        DB::statement('ALTER TABLE businesses DROP CONSTRAINT IF EXISTS businesses_negative_stock');

        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn('negative_stock');
        });
    }
};

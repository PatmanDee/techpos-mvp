<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 5 slice 3 (ADR 0028): suppliers and goods received with weighted
 * average cost (SUP-01 to SUP-04, INV-07). Expand only.
 *
 * - suppliers are mutable and archived, never deleted.
 * - supplier_items links an item to a supplier (SUP-02), learned from each
 *   receipt: the supplier's code and the pack last bought. Mutable.
 * - goods_receipts and their lines are append-only, like the ledger: a
 *   mistake is reversed by another receipt whose lines reference the
 *   originals, each line at most once.
 * - stock_movements keeps its columns; goods_receipt is a new source type,
 *   received and receipt_reversed new reasons (no check constraint holds
 *   them).
 * - Every new table has forced row-level security.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->string('name', 120);
            $table->string('contact_name', 120)->nullable();
            $table->string('phone', 20)->nullable()->comment('E.164');
            $table->string('whatsapp', 20)->nullable()->comment('E.164; for SUP-09 orders');
            $table->string('email', 190)->nullable();
            $table->text('address')->nullable();
            $table->smallInteger('terms_days')->nullable()->comment('Days to pay; null when paid on delivery or not agreed');
            $table->char('currency', 3)->nullable()->comment('The currency receipts from this supplier start in');
            $table->string('vat_number', 32)->nullable();
            $table->text('note')->nullable();
            $table->timestampsTz();
            $table->timestampTz('archived_at')->nullable();
            $table->unique(['business_id', 'id']);
        });
        DB::statement('CREATE UNIQUE INDEX suppliers_name_unique ON suppliers (business_id, lower(name)) WHERE archived_at IS NULL');
        DB::statement('ALTER TABLE suppliers ADD CONSTRAINT suppliers_terms CHECK (terms_days IS NULL OR terms_days BETWEEN 0 AND 365)');

        Schema::create('supplier_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('supplier_id');
            $table->uuid('variant_id');
            $table->string('supplier_code', 64)->nullable()->comment("The supplier's own code for the item");
            $table->uuid('pack_id')->nullable()->comment('The pack last bought; null for single units');
            $table->timestampTz('last_received_at');
            $table->timestampsTz();
            $table->unique(['business_id', 'supplier_id', 'variant_id']);
            $table->foreign(['business_id', 'supplier_id'])->references(['business_id', 'id'])->on('suppliers');
        });

        Schema::create('goods_receipts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->integer('number')->comment('GRV-000001: one sequence per business');
            $table->uuid('store_id');
            $table->uuid('supplier_id')->nullable()->comment('Null: received without a supplier');
            $table->string('supplier_invoice', 64)->nullable()->comment("The supplier's invoice or delivery note number");
            $table->date('invoice_date')->nullable();
            $table->char('currency', 3)->comment('The currency the costs were entered in');
            $table->decimal('rate_to_base', 18, 6)->comment('Units of currency per 1 base unit, as stored; 1 for the base');
            $table->bigInteger('total_minor')->comment('In currency; below zero for a reversal');
            $table->bigInteger('total_base_minor')->comment('In the base currency; below zero for a reversal');
            $table->uuid('membership_id')->nullable()->comment('Who received it');
            $table->text('note')->nullable();
            $table->uuid('reverses_receipt_id')->nullable()->comment('Set on a reversal: the receipt it reverses lines of');
            $table->timestampTz('occurred_at');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['business_id', 'id']);
            $table->unique(['business_id', 'number']);
            $table->index(['business_id', 'occurred_at']);
            $table->foreign(['business_id', 'store_id'])->references(['business_id', 'id'])->on('stores');
            $table->foreign(['business_id', 'supplier_id'])->references(['business_id', 'id'])->on('suppliers');
            $table->foreign(['business_id', 'reverses_receipt_id'])->references(['business_id', 'id'])->on('goods_receipts');
        });
        DB::statement('ALTER TABLE goods_receipts ADD CONSTRAINT goods_receipts_rate CHECK (rate_to_base > 0)');

        Schema::create('goods_receipt_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('receipt_id');
            $table->smallInteger('position');
            $table->uuid('variant_id');
            $table->uuid('pack_id')->nullable()->comment('The pack bought; null for single units');
            $table->decimal('pack_factor', 14, 3)->comment('Base units in one purchase unit, at the time; 1 for singles');
            $table->decimal('quantity', 14, 3)->comment('Purchase units; below zero on a reversal');
            $table->decimal('base_quantity', 14, 3)->comment('Base units moved: quantity x pack factor');
            $table->bigInteger('unit_cost_minor')->comment("Per purchase unit, in the receipt's currency");
            $table->bigInteger('total_minor')->comment("In the receipt's currency; below zero on a reversal");
            $table->bigInteger('total_base_minor')->comment('In the base currency; below zero on a reversal');
            $table->bigInteger('base_unit_cost_minor')->comment('Base currency per base unit, rounded once; on the movement');
            $table->bigInteger('cost_before_minor')->nullable()->comment("The item's cost before; null when unknown");
            $table->bigInteger('cost_after_minor')->nullable()->comment("The item's cost after (weighted average cost)");
            $table->string('supplier_code', 64)->nullable();
            $table->uuid('reverses_line_id')->nullable()->comment('Set on a reversal: the line it reverses');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['business_id', 'receipt_id']);
            $table->index(['business_id', 'variant_id']);
            $table->unique(['business_id', 'reverses_line_id']);
            $table->foreign(['business_id', 'receipt_id'])->references(['business_id', 'id'])->on('goods_receipts');
        });
        DB::statement('ALTER TABLE goods_receipt_lines ADD CONSTRAINT goods_receipt_lines_costs CHECK (unit_cost_minor >= 0 AND base_unit_cost_minor >= 0 AND pack_factor > 0)');

        foreach (['suppliers', 'supplier_items', 'goods_receipts', 'goods_receipt_lines'] as $name) {
            RowLevelSecurity::enableFor($name);
        }

        RowLevelSecurity::makeAppendOnly('goods_receipts');
        RowLevelSecurity::makeAppendOnly('goods_receipt_lines');
    }

    public function down(): void
    {
        Schema::dropIfExists('goods_receipt_lines');
        Schema::dropIfExists('goods_receipts');
        Schema::dropIfExists('supplier_items');
        Schema::dropIfExists('suppliers');
    }
};

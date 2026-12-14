<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 5 slice 7 (ADR 0028 part 10): orders sent to a supplier by WhatsApp
 * (SUP-09). Named for the purchase orders of SUP-05 (phase 2), which build
 * on these tables instead of replacing them. Expand only:
 *
 * - purchase_orders: one order, numbered PO-000001 per business. Its status
 *   is only "sent" for now; SUP-05 widens the check (part received, closed),
 *   so the row is not append-only.
 * - purchase_order_lines: what was asked for, append-only like a receipt's
 *   lines, with the shop's level and the low-stock level at the time.
 * - goods_receipts.purchase_order_id: the order a delivery was received
 *   against. Nullable; set when the receipt is written, never after.
 * - Both new tables have forced row-level security.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->integer('number')->comment('PO-000001: one sequence per business');
            $table->uuid('store_id')->comment('The shop the goods are for');
            $table->uuid('supplier_id');
            $table->string('status', 16)->default('sent')->comment('sent; SUP-05 adds more');
            $table->string('sent_via', 16)->comment("whatsapp: opened in the owner's own WhatsApp (wa.me)");
            $table->string('sent_to', 20)->nullable()->comment("The supplier's WhatsApp (E.164) at the time; null when the owner chose the chat");
            $table->uuid('membership_id')->nullable()->comment('Who sent it');
            $table->text('note')->nullable();
            $table->timestampTz('sent_at');
            $table->timestampsTz();
            $table->unique(['business_id', 'id']);
            $table->unique(['business_id', 'number']);
            $table->index(['business_id', 'sent_at']);
            $table->foreign(['business_id', 'store_id'])->references(['business_id', 'id'])->on('stores');
            $table->foreign(['business_id', 'supplier_id'])->references(['business_id', 'id'])->on('suppliers');
        });
        DB::statement("ALTER TABLE purchase_orders ADD CONSTRAINT purchase_orders_status CHECK (status IN ('sent'))");
        DB::statement("ALTER TABLE purchase_orders ADD CONSTRAINT purchase_orders_sent_via CHECK (sent_via IN ('whatsapp'))");

        Schema::create('purchase_order_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('order_id');
            $table->smallInteger('position');
            $table->uuid('variant_id');
            $table->uuid('pack_id')->nullable()->comment('The pack asked for; null for single units');
            $table->decimal('pack_factor', 14, 3)->comment('Base units in one purchase unit, at the time; 1 for singles');
            $table->decimal('quantity', 14, 3)->comment('Purchase units asked for');
            $table->decimal('base_quantity', 14, 3)->comment('Base units: quantity x pack factor');
            $table->string('supplier_code', 64)->nullable()->comment("The supplier's code at the time (SUP-02)");
            $table->decimal('level', 14, 3)->comment("The shop's level when the order was sent, in base units");
            $table->decimal('low_stock_at', 14, 3)->nullable()->comment("The item's low-stock level at the time (INV-05)");
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['business_id', 'order_id']);
            $table->index(['business_id', 'variant_id']);
            $table->foreign(['business_id', 'order_id'])->references(['business_id', 'id'])->on('purchase_orders');
        });
        DB::statement('ALTER TABLE purchase_order_lines ADD CONSTRAINT purchase_order_lines_quantities CHECK (quantity > 0 AND pack_factor > 0)');

        Schema::table('goods_receipts', function (Blueprint $table) {
            $table->uuid('purchase_order_id')->nullable()->comment('SUP-09: the order this delivery was received against');
            $table->index(['business_id', 'purchase_order_id']);
            $table->foreign(['business_id', 'purchase_order_id'])->references(['business_id', 'id'])->on('purchase_orders');
        });

        RowLevelSecurity::enableFor('purchase_orders');
        RowLevelSecurity::enableFor('purchase_order_lines');
        RowLevelSecurity::makeAppendOnly('purchase_order_lines');
    }

    public function down(): void
    {
        Schema::table('goods_receipts', function (Blueprint $table) {
            $table->dropForeign(['business_id', 'purchase_order_id']);
            $table->dropIndex(['business_id', 'purchase_order_id']);
            $table->dropColumn('purchase_order_id');
        });
        Schema::dropIfExists('purchase_order_lines');
        Schema::dropIfExists('purchase_orders');
    }
};

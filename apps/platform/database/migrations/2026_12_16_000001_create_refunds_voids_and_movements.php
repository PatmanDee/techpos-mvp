<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 5 slice 1 (ADR 0026): refunds and voids made on a till, and the
 * first stock and cash ledgers (RET-01 to RET-06, ADR 0002, ADR 0004,
 * ADR 0006).
 *
 * - A refund and a void point at the original sale by id with no foreign
 *   key: one that arrives before its sale is stored and flagged, never
 *   refused (ADR 0006).
 * - A refund copies its lines' variant, pack, quantity and money, so its
 *   stock and cash movements never depend on the original being present.
 * - Stock and cash movements are written by the server from sales, refunds
 *   and voids; devices never upload them. One row per source line or
 *   currency, unique, so a repeated check writes nothing twice.
 * - Every table is append-only with forced row-level security.
 * - sale_lines gains the pack and its factor (expand only): a pack line
 *   moves factor x quantity units of stock.
 */
return new class extends Migration
{
    private const array TABLES = [
        'refunds', 'refund_lines', 'refund_payouts', 'sale_voids', 'reversal_flags',
        'stock_movements', 'cash_movements',
    ];

    public function up(): void
    {
        Schema::table('sale_lines', function (Blueprint $table) {
            $table->uuid('pack_id')->nullable()->comment('ADR 0020: the pack sold; null for a single');
            $table->decimal('pack_factor', 12, 3)->nullable()->comment('Base units in the pack at the time of sale');
        });

        Schema::create('refunds', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('store_id');
            $table->uuid('device_id');
            $table->uuid('sale_id')->comment('The original sale; no foreign key, it may arrive later (ADR 0006)');
            $table->uuid('cashier_membership_id')->nullable();
            $table->uuid('approved_by_membership_id')->nullable()->comment('RET-06: the manager who approved a refund above the limit');
            $table->string('receipt_number', 40);
            $table->char('currency', 3)->comment('The original sale currency');
            $table->char('base_currency', 3);
            $table->decimal('rate', 18, 6)->comment('The sale currency per 1 base unit, as stored on the sale');
            $table->bigInteger('total_minor')->comment('What the customer is owed, in the sale currency');
            $table->bigInteger('tax_minor');
            $table->bigInteger('rounding_minor')->comment('ADR 0009: owed minus payouts converted; negative when the customer got more');
            $table->string('reason', 255)->nullable();
            $table->timestampTz('device_created_at');
            $table->timestampTz('server_received_at')->useCurrent();
            $table->unique(['business_id', 'id']);
            $table->index(['business_id', 'sale_id']);
            $table->index(['business_id', 'device_created_at']);
            $table->foreign(['business_id', 'store_id'])->references(['business_id', 'id'])->on('stores');
            $table->foreign(['business_id', 'device_id'])->references(['business_id', 'id'])->on('devices');
        });

        Schema::create('refund_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('refund_id');
            $table->smallInteger('position');
            $table->uuid('sale_line_id')->comment('The original line; no foreign key');
            $table->uuid('item_id')->nullable()->comment('The variant, copied from the original line');
            $table->uuid('pack_id')->nullable();
            $table->decimal('pack_factor', 12, 3)->nullable();
            $table->string('name');
            $table->decimal('quantity', 14, 3)->comment('0 for a surcharge or method discount line');
            $table->bigInteger('total_minor');
            $table->bigInteger('tax_minor');
            $table->boolean('restock')->comment('RET-05: false when the item came back damaged');
            $table->timestampTz('server_received_at')->useCurrent();
            $table->index(['business_id', 'refund_id']);
            $table->index(['business_id', 'sale_line_id']);
            $table->foreign(['business_id', 'refund_id'])->references(['business_id', 'id'])->on('refunds');
        });

        Schema::create('refund_payouts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('refund_id');
            $table->smallInteger('position');
            $table->string('kind', 16)->comment('cash | wallet | electronic (RET-02)');
            $table->string('method', 32)->nullable()->comment('For electronic: the method paid back to');
            $table->uuid('payment_method_id')->nullable();
            $table->string('reference', 64)->nullable();
            $table->char('currency', 3);
            $table->bigInteger('amount_minor');
            $table->decimal('rate', 18, 6)->comment('The sale\'s stored rate, or today\'s for a currency the sale did not use (RET-03)');
            $table->bigInteger('in_sale_currency_minor');
            $table->timestampTz('server_received_at')->useCurrent();
            $table->index(['business_id', 'refund_id']);
            $table->foreign(['business_id', 'refund_id'])->references(['business_id', 'id'])->on('refunds');
        });

        Schema::create('sale_voids', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('store_id');
            $table->uuid('device_id');
            $table->uuid('sale_id')->comment('The voided sale; no foreign key, it may arrive later (ADR 0006)');
            $table->uuid('cashier_membership_id')->nullable();
            $table->uuid('approved_by_membership_id')->nullable()->comment('RET-06: always needed for a void');
            $table->string('reason', 255)->nullable();
            $table->timestampTz('device_created_at');
            $table->timestampTz('server_received_at')->useCurrent();
            $table->unique(['business_id', 'id']);
            $table->index(['business_id', 'sale_id']);
            $table->foreign(['business_id', 'store_id'])->references(['business_id', 'id'])->on('stores');
            $table->foreign(['business_id', 'device_id'])->references(['business_id', 'id'])->on('devices');
        });

        // LPV-07 for refunds and voids. Resolving a flag is a new row, never an edit.
        Schema::create('reversal_flags', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->string('subject_type', 16)->comment('refund | void');
            $table->uuid('subject_id');
            $table->string('reason', 32);
            $table->jsonb('details');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['business_id', 'subject_type', 'subject_id']);
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('store_id');
            $table->uuid('variant_id');
            $table->decimal('quantity', 14, 3)->comment('Base units; negative out of stock, positive back in');
            $table->string('reason', 16)->comment('sale | refund | void');
            $table->string('source_type', 16)->comment('sale | refund | void');
            $table->uuid('source_id');
            $table->uuid('source_line_id')->comment('The sale or refund line that moved the stock');
            $table->timestampTz('occurred_at')->comment('Device time of the sale, refund or void');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['business_id', 'source_type', 'source_line_id']);
            $table->index(['business_id', 'store_id', 'variant_id']);
            $table->foreign(['business_id', 'store_id'])->references(['business_id', 'id'])->on('stores');
        });

        Schema::create('cash_movements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('store_id');
            $table->uuid('device_id');
            $table->uuid('shift_id')->nullable()->comment('Stage 6: the shift; null until shifts exist');
            $table->char('currency', 3);
            $table->bigInteger('amount_minor')->comment('Into the drawer when positive, out when negative');
            $table->string('reason', 16)->comment('sale | refund | void');
            $table->string('source_type', 16);
            $table->uuid('source_id');
            $table->timestampTz('occurred_at');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['business_id', 'source_type', 'source_id', 'currency']);
            $table->index(['business_id', 'device_id', 'occurred_at']);
            $table->foreign(['business_id', 'store_id'])->references(['business_id', 'id'])->on('stores');
            $table->foreign(['business_id', 'device_id'])->references(['business_id', 'id'])->on('devices');
        });

        foreach (self::TABLES as $name) {
            RowLevelSecurity::enableFor($name);
            RowLevelSecurity::makeAppendOnly($name);
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $name) {
            Schema::dropIfExists($name);
        }

        Schema::table('sale_lines', function (Blueprint $table) {
            $table->dropColumn(['pack_id', 'pack_factor']);
        });
    }
};

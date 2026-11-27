<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sales as uploaded by devices, and the idempotency store for uploads
 * (spec 7.3, 9.3, ADR 0002, ADR 0004, ADR 0006, ADR 0012).
 *
 * Every table is append-only and carries forced row-level security. Ids
 * are generated on the device (UUIDv7). Lines keep a copy of the price and
 * tax rate used at the time of sale, so the server can recompute the sale
 * and stored values are never recalculated later.
 */
return new class extends Migration
{
    private const array TABLES = ['sales', 'sale_lines', 'sale_tenders', 'sale_change_parts', 'sale_flags', 'sync_upload_items'];

    public function up(): void
    {
        Schema::create('sales', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('store_id');
            $table->uuid('device_id');
            $table->uuid('cashier_membership_id')->nullable()->comment('Null when the device named someone who is not a member (flagged)');
            $table->string('receipt_number', 40);
            $table->char('currency', 3)->comment('Transaction currency: every line and total is in it');
            $table->char('base_currency', 3);
            $table->decimal('rate', 18, 6)->comment('Units of the sale currency per 1 base unit at the time of sale');
            $table->boolean('prices_include_tax');
            $table->bigInteger('subtotal_minor');
            $table->bigInteger('discount_minor');
            $table->bigInteger('cart_discount_minor');
            $table->bigInteger('tax_minor');
            $table->bigInteger('total_minor')->comment('Including method surcharge lines');
            $table->bigInteger('rounding_minor')->comment('ADR 0009: negative when the customer got more');
            $table->timestampTz('device_created_at');
            $table->timestampTz('server_received_at')->useCurrent();
            $table->unique(['business_id', 'id']);
            $table->index(['business_id', 'receipt_number']);
            $table->index(['business_id', 'device_created_at']);
            $table->foreign(['business_id', 'store_id'])->references(['business_id', 'id'])->on('stores');
            $table->foreign(['business_id', 'device_id'])->references(['business_id', 'id'])->on('devices');
            $table->foreign(['business_id', 'cashier_membership_id'])->references(['business_id', 'id'])->on('memberships');
        });

        Schema::create('sale_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('sale_id');
            $table->smallInteger('position');
            $table->uuid('item_id')->nullable()->comment('Catalogue item; the foreign key arrives with Stage 3');
            $table->string('name');
            $table->bigInteger('unit_price_minor');
            $table->decimal('quantity', 14, 3);
            $table->string('tax_category', 32);
            $table->decimal('tax_rate', 7, 4)->comment('Percent in force at the time of sale');
            $table->bigInteger('discount_minor');
            $table->bigInteger('cart_discount_minor');
            $table->bigInteger('amount_minor');
            $table->bigInteger('tax_minor');
            $table->bigInteger('total_minor');
            $table->timestampTz('server_received_at')->useCurrent();
            $table->index(['business_id', 'sale_id']);
            $table->foreign(['business_id', 'sale_id'])->references(['business_id', 'id'])->on('sales');
        });

        Schema::create('sale_tenders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('sale_id');
            $table->smallInteger('position');
            $table->string('kind', 16);
            $table->string('method', 32);
            $table->char('currency', 3);
            $table->bigInteger('amount_minor')->comment('In the tender currency');
            $table->decimal('rate', 18, 6)->comment('Units of the tender currency per 1 base unit');
            $table->bigInteger('in_sale_currency_minor');
            $table->bigInteger('fee_minor')->nullable()->comment('PAY-12, in the tender currency');
            $table->timestampTz('server_received_at')->useCurrent();
            $table->index(['business_id', 'sale_id']);
            $table->foreign(['business_id', 'sale_id'])->references(['business_id', 'id'])->on('sales');
        });

        Schema::create('sale_change_parts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('sale_id');
            $table->smallInteger('position');
            $table->string('kind', 16)->comment('cash | wallet');
            $table->char('currency', 3);
            $table->bigInteger('amount_minor');
            $table->decimal('rate', 18, 6);
            $table->bigInteger('in_sale_currency_minor');
            $table->timestampTz('server_received_at')->useCurrent();
            $table->index(['business_id', 'sale_id']);
            $table->foreign(['business_id', 'sale_id'])->references(['business_id', 'id'])->on('sales');
        });

        // LPV-07: what the server found when it recomputed a sale.
        // Resolving a flag will be a separate event, never an edit.
        Schema::create('sale_flags', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('sale_id');
            $table->string('reason', 32);
            $table->jsonb('details');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['business_id', 'sale_id']);
            $table->foreign(['business_id', 'sale_id'])->references(['business_id', 'id'])->on('sales');
        });

        // Every uploaded item, applied or refused, with its raw payload, so a
        // repeated key returns the original result and nothing is ever lost.
        Schema::create('sync_upload_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('device_id');
            $table->string('idempotency_key', 128)->nullable()->comment('Null only for items too malformed to carry one');
            $table->string('op', 8)->nullable();
            $table->string('table_name', 64)->nullable();
            $table->string('row_id', 64)->nullable();
            $table->string('status', 16)->comment('applied | refused');
            $table->string('reason', 32)->nullable();
            $table->jsonb('flags')->comment('Reasons reported for the row, e.g. sale mismatches');
            $table->jsonb('payload');
            $table->timestampTz('device_ts')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['business_id', 'idempotency_key']);
            $table->index(['business_id', 'device_id', 'created_at']);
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
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Till slice 3 (ADR 0025, POS-04, POS-05, POS-06, POS-10, POS-12): what a
 * line is, its note, the till's price before an override, and who approved
 * an override or a discount above the cashier's limit; on the sale, the
 * price level used and who approved the cart discount or the level.
 *
 * Expand only: older apps send none of these and their sales check as
 * before. No foreign keys on the membership and level ids: a completed sale
 * is never refused (ADR 0006); CheckSale flags an approver who may not
 * approve instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_lines', function (Blueprint $table) {
            $table->string('kind', 16)->nullable()
                ->comment('item, custom (+ Amount), surcharge or method_discount; null from older apps');
            $table->string('note', 255)->nullable();
            $table->bigInteger('list_price_minor')->nullable()
                ->comment('The till price before a price override (POS-10); null when not overridden');
            $table->uuid('approved_by_membership_id')->nullable()
                ->comment('Who approved the override or a discount above the cashier limit');
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->uuid('price_level_id')->nullable()->comment('The price level used (POS-12); null for Retail from older apps');
            $table->uuid('price_level_approved_by_membership_id')->nullable();
            $table->uuid('cart_discount_approved_by_membership_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn(['price_level_id', 'price_level_approved_by_membership_id', 'cart_discount_approved_by_membership_id']);
        });

        Schema::table('sale_lines', function (Blueprint $table) {
            $table->dropColumn(['kind', 'note', 'list_price_minor', 'approved_by_membership_id']);
        });
    }
};

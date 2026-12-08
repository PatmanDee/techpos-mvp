<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 3e (ADR 0021): prices per shop (LOC-01).
 *
 * - `variant_prices.store_id`: null for the business's price, else a shop's
 *   own price for that level and currency. A composite key keeps it on a
 *   shop of the same business. One price per variant or pack, level,
 *   currency and shop.
 * - `price_changes.store_id`: the shop a price change was for (PRD-10).
 *
 * Expand only: every existing price stays a business price. Both tables
 * already have forced row-level security (ADR 0017).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['variant_prices', 'price_changes'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->uuid('store_id')->nullable()->comment('LOC-01: null for the business price, else the shop it is for');
                $blueprint->foreign(['business_id', 'store_id'])->references(['business_id', 'id'])->on('stores');
            });
        }

        DB::statement('DROP INDEX variant_prices_unique');
        DB::statement('CREATE UNIQUE INDEX variant_prices_unique ON variant_prices (variant_id, pack_id, price_level_id, currency, store_id) NULLS NOT DISTINCT');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX variant_prices_unique');
        DB::statement('DELETE FROM variant_prices WHERE store_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX variant_prices_unique ON variant_prices (variant_id, pack_id, price_level_id, currency) NULLS NOT DISTINCT');

        foreach (['variant_prices', 'price_changes'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropForeign(['business_id', 'store_id']);
                $blueprint->dropColumn('store_id');
            });
        }
    }
};

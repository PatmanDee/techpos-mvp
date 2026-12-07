<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 3c (ADR 0018): the shop's exchange rates (CUR-02) and the price
 * step per currency (CUR-05).
 *
 * - `exchange_rates` is a tenant table, append-only: a new rate is a new
 *   row, in force from `effective_at`. A row without a shop is the
 *   business's rate; a row with one overrides it for that shop, and a shop
 *   row without a rate hands the shop back to the business rate.
 * - `business_currencies` gains the price step and its direction (expand
 *   only).
 * - The Owner and Manager roles of existing businesses get `rates.manage`.
 *
 * Not synced to devices yet: the PowerSync streams come after the phone
 * spike (Stage 2.5).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('store_id')->nullable()->comment('Null: the whole business');
            $table->char('currency', 3);
            $table->decimal('rate', 18, 6)->nullable()->comment('Units per 1 base unit. Null only on a shop row: use the business rate');
            $table->timestampTz('effective_at');
            $table->uuid('set_by_user_id')->nullable();
            $table->bigInteger('seq')->generatedAs()->always()->comment('Save order: of two rows for the same time, the later save wins');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['business_id', 'currency', 'effective_at']);
            $table->unique('seq');
            $table->foreign(['business_id', 'store_id'])->references(['business_id', 'id'])->on('stores');
        });
        DB::statement('ALTER TABLE exchange_rates ADD CONSTRAINT exchange_rates_rate CHECK ((rate IS NOT NULL AND rate > 0) OR (rate IS NULL AND store_id IS NOT NULL))');

        RowLevelSecurity::enableFor('exchange_rates');
        RowLevelSecurity::makeAppendOnly('exchange_rates');

        Schema::table('business_currencies', function (Blueprint $table) {
            $table->bigInteger('price_step_minor')->nullable()->comment('CUR-05: worked-out prices are rounded to it. Null: to the minor unit');
            $table->string('price_rounding', 8)->default('nearest')->comment('nearest | up | down');
        });
        DB::statement('ALTER TABLE business_currencies ADD CONSTRAINT business_currencies_price_step CHECK (price_step_minor IS NULL OR price_step_minor > 0)');

        // Each business's roles are written as that business, because
        // row-level security applies here too.
        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE
                b record;
            BEGIN
                PERFORM set_config('app.platform_operator', 'on', true);

                FOR b IN SELECT id FROM businesses LOOP
                    PERFORM set_config('app.business_id', b.id::text, true);

                    UPDATE roles
                    SET permissions = permissions || '["rates.manage"]'::jsonb
                    WHERE business_id = b.id
                      AND key IN ('owner', 'manager')
                      AND NOT permissions ? 'rates.manage';
                END LOOP;

                PERFORM set_config('app.business_id', '', true);
                PERFORM set_config('app.platform_operator', '', true);
            END $$;
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');

        DB::statement('ALTER TABLE business_currencies DROP CONSTRAINT IF EXISTS business_currencies_price_step');

        Schema::table('business_currencies', function (Blueprint $table) {
            $table->dropColumn(['price_step_minor', 'price_rounding']);
        });
    }
};

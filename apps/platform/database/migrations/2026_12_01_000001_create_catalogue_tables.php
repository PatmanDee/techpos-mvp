<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Stage 3a, the catalogue (ADR 0017): national VAT rates, and per business
 * categories, price levels, products, variants, barcodes, prices and the
 * price history.
 *
 * - `tax_rates` is global and append-only: a change is a new dated row.
 * - Every other table is a tenant table with forced row-level security;
 *   `price_changes` is append-only.
 * - Money is integer minor units (ADR 0002). Costs are in the base currency.
 *
 * Not synced to devices yet: the PowerSync streams come after the phone
 * spike (Stage 2.5).
 */
return new class extends Migration
{
    /** @var list<string> */
    private const array TENANT_TABLES = [
        'categories', 'price_levels', 'products', 'product_variants', 'variant_barcodes', 'variant_prices', 'price_changes',
    ];

    public function up(): void
    {
        Schema::create('tax_rates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('category', 16)->comment('standard | zero_rated | exempt (TAX-02)');
            $table->decimal('rate_percent', 7, 4);
            $table->date('effective_from')->comment('First day in force, in Harare (TAX-03)');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['category', 'effective_from']);
        });
        DB::statement('ALTER TABLE tax_rates ADD CONSTRAINT tax_rates_rate CHECK (rate_percent >= 0 AND rate_percent <= 100)');
        RowLevelSecurity::makeAppendOnly('tax_rates');

        Schema::create('categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->string('name', 64);
            $table->timestampsTz();
            $table->timestampTz('archived_at')->nullable();
            $table->unique(['business_id', 'id']);
        });
        DB::statement('CREATE UNIQUE INDEX categories_name_unique ON categories (business_id, lower(name))');

        Schema::create('price_levels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->string('key', 16)->nullable()->comment('retail | wholesale for the built-in levels; null for custom ones');
            $table->string('name', 64);
            $table->smallInteger('position')->default(0);
            $table->timestampsTz();
            $table->timestampTz('archived_at')->nullable();
            $table->unique(['business_id', 'key']);
            $table->unique(['business_id', 'id']);
        });
        DB::statement('CREATE UNIQUE INDEX price_levels_name_unique ON price_levels (business_id, lower(name))');

        Schema::create('products', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('category_id')->nullable();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('tax_category', 16)->default('standard');
            $table->boolean('available_for_sale')->default(true);
            $table->timestampsTz();
            $table->timestampTz('archived_at')->nullable();
            $table->unique(['business_id', 'id']);
            $table->index(['business_id', 'name']);
            $table->foreign(['business_id', 'category_id'])->references(['business_id', 'id'])->on('categories');
        });

        Schema::create('product_variants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('product_id');
            $table->string('name', 64)->nullable()->comment('Null for the one variant of a simple product');
            $table->string('sku', 32);
            $table->bigInteger('cost_minor')->nullable()->comment('Base currency, per unit. Null: cost unknown');
            $table->smallInteger('position')->default(0);
            $table->timestampsTz();
            $table->timestampTz('archived_at')->nullable();
            $table->unique(['business_id', 'id']);
            $table->foreign(['business_id', 'product_id'])->references(['business_id', 'id'])->on('products');
        });
        DB::statement('CREATE UNIQUE INDEX product_variants_sku_unique ON product_variants (business_id, upper(sku))');
        DB::statement('ALTER TABLE product_variants ADD CONSTRAINT product_variants_cost CHECK (cost_minor IS NULL OR cost_minor >= 0)');

        Schema::create('variant_barcodes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('variant_id');
            $table->string('barcode', 64);
            $table->timestampsTz();
            $table->unique(['business_id', 'barcode']);
            $table->foreign(['business_id', 'variant_id'])->references(['business_id', 'id'])->on('product_variants');
        });

        Schema::create('variant_prices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('variant_id');
            $table->uuid('price_level_id');
            $table->char('currency', 3);
            $table->bigInteger('price_minor');
            $table->timestampsTz();
            $table->unique(['variant_id', 'price_level_id', 'currency']);
            $table->foreign(['business_id', 'variant_id'])->references(['business_id', 'id'])->on('product_variants');
            $table->foreign(['business_id', 'price_level_id'])->references(['business_id', 'id'])->on('price_levels');
        });
        DB::statement('ALTER TABLE variant_prices ADD CONSTRAINT variant_prices_price CHECK (price_minor >= 0)');

        // PRD-10: every price and cost change, never edited.
        Schema::create('price_changes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('variant_id');
            $table->string('kind', 8)->comment('price | cost');
            $table->uuid('price_level_id')->nullable()->comment('Null for a cost change');
            $table->char('currency', 3);
            $table->bigInteger('old_minor')->nullable()->comment('Null: there was none');
            $table->bigInteger('new_minor')->nullable()->comment('Null: removed');
            $table->uuid('changed_by_user_id')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['business_id', 'variant_id', 'created_at']);
            $table->foreign(['business_id', 'variant_id'])->references(['business_id', 'id'])->on('product_variants');
        });

        foreach (self::TENANT_TABLES as $table) {
            RowLevelSecurity::enableFor($table);
        }

        RowLevelSecurity::makeAppendOnly('price_changes');

        // TAX-06: the ZIMRA rates in force.
        foreach (['standard' => '15.5', 'zero_rated' => '0', 'exempt' => '0'] as $category => $rate) {
            DB::table('tax_rates')->insert([
                'id' => (string) Str::uuid7(),
                'category' => $category,
                'rate_percent' => $rate,
                'effective_from' => '2026-01-01',
            ]);
        }

        // Existing businesses get the two built-in price levels, each written
        // as its own business because row-level security applies here too.
        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE
                b record;
            BEGIN
                PERFORM set_config('app.platform_operator', 'on', true);

                FOR b IN SELECT id FROM businesses LOOP
                    PERFORM set_config('app.business_id', b.id::text, true);

                    INSERT INTO price_levels (id, business_id, key, name, position, created_at, updated_at)
                    VALUES (gen_random_uuid(), b.id, 'retail', 'Retail', 0, now(), now()),
                           (gen_random_uuid(), b.id, 'wholesale', 'Wholesale', 1, now(), now());
                END LOOP;

                PERFORM set_config('app.business_id', '', true);
                PERFORM set_config('app.platform_operator', '', true);
            END $$;
        SQL);
    }

    public function down(): void
    {
        foreach (array_reverse(self::TENANT_TABLES) as $table) {
            Schema::dropIfExists($table);
        }

        Schema::dropIfExists('tax_rates');
    }
};

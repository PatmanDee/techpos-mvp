<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 3b (ADR 0020): units, packs, open prices, tiles and images.
 *
 * - `product_variants` gains its base unit (PRD-04) and the open-price flag
 *   (PRD-06); `products` gains its till tile (PRD-15). Expand only, with
 *   defaults that keep every existing product as it was.
 * - `variant_packs` (PRD-03) is a tenant table: a pack of `factor` base
 *   units, archived, never deleted. Barcodes, prices and price history may
 *   name a pack; a composite key keeps a pack on its own variant.
 * - `product_images` (PRD-01) is a tenant table; files live on a private
 *   disk.
 *
 * Not synced to devices yet: the PowerSync streams come after the phone
 * spike (Stage 2.5).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->string('unit', 8)->default('each')->comment('PRD-04: each | kg | g | l | ml | m. Stock, cost and the main price are per unit');
            $table->boolean('open_price')->default(false)->comment('PRD-06: the price is typed at the till');
        });
        DB::statement("ALTER TABLE product_variants ADD CONSTRAINT product_variants_unit CHECK (unit IN ('each', 'kg', 'g', 'l', 'ml', 'm'))");

        Schema::table('products', function (Blueprint $table) {
            $table->string('tile_colour', 16)->nullable()->comment('PRD-15: a palette colour; null for the plain tile');
            $table->string('tile_shape', 8)->default('square')->comment('square | round');
            $table->boolean('tile_image')->default(false)->comment('Show the first image instead of the colour');
        });
        DB::statement("ALTER TABLE products ADD CONSTRAINT products_tile_shape CHECK (tile_shape IN ('square', 'round'))");
        DB::statement("ALTER TABLE products ADD CONSTRAINT products_tile_colour CHECK (tile_colour IS NULL OR tile_colour IN ('slate', 'red', 'orange', 'amber', 'yellow', 'lime', 'green', 'teal', 'sky', 'blue', 'violet', 'pink'))");

        Schema::create('variant_packs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('variant_id');
            $table->string('name', 32);
            $table->decimal('factor', 12, 3)->comment('Base units in one pack');
            $table->boolean('sold')->comment('Offered at the till');
            $table->boolean('bought')->comment('Offered when receiving stock (Stage 5)');
            $table->smallInteger('position')->default(0);
            $table->timestampsTz();
            $table->timestampTz('archived_at')->nullable();
            $table->unique(['business_id', 'id']);
            $table->unique(['business_id', 'variant_id', 'id']);
            $table->foreign(['business_id', 'variant_id'])->references(['business_id', 'id'])->on('product_variants');
        });
        DB::statement('ALTER TABLE variant_packs ADD CONSTRAINT variant_packs_factor CHECK (factor > 0 AND factor <> 1)');
        DB::statement('ALTER TABLE variant_packs ADD CONSTRAINT variant_packs_use CHECK (sold OR bought)');
        RowLevelSecurity::enableFor('variant_packs');

        foreach (['variant_barcodes', 'variant_prices', 'price_changes'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->uuid('pack_id')->nullable()->comment('Null: the single unit');
                $blueprint->foreign(['business_id', 'variant_id', 'pack_id'])->references(['business_id', 'variant_id', 'id'])->on('variant_packs');
            });
        }

        // One price per variant or pack, level and currency.
        Schema::table('variant_prices', function (Blueprint $table) {
            $table->dropUnique(['variant_id', 'price_level_id', 'currency']);
        });
        DB::statement('CREATE UNIQUE INDEX variant_prices_unique ON variant_prices (variant_id, pack_id, price_level_id, currency) NULLS NOT DISTINCT');

        Schema::create('product_images', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('product_id');
            $table->smallInteger('position');
            $table->string('path')->comment('WebP, at most 800 px');
            $table->string('thumb_path')->comment('WebP, at most 200 px');
            $table->integer('width');
            $table->integer('height');
            $table->integer('bytes');
            $table->uuid('uploaded_by_user_id')->nullable();
            $table->timestampsTz();
            $table->index(['business_id', 'product_id', 'position']);
            $table->foreign(['business_id', 'product_id'])->references(['business_id', 'id'])->on('products');
        });
        RowLevelSecurity::enableFor('product_images');
    }

    public function down(): void
    {
        Schema::dropIfExists('product_images');

        DB::statement('DROP INDEX IF EXISTS variant_prices_unique');

        foreach (['variant_barcodes', 'variant_prices', 'price_changes'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropForeign(['business_id', 'variant_id', 'pack_id']);
                $blueprint->dropColumn('pack_id');
            });
        }

        Schema::table('variant_prices', function (Blueprint $table) {
            $table->unique(['variant_id', 'price_level_id', 'currency']);
        });

        Schema::dropIfExists('variant_packs');

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['tile_colour', 'tile_shape', 'tile_image']);
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropColumn(['unit', 'open_price']);
        });
    }
};

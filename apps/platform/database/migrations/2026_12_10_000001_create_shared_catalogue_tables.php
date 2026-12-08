<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 3e part 3 (ADR 0023): the shared barcode catalogue (MIG-01).
 *
 * - `catalogue_products` is global, like `tax_rates`: one entry per GS1
 *   barcode with identity only (name, brand, size, category name). Never
 *   prices, stock, or which business sells it. Published or rejected.
 * - `catalogue_suggestions` is a tenant table: one row per business and
 *   barcode, from the business's own saves. Forced row-level security; a
 *   second, read-only policy lets operators read every row in the console.
 * - `catalogue_publish_agreed()` counts agreement across businesses inside
 *   the database, as an operator for that one call, and returns only the
 *   published name and the count: a business's request never sees who
 *   else suggested a barcode.
 * - `businesses.shares_barcodes`: an owner may stop suggesting (expand only).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_products', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('barcode', 14)->unique();
            $table->string('name', 128);
            $table->string('brand', 64)->nullable();
            $table->string('size', 32)->nullable();
            $table->string('category_name', 64)->nullable();
            $table->string('status', 16)->comment('published | rejected');
            $table->string('source', 16)->comment('operator | agreement: who created the entry');
            $table->uuid('reviewed_by_user_id')->nullable()->comment('The operator who last published, edited or rejected it');
            $table->timestampTz('reviewed_at')->nullable();
            $table->timestampsTz();
            $table->foreign('reviewed_by_user_id')->references('id')->on('users');
            $table->index(['status', 'name']);
        });
        DB::statement("ALTER TABLE catalogue_products ADD CONSTRAINT catalogue_products_barcode CHECK (barcode ~ '^([0-9]{8}|[0-9]{12,14})$')");
        DB::statement("ALTER TABLE catalogue_products ADD CONSTRAINT catalogue_products_status CHECK (status IN ('published', 'rejected'))");
        DB::statement("ALTER TABLE catalogue_products ADD CONSTRAINT catalogue_products_source CHECK (source IN ('operator', 'agreement'))");

        Schema::create('catalogue_suggestions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->string('barcode', 14);
            $table->string('name', 255)->comment('The product name, then the variant name');
            $table->string('name_key', 255)->comment('The name compared for agreement (SharedName::key)');
            $table->string('category_name', 64)->nullable();
            $table->timestampsTz();
            $table->unique(['business_id', 'barcode']);
            $table->index(['barcode', 'name_key']);
        });
        DB::statement("ALTER TABLE catalogue_suggestions ADD CONSTRAINT catalogue_suggestions_barcode CHECK (barcode ~ '^([0-9]{8}|[0-9]{12,14})$')");
        RowLevelSecurity::enableFor('catalogue_suggestions');

        DB::unprepared(<<<'SQL'
            CREATE POLICY platform_operator_read ON catalogue_suggestions FOR SELECT USING (app_platform_operator());

            CREATE OR REPLACE FUNCTION catalogue_publish_agreed(p_id uuid, p_barcode text, p_needed integer)
                RETURNS TABLE (published_name text, businesses integer)
                LANGUAGE plpgsql
                AS $$
                DECLARE
                    v_operator text := coalesce(current_setting('app.platform_operator', true), '');
                    v_key text;
                    v_count integer;
                    v_name text;
                    v_category text;
                BEGIN
                    IF EXISTS (SELECT 1 FROM catalogue_products p WHERE p.barcode = p_barcode) THEN
                        RETURN;
                    END IF;

                    -- Reads every business's suggestions for this barcode as an
                    -- operator would, then restores the setting: only the name
                    -- and the count leave this function.
                    PERFORM set_config('app.platform_operator', 'on', true);

                    SELECT s.name_key, count(*)::integer INTO v_key, v_count
                    FROM catalogue_suggestions s
                    WHERE s.barcode = p_barcode
                    GROUP BY s.name_key
                    HAVING count(*) >= p_needed
                    ORDER BY count(*) DESC, max(s.updated_at) DESC
                    LIMIT 1;

                    IF v_key IS NULL THEN
                        PERFORM set_config('app.platform_operator', v_operator, true);
                        RETURN;
                    END IF;

                    SELECT s.name INTO v_name
                    FROM catalogue_suggestions s
                    WHERE s.barcode = p_barcode AND s.name_key = v_key
                    ORDER BY s.updated_at DESC, s.id DESC
                    LIMIT 1;

                    SELECT s.category_name INTO v_category
                    FROM catalogue_suggestions s
                    WHERE s.barcode = p_barcode AND s.name_key = v_key AND s.category_name IS NOT NULL
                    GROUP BY s.category_name
                    ORDER BY count(*) DESC, max(s.updated_at) DESC
                    LIMIT 1;

                    PERFORM set_config('app.platform_operator', v_operator, true);

                    RETURN QUERY
                    INSERT INTO catalogue_products (id, barcode, name, category_name, status, source, created_at, updated_at)
                    VALUES (p_id, p_barcode, left(v_name, 128), v_category, 'published', 'agreement', now(), now())
                    ON CONFLICT (barcode) DO NOTHING
                    RETURNING catalogue_products.name::text, v_count;
                END;
                $$;
        SQL);

        Schema::table('businesses', function (Blueprint $table) {
            $table->boolean('shares_barcodes')->default(true)->comment('Suggest GS1 barcodes to the shared catalogue (ADR 0023)');
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn('shares_barcodes');
        });
        DB::unprepared('DROP FUNCTION IF EXISTS catalogue_publish_agreed(uuid, text, integer)');
        Schema::dropIfExists('catalogue_suggestions');
        Schema::dropIfExists('catalogue_products');
    }
};

<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 3e part 2 (ADR 0022): CSV imports of products (MIG-03).
 *
 * `product_imports` is a tenant table: one row per uploaded file, with the
 * checked results (each row's outcome and the bad rows' cells, for the
 * error file). The file itself sits on a private disk until it is imported
 * or the preview expires.
 *
 * An index finds the highest automatic SKU (SKU-00042) without reading every
 * variant: an import may number thousands in one go.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_imports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->string('file_name');
            $table->string('path')->nullable()->comment('The uploaded file; null once imported or expired');
            $table->integer('rows')->default(0);
            $table->string('status', 16)->default('previewed');
            $table->jsonb('results')->nullable()->comment('Counts, each row\'s outcome, the bad rows for the error file');
            $table->uuid('created_by_user_id')->nullable();
            $table->timestampTz('imported_at')->nullable();
            $table->timestampsTz();
            $table->unique(['business_id', 'id']);
            $table->index(['business_id', 'created_at']);
        });
        DB::statement("ALTER TABLE product_imports ADD CONSTRAINT product_imports_status CHECK (status IN ('previewed', 'imported', 'expired'))");
        RowLevelSecurity::enableFor('product_imports');

        DB::statement("CREATE INDEX product_variants_auto_sku ON product_variants (business_id, (substring(sku from 5)::bigint)) WHERE sku ~ '^SKU-[0-9]{1,18}$'");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS product_variants_auto_sku');
        Schema::dropIfExists('product_imports');
    }
};

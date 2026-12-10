<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Till slice 2 (ADR 0025, ADR 0019, CUR-09): a method surcharge is stored as
 * its own sale line, always tax-inclusive (ADR 0009), so a line can override
 * the sale's tax setting; and a tender names the payment method it used,
 * since a custom method has an id rather than a key. Expand only: older
 * apps send neither column.
 *
 * No foreign key on payment_method_id: a completed sale is never refused
 * (ADR 0006), even if it names a method the server does not know.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_lines', function (Blueprint $table) {
            $table->boolean('price_includes_tax')->nullable()
                ->comment('Overrides the sale setting for this line; true for a method surcharge (ADR 0009)');
        });

        Schema::table('sale_tenders', function (Blueprint $table) {
            $table->uuid('payment_method_id')->nullable()
                ->comment('The payment method used (ADR 0019); method holds its key, or custom');
        });
    }

    public function down(): void
    {
        Schema::table('sale_tenders', function (Blueprint $table) {
            $table->dropColumn('payment_method_id');
        });

        Schema::table('sale_lines', function (Blueprint $table) {
            $table->dropColumn('price_includes_tax');
        });
    }
};

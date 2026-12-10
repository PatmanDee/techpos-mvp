<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Till slice 4 (ADR 0025, ADR 0019, PAY-10): an electronic tender keeps the
 * reference the cashier typed: the EcoCash transaction ID, the card slip or
 * approval code, or the transfer reference. Reconciliation (PAY-11, Stage 7)
 * matches statements on it.
 *
 * Expand only: older apps send no reference. A missing one that the method
 * needs flags the sale (reference_missing); it never refuses it (ADR 0006).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_tenders', function (Blueprint $table) {
            $table->string('reference', 64)->nullable()
                ->comment('PAY-10: transaction ID, slip or approval code, or transfer reference');
        });
    }

    public function down(): void
    {
        Schema::table('sale_tenders', function (Blueprint $table) {
            $table->dropColumn('reference');
        });
    }
};

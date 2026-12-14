<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 5 slice 5 (RET-04, ADR 0026 part 9): an exchange is a refund of the
 * returned goods plus a new sale, linked by an exchange credit. The refund
 * pays it out as a payout of kind exchange naming the new sale; the new sale
 * takes it as a tender of kind exchange naming the refund. Neither has a
 * foreign key: either half may reach the server first (ADR 0006).
 *
 * Expand only: both columns are nullable, older apps send neither, and the
 * kinds are strings, so no constraint changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_tenders', function (Blueprint $table) {
            $table->uuid('refund_id')->nullable()->index()
                ->comment('RET-04: for an exchange tender, the refund whose credit pays it');
        });

        Schema::table('refund_payouts', function (Blueprint $table) {
            $table->uuid('exchange_sale_id')->nullable()->index()
                ->comment('RET-04: for an exchange payout, the new sale the credit pays for');
        });
    }

    public function down(): void
    {
        Schema::table('refund_payouts', function (Blueprint $table) {
            $table->dropColumn('exchange_sale_id');
        });

        Schema::table('sale_tenders', function (Blueprint $table) {
            $table->dropColumn('refund_id');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Stage 6 slice 3b (ADR 0033 part 9): the credit book's statement and
 * overdue reminder join the messages a business sends (CRD-04, NOT-01).
 * Expand only: the kinds allowed grow; every logged message still fits.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE business_messages DROP CONSTRAINT business_messages_kind');
        DB::statement("ALTER TABLE business_messages ADD CONSTRAINT business_messages_kind CHECK (kind IN ('receipt', 'wallet_balance', 'account_statement', 'account_reminder'))");
        DB::statement("COMMENT ON COLUMN business_messages.kind IS 'receipt | wallet_balance | account_statement | account_reminder'");
    }

    /**
     * For local and test databases only; never run in production, where a
     * logged statement or reminder would break the narrower check.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE business_messages DROP CONSTRAINT business_messages_kind');
        DB::statement("ALTER TABLE business_messages ADD CONSTRAINT business_messages_kind CHECK (kind IN ('receipt', 'wallet_balance'))");
        DB::statement("COMMENT ON COLUMN business_messages.kind IS 'receipt | wallet_balance'");
    }
};

<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 6 slice 2a (ADR 0032): the store credit wallet (WAL-01 to WAL-05).
 * Expand only.
 *
 * - wallet_entries: the ledger, append-only (ADR 0004). One row per credit
 *   or debit, in its own currency, never converted. Written only by the
 *   server: from sales (change to the wallet, wallet tenders), refunds to
 *   the wallet, voids, and adjustments in the back office. Unique per
 *   source line, so writing one twice changes nothing. `kind` leaves room
 *   for `expiry` (WAL-06, P2).
 * - wallet_balances: the running total per customer and currency, kept by
 *   WalletLedger in the same statement as each entry and rebuilt by
 *   `wallet:rebuild-balances`. Streamed to tills (slice 2b).
 * - refunds.customer_id: whose wallet a refund to the wallet goes to when
 *   the sale had no customer. Null otherwise.
 * - Owner and Manager roles get wallets.adjust.
 * - Every new table has forced row-level security.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wallet_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('customer_id')->comment('The customer who survived any merge');
            $table->char('currency', 3);
            $table->bigInteger('amount_minor')->comment('A credit above zero, a debit below');
            $table->string('kind', 16)->comment('change_credit | refund_credit | tender_debit | void_reversal | adjustment');
            $table->string('source_type', 16)->comment('sale | refund | void | adjustment');
            $table->uuid('source_id')->comment('The sale, refund, void or adjustment');
            $table->uuid('source_line_id')->comment('The tender, change part or payout; the entry itself for an adjustment');
            $table->uuid('store_id')->nullable();
            $table->uuid('device_id')->nullable();
            $table->uuid('membership_id')->nullable()->comment('The cashier, or who adjusted');
            $table->string('note', 255)->nullable()->comment('Why an adjustment was made');
            $table->timestampTz('occurred_at')->comment('Device time from a till');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['business_id', 'source_type', 'source_line_id']);
            $table->index(['business_id', 'customer_id', 'occurred_at']);
            $table->index(['business_id', 'occurred_at']);
            $table->foreign(['business_id', 'customer_id'])->references(['business_id', 'id'])->on('customers');
        });
        DB::statement('ALTER TABLE wallet_entries ADD CONSTRAINT wallet_entries_amount CHECK (amount_minor <> 0)');
        DB::statement("ALTER TABLE wallet_entries ADD CONSTRAINT wallet_entries_kind CHECK (kind IN ('change_credit', 'refund_credit', 'tender_debit', 'void_reversal', 'adjustment'))");
        DB::statement("ALTER TABLE wallet_entries ADD CONSTRAINT wallet_entries_source_type CHECK (source_type IN ('sale', 'refund', 'void', 'adjustment'))");

        Schema::create('wallet_balances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('customer_id');
            $table->char('currency', 3);
            $table->bigInteger('balance_minor')->comment('The sum of the entries; below zero when overdrawn');
            $table->timestampTz('last_entry_at')->comment('Device time of the latest entry');
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(['business_id', 'customer_id', 'currency']);
            $table->foreign(['business_id', 'customer_id'])->references(['business_id', 'id'])->on('customers');
        });

        Schema::table('refunds', function (Blueprint $table) {
            $table->uuid('customer_id')->nullable()->comment('WAL-03: whose wallet, when the sale had no customer');
        });

        RowLevelSecurity::enableFor('wallet_entries');
        RowLevelSecurity::makeAppendOnly('wallet_entries');
        RowLevelSecurity::enableFor('wallet_balances');

        // Each business is written as that business, because row-level
        // security applies here too. Safe to run twice.
        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE
                b record;
            BEGIN
                PERFORM set_config('app.platform_operator', 'on', true);

                FOR b IN SELECT id FROM businesses LOOP
                    PERFORM set_config('app.business_id', b.id::text, true);

                    UPDATE roles
                    SET permissions = permissions || '["wallets.adjust"]'::jsonb
                    WHERE business_id = b.id
                      AND key IN ('owner', 'manager')
                      AND NOT permissions ? 'wallets.adjust';
                END LOOP;

                PERFORM set_config('app.business_id', '', true);
                PERFORM set_config('app.platform_operator', '', true);
            END $$;
        SQL);
    }

    public function down(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropColumn('customer_id');
        });
        Schema::dropIfExists('wallet_balances');
        Schema::dropIfExists('wallet_entries');
    }
};

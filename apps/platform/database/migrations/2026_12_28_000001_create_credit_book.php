<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 6 slice 3a (ADR 0033): the credit book (CRD-01 to CRD-03, CRD-07).
 * Expand only.
 *
 * - customers: credit on or off, the account's one currency, the limit in
 *   it and the days to pay (the spec's credit_limit_minor and terms_days).
 *   The currency stays once set, even when credit is turned off, so the
 *   account keeps its meaning.
 * - account_entries: the ledger, append-only (ADR 0004). Above zero adds to
 *   what the customer owes; below zero takes away. Always in the account
 *   currency; an amount paid or charged in another currency keeps what it
 *   was, its rate and the account currency's rate, converted once
 *   (ADR 0002). Written only by the server, unique per source line. A
 *   charge keeps its due date from the terms in force when it was written.
 * - account_balances: the running total per customer and currency, kept by
 *   AccountLedger and rebuilt by `credit:rebuild-balances`.
 * - account_payments: a payment against an account, in any currency the
 *   business uses, append-only. The back office writes them now; tills
 *   upload them in slice 3c.
 * - sales.credit_approved_by_membership_id: the manager who let a sale on
 *   account go over the limit (CRD-02).
 * - Owner and Manager get credit.manage and credit.override; Owner, Manager
 *   and Cashier get credit.sell.
 * - Every new table has forced row-level security.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->boolean('credit_enabled')->default(false)->comment('CRD-01: may buy on account');
            $table->char('credit_currency', 3)->nullable()->comment('The account currency; kept once set');
            $table->bigInteger('credit_limit_minor')->nullable()->comment('CRD-01: the most they may owe, in the account currency');
            $table->smallInteger('credit_terms_days')->nullable()->comment('CRD-01: days to pay');
        });
        DB::statement('ALTER TABLE customers ADD CONSTRAINT customers_credit_limit CHECK (credit_limit_minor IS NULL OR credit_limit_minor >= 0)');
        DB::statement('ALTER TABLE customers ADD CONSTRAINT customers_credit_terms CHECK (credit_terms_days IS NULL OR credit_terms_days BETWEEN 0 AND 365)');

        Schema::create('account_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('customer_id')->comment('The customer who survived any merge');
            $table->char('currency', 3)->comment('The account currency');
            $table->bigInteger('amount_minor')->comment('Above zero adds to what is owed, below zero takes away');
            $table->char('original_currency', 3)->comment('What was paid or charged, before conversion');
            $table->bigInteger('original_minor');
            $table->decimal('original_rate', 18, 6)->nullable()->comment('Units of the original currency per 1 base unit; null when not converted');
            $table->decimal('account_rate', 18, 6)->nullable()->comment('Units of the account currency per 1 base unit; null when not converted');
            $table->string('kind', 16)->comment('sale_charge | payment | refund_credit | void_reversal | opening_balance | adjustment');
            $table->string('source_type', 16)->comment('sale | refund | void | payment | opening | adjustment');
            $table->uuid('source_id');
            $table->uuid('source_line_id')->comment('The tender or payout; the payment, opening or adjustment itself');
            $table->timestampTz('due_at')->nullable()->comment('A charge: when it is to be paid, from the terms at the time');
            $table->uuid('store_id')->nullable();
            $table->uuid('device_id')->nullable();
            $table->uuid('membership_id')->nullable()->comment('The cashier, or who recorded it');
            $table->uuid('approved_by_membership_id')->nullable()->comment('CRD-02: who let it go over the limit');
            $table->string('note', 255)->nullable()->comment('Why an adjustment was made');
            $table->timestampTz('occurred_at')->comment('Device time from a till; the paper book date for an opening balance');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['business_id', 'source_type', 'source_line_id']);
            $table->index(['business_id', 'customer_id', 'occurred_at']);
            $table->index(['business_id', 'occurred_at']);
            $table->foreign(['business_id', 'customer_id'])->references(['business_id', 'id'])->on('customers');
        });
        DB::statement('ALTER TABLE account_entries ADD CONSTRAINT account_entries_amount CHECK (amount_minor <> 0)');
        DB::statement("ALTER TABLE account_entries ADD CONSTRAINT account_entries_kind CHECK (kind IN ('sale_charge', 'payment', 'refund_credit', 'void_reversal', 'opening_balance', 'adjustment'))");
        DB::statement("ALTER TABLE account_entries ADD CONSTRAINT account_entries_source_type CHECK (source_type IN ('sale', 'refund', 'void', 'payment', 'opening', 'adjustment'))");

        Schema::create('account_balances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('customer_id');
            $table->char('currency', 3);
            $table->bigInteger('balance_minor')->comment('What is owed; below zero when the customer is in credit');
            $table->timestampTz('last_entry_at');
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(['business_id', 'customer_id', 'currency']);
            $table->foreign(['business_id', 'customer_id'])->references(['business_id', 'id'])->on('customers');
        });

        Schema::create('account_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('customer_id')->comment('As recorded; the entry goes to whoever survived a merge');
            $table->uuid('store_id')->nullable();
            $table->uuid('device_id')->nullable();
            $table->uuid('membership_id')->nullable()->comment('Who took the payment');
            $table->uuid('payment_method_id')->nullable();
            $table->string('method', 32)->comment('cash, ecocash, card, bank_transfer, or custom');
            $table->char('currency', 3);
            $table->bigInteger('amount_minor');
            $table->decimal('rate', 18, 6)->comment('Units of the paid currency per 1 base unit');
            $table->char('account_currency', 3);
            $table->bigInteger('account_minor')->comment('What it takes off the account, converted once');
            $table->decimal('account_rate', 18, 6)->comment('Units of the account currency per 1 base unit');
            $table->string('reference', 64)->nullable()->comment('PAY-10: transaction ID or slip');
            $table->timestampTz('occurred_at');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['business_id', 'customer_id', 'occurred_at']);
        });
        DB::statement('ALTER TABLE account_payments ADD CONSTRAINT account_payments_amounts CHECK (amount_minor > 0 AND account_minor > 0)');

        Schema::table('sales', function (Blueprint $table) {
            $table->uuid('credit_approved_by_membership_id')->nullable()->comment('CRD-02: who let a sale on account go over the limit');
        });

        RowLevelSecurity::enableFor('account_entries');
        RowLevelSecurity::makeAppendOnly('account_entries');
        RowLevelSecurity::enableFor('account_balances');
        RowLevelSecurity::enableFor('account_payments');
        RowLevelSecurity::makeAppendOnly('account_payments');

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
                    SET permissions = permissions || '["credit.manage", "credit.override"]'::jsonb
                    WHERE business_id = b.id
                      AND key IN ('owner', 'manager')
                      AND NOT permissions ? 'credit.manage';

                    UPDATE roles
                    SET permissions = permissions || '["credit.sell"]'::jsonb
                    WHERE business_id = b.id
                      AND key IN ('owner', 'manager', 'cashier')
                      AND NOT permissions ? 'credit.sell';
                END LOOP;

                PERFORM set_config('app.business_id', '', true);
                PERFORM set_config('app.platform_operator', '', true);
            END $$;
        SQL);
    }

    public function down(): void
    {
        // Local and test databases only: account_entries and
        // account_payments are ledgers (ADR 0004, ADR 0033 Rollback).
        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn('credit_approved_by_membership_id');
        });
        Schema::dropIfExists('account_payments');
        Schema::dropIfExists('account_balances');
        Schema::dropIfExists('account_entries');
        DB::statement('ALTER TABLE customers DROP CONSTRAINT IF EXISTS customers_credit_limit');
        DB::statement('ALTER TABLE customers DROP CONSTRAINT IF EXISTS customers_credit_terms');
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['credit_enabled', 'credit_currency', 'credit_limit_minor', 'credit_terms_days']);
        });
    }
};

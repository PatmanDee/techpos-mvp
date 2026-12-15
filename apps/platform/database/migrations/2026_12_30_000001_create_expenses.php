<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 6 slice 5 (ADR 0035): expenses and simple profit (EXP-01, EXP-03,
 * SHF-03). Expand only.
 *
 * - expenses: append-only. A correction is a reversing row with the same
 *   rate and date and the amount below zero, then a new expense.
 * - cash_events carry an expense's category and the rate the till used, so
 *   a till expense is one row on the till; the server makes the expense.
 * - The Insights module, in the Shop and Business plans.
 * - Roles: Owner and Manager get expenses.manage.
 * - An index for the stock lost in a period.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expenses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('store_id')->nullable()->comment('Null: the whole business');
            $table->string('category', 24)->comment('EXP-01: App\Domain\Expenses\ExpenseCategory');
            $table->char('currency', 3);
            $table->bigInteger('amount_minor')->comment('Above zero; a reversal is below zero');
            $table->decimal('rate', 18, 6)->comment('Units of the currency per 1 base unit, never worked out again');
            $table->string('method', 32)->comment('cash, or the payment method');
            $table->uuid('payment_method_id')->nullable();
            $table->date('spent_on')->comment('The Harare day it counts on; a reversal keeps its expense\'s day');
            $table->string('note', 255)->nullable()->comment('For a reversal, why');
            $table->string('photo_path', 255)->nullable()->comment('The receipt, on the private disk');
            $table->uuid('membership_id')->nullable()->comment('Who paid it at the till, or recorded it in the office');
            $table->uuid('cash_event_id')->nullable()->comment('SHF-03: the till pay-out it was paid with');
            $table->uuid('reverses_id')->nullable()->comment('The expense this row reverses');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['business_id', 'id']);
            // One expense per pay-out and one reversal per expense, whoever is first.
            $table->unique(['business_id', 'cash_event_id']);
            $table->unique(['business_id', 'reverses_id']);
            $table->index(['business_id', 'spent_on']);
            $table->foreign(['business_id', 'store_id'])->references(['business_id', 'id'])->on('stores');
            $table->foreign(['business_id', 'reverses_id'])->references(['business_id', 'id'])->on('expenses');
        });
        DB::statement('ALTER TABLE expenses ADD CONSTRAINT expenses_amount CHECK ((reverses_id IS NULL AND amount_minor > 0) OR (reverses_id IS NOT NULL AND amount_minor < 0 AND cash_event_id IS NULL))');
        DB::statement('ALTER TABLE expenses ADD CONSTRAINT expenses_rate CHECK (rate > 0)');

        RowLevelSecurity::enableFor('expenses');
        RowLevelSecurity::makeAppendOnly('expenses');

        Schema::table('cash_events', function (Blueprint $table) {
            $table->string('expense_category', 24)->nullable()->comment('SHF-03: for the reason expense, as the till sent it');
            $table->decimal('rate', 18, 6)->nullable()->comment('SHF-03: units of the currency per 1 base unit at the till');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->index(['business_id', 'reason', 'occurred_at']);
        });

        $now = now();
        DB::table('modules')->insert(['key' => 'insights', 'price_minor' => null, 'price_unit' => null, 'currency' => 'USD', 'position' => 5, 'created_at' => $now, 'updated_at' => $now]);
        DB::statement("UPDATE plans SET modules = modules || '[\"insights\"]'::jsonb WHERE key IN ('shop', 'business') AND NOT modules @> '[\"insights\"]'::jsonb");

        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE
                b record;
            BEGIN
                PERFORM set_config('app.platform_operator', 'on', true);

                FOR b IN SELECT id FROM businesses LOOP
                    PERFORM set_config('app.business_id', b.id::text, true);

                    UPDATE roles
                    SET permissions = permissions || '["expenses.manage"]'::jsonb
                    WHERE business_id = b.id
                      AND key IN ('owner', 'manager')
                      AND NOT permissions ? 'expenses.manage';
                END LOOP;

                PERFORM set_config('app.business_id', '', true);
                PERFORM set_config('app.platform_operator', '', true);
            END $$;
        SQL);
    }

    /**
     * Local and test databases only (ADR 0035 rollback): the ledger refuses
     * deletes in production.
     */
    public function down(): void
    {
        DB::statement("UPDATE plans SET modules = modules - 'insights'");
        DB::table('modules')->where('key', 'insights')->delete();

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropIndex(['business_id', 'reason', 'occurred_at']);
        });

        Schema::table('cash_events', function (Blueprint $table) {
            $table->dropColumn(['expense_category', 'rate']);
        });

        Schema::dropIfExists('expenses');
    }
};

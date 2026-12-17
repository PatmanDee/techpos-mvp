<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 7 slice 1 (ADR 0036): checking electronic payments by hand (PAY-10,
 * PAY-11, LPV-06). Expand only.
 *
 * - payment_checks: append-only, every decision on a tender.
 * - payment_check_states: the decision in force. No row means unverified,
 *   so older sales need nothing.
 * - payment_methods.checked: EcoCash and OneMoney at the start.
 * - The Payments module, in the Shop and Business plans.
 * - Roles: Owner, Manager and Accountant get payments.reconcile.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_checks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->string('tender_type', 16)->comment('sale (sale_tenders) or account (account_payments)');
            $table->uuid('tender_id');
            $table->string('result', 16)->comment('App\Domain\Payments\CheckResult');
            $table->string('reason', 255);
            $table->uuid('undoes_id')->nullable()->comment('For undone: the decision it takes back');
            $table->uuid('membership_id')->nullable()->comment('Who decided');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['business_id', 'id']);
            // One undo per decision, whoever is first.
            $table->unique(['business_id', 'undoes_id']);
            $table->index(['business_id', 'tender_id']);
            $table->foreign(['business_id', 'undoes_id'])->references(['business_id', 'id'])->on('payment_checks');
        });

        Schema::create('payment_check_states', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->string('tender_type', 16);
            $table->uuid('tender_id');
            $table->string('result', 16);
            $table->uuid('check_id')->comment('The payment_checks row in force');
            $table->timestampsTz();
            // Two people deciding at once: the first row wins.
            $table->unique(['business_id', 'tender_type', 'tender_id']);
        });

        RowLevelSecurity::enableFor('payment_checks');
        RowLevelSecurity::makeAppendOnly('payment_checks');
        RowLevelSecurity::enableFor('payment_check_states');

        Schema::table('payment_methods', function (Blueprint $table) {
            $table->boolean('checked')->default(false)->comment('ADR 0036: its payments are checked against the provider');
        });

        $now = now();
        DB::table('modules')->insert(['key' => 'payments', 'price_minor' => null, 'price_unit' => null, 'currency' => 'USD', 'position' => 6, 'created_at' => $now, 'updated_at' => $now]);
        DB::statement("UPDATE plans SET modules = modules || '[\"payments\"]'::jsonb WHERE key IN ('shop', 'business') AND NOT modules @> '[\"payments\"]'::jsonb");

        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE
                b record;
            BEGIN
                PERFORM set_config('app.platform_operator', 'on', true);

                FOR b IN SELECT id FROM businesses LOOP
                    PERFORM set_config('app.business_id', b.id::text, true);

                    UPDATE roles
                    SET permissions = permissions || '["payments.reconcile"]'::jsonb
                    WHERE business_id = b.id
                      AND key IN ('owner', 'manager', 'accountant')
                      AND NOT permissions ? 'payments.reconcile';

                    UPDATE payment_methods
                    SET checked = true
                    WHERE business_id = b.id
                      AND key IN ('ecocash', 'onemoney');
                END LOOP;

                PERFORM set_config('app.business_id', '', true);
                PERFORM set_config('app.platform_operator', '', true);
            END $$;
        SQL);
    }

    /**
     * Local and test databases only (ADR 0036 rollback): in production the
     * flag is turned off and the records stay.
     */
    public function down(): void
    {
        DB::statement("UPDATE plans SET modules = modules - 'payments'");
        DB::table('modules')->where('key', 'payments')->delete();

        Schema::table('payment_methods', function (Blueprint $table) {
            $table->dropColumn('checked');
        });

        Schema::dropIfExists('payment_check_states');
        Schema::dropIfExists('payment_checks');
    }
};

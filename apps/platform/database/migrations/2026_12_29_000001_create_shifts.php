<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 6 slice 4a (ADR 0034): shifts and cash-up (SHF-01, SHF-02, SHF-04
 * to SHF-07, SHF-10). Expand only.
 *
 * - shifts: a till's drawer from opening to closing. Written once by the
 *   till; closing is a count of kind close (or office_close from the back
 *   office), so nothing is ever changed (ADR 0004).
 * - shift_counts and shift_count_lines: the opening float, mid-shift and
 *   closing counts, by note or coin per currency. The till's expected cash,
 *   when it showed it, is kept with a close for comparison.
 * - cash_events: pay-ins, pay-outs and drops with a reason, and opening the
 *   drawer without a sale. The server writes their cash movements.
 * - shift_results: per currency what the server worked out when the close
 *   arrived: float, expected, counted, variance and the threshold check.
 * - shift_flags: what was wrong, never refused (ADR 0006).
 * - sales, refunds, sale_voids and account_payments carry the shift.
 * - business_currencies: the notes and coins counted, and the variance
 *   threshold. Null means the defaults in App\Domain\Shifts\CashDefaults.
 * - Roles: Owner, Manager and Cashier get shifts.run; Owner and Manager
 *   cash.pay_in_out; Owner shifts.see_expected.
 *
 * No foreign key from a count, event or flag to its shift: a till's rows
 * may arrive in another upload, and are flagged, not refused.
 */
return new class extends Migration
{
    private const array TABLES = ['shifts', 'shift_counts', 'shift_count_lines', 'cash_events', 'shift_results', 'shift_flags'];

    public function up(): void
    {
        Schema::create('shifts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('store_id');
            $table->uuid('device_id');
            $table->uuid('opened_by_membership_id')->nullable();
            $table->timestampTz('device_created_at')->comment('When the till opened it');
            $table->timestampTz('server_received_at')->useCurrent();
            $table->unique(['business_id', 'id']);
            $table->index(['business_id', 'device_id', 'device_created_at']);
            $table->index(['business_id', 'device_created_at']);
            $table->foreign(['business_id', 'store_id'])->references(['business_id', 'id'])->on('stores');
            $table->foreign(['business_id', 'device_id'])->references(['business_id', 'id'])->on('devices');
        });

        Schema::create('shift_counts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('shift_id');
            $table->string('kind', 16)->comment('open | mid | close | office_close');
            $table->uuid('store_id')->nullable();
            $table->uuid('device_id')->nullable()->comment('Null when closed from the back office');
            $table->uuid('membership_id')->nullable()->comment('Who counted, or closed it from the office');
            $table->uuid('approved_by_membership_id')->nullable()->comment('SHF-07: who approved a variance over the threshold');
            $table->string('reason', 255)->nullable()->comment('SHF-07: why the cash was short or over');
            $table->jsonb('expected')->nullable()->comment('The expected cash the till showed, minor units by currency');
            $table->timestampTz('device_created_at');
            $table->timestampTz('server_received_at')->useCurrent();
            $table->index(['business_id', 'shift_id']);
        });
        DB::statement("ALTER TABLE shift_counts ADD CONSTRAINT shift_counts_kind CHECK (kind IN ('open', 'mid', 'close', 'office_close'))");

        Schema::create('shift_count_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('count_id');
            $table->smallInteger('position');
            $table->char('currency', 3);
            $table->bigInteger('denomination_minor')->comment('The note or coin; for a loose amount, the amount');
            $table->integer('quantity');
            $table->boolean('loose')->default(false)->comment('An amount not counted by note or coin');
            $table->index(['business_id', 'count_id']);
            $table->foreign('count_id')->references('id')->on('shift_counts');
        });
        DB::statement('ALTER TABLE shift_count_lines ADD CONSTRAINT shift_count_lines_counts CHECK (denomination_minor > 0 AND quantity >= 0)');

        Schema::create('cash_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('store_id');
            $table->uuid('device_id');
            $table->uuid('shift_id')->nullable();
            $table->string('kind', 16)->comment('pay_in | pay_out | drop | no_sale');
            $table->char('currency', 3)->nullable();
            $table->bigInteger('amount_minor')->nullable()->comment('Always above zero; the kind gives the direction');
            $table->string('reason', 24)->nullable();
            $table->string('note', 255)->nullable();
            $table->uuid('membership_id')->nullable();
            $table->uuid('approved_by_membership_id')->nullable();
            $table->timestampTz('device_created_at');
            $table->timestampTz('server_received_at')->useCurrent();
            $table->index(['business_id', 'shift_id']);
            $table->foreign(['business_id', 'store_id'])->references(['business_id', 'id'])->on('stores');
            $table->foreign(['business_id', 'device_id'])->references(['business_id', 'id'])->on('devices');
        });
        DB::statement("ALTER TABLE cash_events ADD CONSTRAINT cash_events_kind CHECK (kind IN ('pay_in', 'pay_out', 'drop', 'no_sale'))");
        DB::statement("ALTER TABLE cash_events ADD CONSTRAINT cash_events_amount CHECK ((kind = 'no_sale' AND amount_minor IS NULL AND currency IS NULL) OR (kind <> 'no_sale' AND amount_minor > 0 AND currency IS NOT NULL))");

        Schema::create('shift_results', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('shift_id');
            $table->uuid('count_id');
            $table->char('currency', 3);
            $table->bigInteger('float_minor');
            $table->bigInteger('expected_minor');
            $table->bigInteger('counted_minor');
            $table->bigInteger('variance_minor')->comment('Counted less expected: short below zero');
            $table->bigInteger('threshold_minor');
            $table->boolean('over_threshold');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['business_id', 'shift_id', 'currency']);
        });

        Schema::create('shift_flags', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('shift_id')->nullable();
            $table->string('source_type', 16)->comment('shift | shift_count | cash_event | account_payment');
            $table->uuid('source_id');
            $table->string('reason', 32);
            $table->jsonb('details')->default('{}');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['business_id', 'source_type', 'source_id', 'reason']);
            $table->index(['business_id', 'shift_id']);
        });

        foreach (['sales', 'refunds', 'sale_voids', 'account_payments'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->uuid('shift_id')->nullable()->comment('ADR 0034: the till shift it happened in');
                $table->index(['business_id', 'shift_id']);
            });
        }

        Schema::table('business_currencies', function (Blueprint $table) {
            $table->jsonb('cash_denominations')->nullable()->comment('SHF-05: notes and coins counted, minor units; null for the defaults');
            $table->bigInteger('variance_threshold_minor')->nullable()->comment('SHF-07: the most a count may be short or over without approval; null for the default');
        });

        foreach (self::TABLES as $name) {
            RowLevelSecurity::enableFor($name);
            RowLevelSecurity::makeAppendOnly($name);
        }

        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE
                b record;
            BEGIN
                PERFORM set_config('app.platform_operator', 'on', true);

                FOR b IN SELECT id FROM businesses LOOP
                    PERFORM set_config('app.business_id', b.id::text, true);

                    UPDATE roles
                    SET permissions = permissions || '["shifts.run"]'::jsonb
                    WHERE business_id = b.id
                      AND key IN ('owner', 'manager', 'cashier')
                      AND NOT permissions ? 'shifts.run';

                    UPDATE roles
                    SET permissions = permissions || '["cash.pay_in_out"]'::jsonb
                    WHERE business_id = b.id
                      AND key IN ('owner', 'manager')
                      AND NOT permissions ? 'cash.pay_in_out';

                    UPDATE roles
                    SET permissions = permissions || '["shifts.see_expected"]'::jsonb
                    WHERE business_id = b.id
                      AND key = 'owner'
                      AND NOT permissions ? 'shifts.see_expected';
                END LOOP;

                PERFORM set_config('app.business_id', '', true);
                PERFORM set_config('app.platform_operator', '', true);
            END $$;
        SQL);
    }

    /**
     * Local and test databases only (ADR 0034 rollback): the ledgers refuse
     * deletes in production.
     */
    public function down(): void
    {
        Schema::table('business_currencies', function (Blueprint $table) {
            $table->dropColumn(['cash_denominations', 'variance_threshold_minor']);
        });

        foreach (['sales', 'refunds', 'sale_voids', 'account_payments'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->dropIndex("{$name}_business_id_shift_id_index");
                $table->dropColumn('shift_id');
            });
        }

        foreach (array_reverse(self::TABLES) as $name) {
            Schema::dropIfExists($name);
        }
    }
};

<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The operator console (ADR 0015): ZimOrbit staff, first passwords for
 * clients added after a demo, the operators' own audit log, and a read-only
 * view of every business for operators. Expand only: new columns are
 * nullable or defaulted, and the phone becomes optional for staff who only
 * use a PIN.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_platform_operator')->default(false)->comment('ZimOrbit staff; set only from the command line');
            $table->boolean('must_change_password')->default(false)->comment('Signed in with a first password given by an operator');
            $table->timestampTz('first_password_expires_at')->nullable();
            $table->string('phone', 16)->nullable()->change();
        });

        // Global, not tenant data: operators act across businesses.
        Schema::create('platform_audit_log', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('operator_user_id')->nullable()->comment('Null when run from the command line');
            $table->string('action', 64);
            $table->uuid('business_id')->nullable();
            $table->uuid('subject_user_id')->nullable();
            $table->jsonb('after')->nullable();
            $table->jsonb('context')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['business_id', 'created_at']);
        });

        RowLevelSecurity::makeAppendOnly('platform_audit_log');

        // Operators may read every business, never write one: writes still go
        // through the current business (ADR 0003). Set only by the operator
        // middleware, and cleared with the rest of the tenant context.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION app_platform_operator() RETURNS boolean
                LANGUAGE sql STABLE
                AS $$ SELECT current_setting('app.platform_operator', true) = 'on' $$;

            CREATE POLICY platform_operator_read ON businesses FOR SELECT USING (app_platform_operator());
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP POLICY IF EXISTS platform_operator_read ON businesses;
            DROP FUNCTION IF EXISTS app_platform_operator();
        SQL);

        Schema::dropIfExists('platform_audit_log');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['is_platform_operator', 'must_change_password', 'first_password_expires_at']);
        });
    }
};

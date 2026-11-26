<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * PostgreSQL row-level security for tenant tables (ADR 0003, second guard).
 *
 * The current business and user come from session settings that
 * App\Domain\Tenancy\TenantContext sets per request or job. Without them the
 * policies match nothing: missing context fails closed. FORCE makes the
 * policies apply to the table owner too, which the application connects as.
 */
final class RowLevelSecurity
{
    /**
     * Creates the helper functions and the trigger that blocks updates and
     * deletes on append-only tables (ADR 0004). Run once, first.
     */
    public static function installFunctions(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION app_current_business() RETURNS uuid
                LANGUAGE sql STABLE
                AS $$ SELECT NULLIF(current_setting('app.business_id', true), '')::uuid $$;

            CREATE OR REPLACE FUNCTION app_current_user() RETURNS uuid
                LANGUAGE sql STABLE
                AS $$ SELECT NULLIF(current_setting('app.user_id', true), '')::uuid $$;

            CREATE OR REPLACE FUNCTION app_prevent_mutation() RETURNS trigger
                LANGUAGE plpgsql
                AS $$
                BEGIN
                    RAISE EXCEPTION 'Table % is append-only: % is not allowed. Write a reversing row instead.', TG_TABLE_NAME, TG_OP
                        USING ERRCODE = 'restrict_violation';
                END;
                $$;
        SQL);
    }

    public static function dropFunctions(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS app_prevent_mutation();
            DROP FUNCTION IF EXISTS app_current_user();
            DROP FUNCTION IF EXISTS app_current_business();
        SQL);
    }

    /**
     * Standard tenant isolation: rows are visible and writable only for the
     * current business.
     */
    public static function enableFor(string $table): void
    {
        self::enable($table, 'business_id = app_current_business()', 'business_id = app_current_business()');
    }

    /**
     * Isolation with a custom visibility rule (e.g. a user may see their own
     * memberships in every business). Writes are always limited to the
     * current business.
     */
    public static function enable(string $table, string $using, string $withCheck): void
    {
        self::assertIdentifier($table);

        DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
        DB::statement("CREATE POLICY tenant_isolation ON {$table} USING ({$using}) WITH CHECK ({$withCheck})");
    }

    /**
     * Blocks UPDATE and DELETE (ADR 0004); TRUNCATE is blocked as well.
     */
    public static function makeAppendOnly(string $table): void
    {
        self::assertIdentifier($table);

        DB::statement("CREATE TRIGGER {$table}_append_only BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION app_prevent_mutation()");
        DB::statement("CREATE TRIGGER {$table}_no_truncate BEFORE TRUNCATE ON {$table} FOR EACH STATEMENT EXECUTE FUNCTION app_prevent_mutation()");
    }

    private static function assertIdentifier(string $table): void
    {
        if (preg_match('/^[a-z_][a-z0-9_]*$/D', $table) !== 1) {
            throw new InvalidArgumentException("Invalid table name [{$table}].");
        }
    }
}

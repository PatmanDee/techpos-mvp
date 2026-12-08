<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LPV-03, ADR 0024: the Activity page.
 *
 * - The Owner role of every existing business gets `activity.view`; new
 *   businesses get it from SystemRole. Managers do not: the owner gives it
 *   through a role of their own.
 * - The audit log gets an index for "what did this person do", newest
 *   first (expand only).
 *
 * Safe to run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE INDEX IF NOT EXISTS audit_log_business_actor_created ON audit_log (business_id, actor_user_id, created_at)');

        // Each business is written as that business, because row-level
        // security applies here too.
        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE
                b record;
            BEGIN
                PERFORM set_config('app.platform_operator', 'on', true);

                FOR b IN SELECT id FROM businesses LOOP
                    PERFORM set_config('app.business_id', b.id::text, true);

                    UPDATE roles
                    SET permissions = permissions || '["activity.view"]'::jsonb
                    WHERE business_id = b.id
                      AND key = 'owner'
                      AND NOT permissions ? 'activity.view';
                END LOOP;

                PERFORM set_config('app.business_id', '', true);
                PERFORM set_config('app.platform_operator', '', true);
            END $$;
        SQL);
    }

    public function down(): void
    {
        // Expand only (CLAUDE.md): the permission and the index stay.
    }
};

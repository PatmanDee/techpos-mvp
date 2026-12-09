<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR 0025: the till's unlock screen shows each person's initials, but the
 * users table (phone numbers, password hashes) never goes to a device
 * (ADR 0012). A membership carries the name the till shows instead, copied
 * from the person's name when they join the business. Expand only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->string('display_name')->nullable()->comment('Shown on the till (ADR 0025); copied from users.name');
        });

        // Each business in turn: memberships have forced row-level security.
        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE
                b record;
            BEGIN
                PERFORM set_config('app.platform_operator', 'on', true);

                FOR b IN SELECT id FROM businesses LOOP
                    PERFORM set_config('app.business_id', b.id::text, true);

                    UPDATE memberships m SET display_name = u.name
                    FROM users u
                    WHERE u.id = m.user_id AND m.business_id = b.id AND m.display_name IS NULL;
                END LOOP;

                PERFORM set_config('app.business_id', '', true);
                PERFORM set_config('app.platform_operator', '', true);
            END $$;
        SQL);
    }

    public function down(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->dropColumn('display_name');
        });
    }
};

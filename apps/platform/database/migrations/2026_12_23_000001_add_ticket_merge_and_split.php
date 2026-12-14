<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 5 slice 6b (ADR 0030 part 6b): merging and splitting open tickets,
 * TKT-02. Expand only:
 *
 * - open_ticket_versions.related_ticket_id: for a "merged" version, the
 *   ticket the lines went into; for a "split" version, the ticket they came
 *   from. Nullable, and no foreign key: RecordTicket checks it, and older
 *   tills never send it.
 * - The kind check also takes merged and split, and the status check
 *   merged. Both only widen what is allowed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('open_ticket_versions', function (Blueprint $table) {
            $table->uuid('related_ticket_id')->nullable()->index()
                ->comment('TKT-02: merged, the ticket it went into; split, the ticket it came from');
        });

        DB::statement('ALTER TABLE open_ticket_versions DROP CONSTRAINT open_ticket_versions_kind');
        DB::statement("ALTER TABLE open_ticket_versions ADD CONSTRAINT open_ticket_versions_kind CHECK (kind IN ('save', 'open', 'paid', 'deleted', 'merged', 'split'))");
        DB::statement("COMMENT ON COLUMN open_ticket_versions.kind IS 'save | open | paid | deleted | merged | split'");
        DB::statement("COMMENT ON COLUMN open_ticket_versions.flag IS 'Set on insert, never after: ticket_closed | ticket_two_tills | ticket_approval_missing | ticket_merge_stale'");

        DB::statement('ALTER TABLE open_tickets DROP CONSTRAINT open_tickets_status');
        DB::statement("ALTER TABLE open_tickets ADD CONSTRAINT open_tickets_status CHECK (status IN ('open', 'paid', 'deleted', 'merged'))");
        DB::statement("COMMENT ON COLUMN open_tickets.status IS 'open | paid | deleted | merged: set by the server from the versions'");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE open_tickets DROP CONSTRAINT open_tickets_status');
        DB::statement("ALTER TABLE open_tickets ADD CONSTRAINT open_tickets_status CHECK (status IN ('open', 'paid', 'deleted'))");
        DB::statement('ALTER TABLE open_ticket_versions DROP CONSTRAINT open_ticket_versions_kind');
        DB::statement("ALTER TABLE open_ticket_versions ADD CONSTRAINT open_ticket_versions_kind CHECK (kind IN ('save', 'open', 'paid', 'deleted'))");

        Schema::table('open_ticket_versions', function (Blueprint $table) {
            $table->dropColumn('related_ticket_id');
        });
    }
};

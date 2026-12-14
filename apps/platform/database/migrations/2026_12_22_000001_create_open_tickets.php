<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 5 slice 6a (ADR 0030): open tickets, TKT-01 to TKT-03. Expand only.
 *
 * - open_tickets is written once by the till that saved the ticket (its own
 *   UUIDv7 id and per-till number). Only the server changes it after that:
 *   the status (open, paid, deleted) and when it closed, worked out from the
 *   versions, and archived_at, which takes a ticket closed more than seven
 *   days ago off the tills.
 * - open_ticket_versions is append-only: one row each time a till saves the
 *   cart (with the whole cart as the till keeps it), opens the ticket, pays
 *   it (naming the sale) or deletes it (with the reason and any approver).
 *   The flag is set on insert, never after.
 * - Both have forced row-level security.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('open_tickets', function (Blueprint $table) {
            $table->uuid('id')->primary()->comment('UUIDv7 made by the till that saved it');
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('store_id');
            $table->uuid('device_id')->nullable()->comment('The till that saved it first');
            $table->integer('number')->comment('TKT-01: one sequence per till, so numbers never clash offline');
            $table->uuid('created_by_membership_id')->nullable();
            $table->timestampTz('device_created_at');
            $table->string('status', 8)->default('open')->comment('open | paid | deleted: set by the server from the versions');
            $table->timestampTz('closed_at')->nullable()->comment('Device time of the version that paid or deleted it');
            $table->timestampTz('archived_at')->nullable()->comment('Off the tills: closed more than seven days ago');
            $table->timestampsTz();
            $table->unique(['business_id', 'id']);
            $table->index(['business_id', 'store_id', 'archived_at']);
            $table->foreign(['business_id', 'store_id'])->references(['business_id', 'id'])->on('stores');
        });
        DB::statement("ALTER TABLE open_tickets ADD CONSTRAINT open_tickets_status CHECK (status IN ('open', 'paid', 'deleted'))");

        Schema::create('open_ticket_versions', function (Blueprint $table) {
            $table->uuid('id')->primary()->comment('UUIDv7 made by the till: sending it again saves nothing');
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('ticket_id');
            $table->string('kind', 8)->comment('save | open | paid | deleted');
            $table->uuid('based_on_id')->nullable()->comment('The version the till loaded before this save');
            $table->uuid('device_id')->nullable();
            $table->string('device_name', 100)->nullable()->comment("The till's name when it arrived, for \"Open on Till 2\"");
            $table->uuid('membership_id')->nullable()->comment('Who saved, opened, paid or deleted it');
            $table->uuid('approved_by_membership_id')->nullable()->comment('A manager who approved a deletion');
            $table->string('name', 60)->nullable()->comment('TKT-01: "Table 4"; null for the number alone');
            $table->char('currency', 3)->nullable();
            $table->jsonb('cart')->nullable()->comment('A save: the lines, cart discount and price level as the till keeps them; money in minor units');
            $table->bigInteger('total_minor')->nullable()->comment('A save: the total the till showed, for lists and the audit log');
            $table->uuid('sale_id')->nullable()->comment('Paid: the sale that paid it');
            $table->string('reason', 255)->nullable()->comment('Deleted: why');
            $table->string('flag', 32)->nullable()->comment('Set on insert, never after: ticket_closed | ticket_two_tills | ticket_approval_missing');
            $table->timestampTz('occurred_at')->comment('Device time');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['business_id', 'ticket_id', 'occurred_at']);
            $table->foreign(['business_id', 'ticket_id'])->references(['business_id', 'id'])->on('open_tickets');
        });
        DB::statement("ALTER TABLE open_ticket_versions ADD CONSTRAINT open_ticket_versions_kind CHECK (kind IN ('save', 'open', 'paid', 'deleted'))");

        foreach (['open_tickets', 'open_ticket_versions'] as $name) {
            RowLevelSecurity::enableFor($name);
        }

        RowLevelSecurity::makeAppendOnly('open_ticket_versions');
    }

    public function down(): void
    {
        Schema::dropIfExists('open_ticket_versions');
        Schema::dropIfExists('open_tickets');
    }
};

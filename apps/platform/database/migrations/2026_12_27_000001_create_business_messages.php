<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 6 slice 2c (ADR 0032 part 9): the business message log (NOT-01,
 * NOT-05). One row per message to a customer, from the back office or a
 * till, so usage can be counted per business. No phone number and no
 * text: the customer row holds the number, and the words are not kept.
 * Append-only (ADR 0004); a later delivery report from a provider is a new
 * row of its own, not a change. No foreign key on customer_id: a till's
 * message may arrive before the customer it names. Expand only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('customer_id')->nullable();
            $table->string('kind', 24)->comment('receipt | wallet_balance');
            $table->string('channel', 16)->comment('wa_link | whatsapp | sms');
            $table->string('status', 16)->default('handed_over')->comment('handed_over | sent | failed');
            $table->uuid('sale_id')->nullable()->comment('The sale a receipt is for');
            $table->uuid('store_id')->nullable();
            $table->uuid('device_id')->nullable();
            $table->uuid('membership_id')->nullable()->comment('Who sent it');
            $table->timestampTz('occurred_at')->comment('Device time from a till');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['business_id', 'occurred_at']);
            $table->index(['business_id', 'customer_id']);
        });
        DB::statement("ALTER TABLE business_messages ADD CONSTRAINT business_messages_kind CHECK (kind IN ('receipt', 'wallet_balance'))");
        DB::statement("ALTER TABLE business_messages ADD CONSTRAINT business_messages_channel CHECK (channel IN ('wa_link', 'whatsapp', 'sms'))");
        DB::statement("ALTER TABLE business_messages ADD CONSTRAINT business_messages_status CHECK (status IN ('handed_over', 'sent', 'failed'))");

        RowLevelSecurity::enableFor('business_messages');
        RowLevelSecurity::makeAppendOnly('business_messages');
    }

    public function down(): void
    {
        Schema::dropIfExists('business_messages');
    }
};

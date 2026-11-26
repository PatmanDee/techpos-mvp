<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registered POS devices (DEV-01 to DEV-03, ADR 0005, ADR 0010) and
 * one-time codes sent by WhatsApp or SMS.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('devices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('store_id');
            $table->uuid('counter_id')->nullable();
            $table->string('code', 8)->comment('Unique per business, e.g. POS2; receipt prefix is store code + device code');
            $table->string('name');
            $table->string('platform', 16);
            $table->string('app_version', 16);
            $table->string('status', 16)->default('active');
            $table->uuid('registered_by_user_id');
            $table->timestampTz('last_sync_at')->nullable();
            $table->timestampsTz();
            $table->timestampTz('deactivated_at')->nullable();
            $table->uuid('deactivated_by_user_id')->nullable();
            $table->unique(['business_id', 'code']);
            $table->unique(['business_id', 'id']);
            $table->foreign(['business_id', 'store_id'])->references(['business_id', 'id'])->on('stores');
            $table->foreign(['business_id', 'counter_id'])->references(['business_id', 'id'])->on('counters');
        });

        RowLevelSecurity::enableFor('devices');

        // Global (not tenant data): codes are tied to a phone number, before
        // any business is known.
        Schema::create('one_time_codes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('phone', 16);
            $table->string('purpose', 32);
            $table->string('code_hash');
            $table->smallInteger('attempts')->default(0);
            $table->timestampTz('expires_at');
            $table->timestampTz('consumed_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['phone', 'purpose', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('one_time_codes');
        Schema::dropIfExists('devices');
    }
};

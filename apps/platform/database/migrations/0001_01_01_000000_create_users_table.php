<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * People are global and identified by phone number (ADR 0003, ADR 0005).
     * Access to a business is a membership, not a column on the user.
     */
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('phone', 16)->unique()->comment('E.164, e.g. +263772123456');
            $table->timestampTz('phone_verified_at')->nullable();
            $table->string('email')->nullable()->unique()->comment('Optional; stored lowercase');
            $table->string('password')->nullable()->comment('Null for staff who only use a PIN on registered devices');
            $table->rememberToken();
            $table->timestampsTz();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignUuid('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('users');
    }
};

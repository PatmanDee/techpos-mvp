<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenancy foundations (ADR 0003, ADR 0004, ADR 0005, ADR 0010).
 * Every tenant table carries business_id and forced row-level security.
 */
return new class extends Migration
{
    public function up(): void
    {
        RowLevelSecurity::installFunctions();

        Schema::create('businesses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('trading_name')->nullable();
            $table->text('address')->nullable();
            $table->string('business_type', 32);
            $table->boolean('vat_registered')->default(false);
            $table->string('tin', 32)->nullable();
            $table->string('vat_number', 32)->nullable();
            $table->char('base_currency', 3)->default('USD');
            $table->string('pricing_mode', 16)->default('fixed')->comment('fixed | derived (CUR-04)');
            $table->boolean('prices_include_tax')->default(true);
            $table->string('change_rounding', 16)->default('up')->comment('up | down | nearest (ADR 0009)');
            $table->string('plan', 32)->default('free');
            $table->timestampsTz();
            $table->timestampTz('archived_at')->nullable();
        });

        Schema::create('business_currencies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->char('currency', 3);
            $table->boolean('is_transaction_currency')->default(false)->comment('A sale may be priced in it');
            $table->bigInteger('smallest_cash_minor')->nullable()->comment('Null: no cash handled in this currency');
            $table->smallInteger('position')->default(0);
            $table->timestampsTz();
            $table->timestampTz('archived_at')->nullable();
            $table->unique(['business_id', 'currency']);
        });

        Schema::create('stores', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->string('name');
            $table->string('code', 8)->comment('Receipt prefix part, e.g. HRE1');
            $table->text('address')->nullable();
            $table->timestampsTz();
            $table->timestampTz('archived_at')->nullable();
            $table->unique(['business_id', 'code']);
            $table->unique(['business_id', 'id']);
        });

        Schema::create('counters', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('store_id');
            $table->string('name');
            $table->timestampsTz();
            $table->timestampTz('archived_at')->nullable();
            // A counter's store must belong to the same business.
            $table->foreign(['business_id', 'store_id'])->references(['business_id', 'id'])->on('stores');
            $table->unique(['business_id', 'id']);
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->string('key', 32)->nullable()->comment('System role key; null for custom roles');
            $table->string('name');
            $table->jsonb('permissions');
            $table->jsonb('limits');
            $table->timestampsTz();
            $table->timestampTz('archived_at')->nullable();
            $table->unique(['business_id', 'name']);
            $table->unique(['business_id', 'key']);
            $table->unique(['business_id', 'id']);
        });

        Schema::create('memberships', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->foreignUuid('user_id')->constrained();
            $table->uuid('role_id');
            $table->string('pin_lookup', 64)->nullable()->comment('Keyed HMAC of the PIN, for uniqueness; never leaves the server');
            $table->string('pin_hash')->nullable()->comment('Salted slow hash, synced to registered devices');
            $table->timestampTz('pin_set_at')->nullable();
            $table->timestampsTz();
            $table->timestampTz('deactivated_at')->nullable();
            $table->unique(['business_id', 'user_id']);
            $table->unique(['business_id', 'pin_lookup']);
            $table->unique(['business_id', 'id']);
            $table->foreign(['business_id', 'role_id'])->references(['business_id', 'id'])->on('roles');
        });

        Schema::create('membership_stores', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('membership_id');
            $table->uuid('store_id');
            $table->timestampsTz();
            $table->unique(['membership_id', 'store_id']);
            $table->foreign(['business_id', 'membership_id'])->references(['business_id', 'id'])->on('memberships');
            $table->foreign(['business_id', 'store_id'])->references(['business_id', 'id'])->on('stores');
        });

        Schema::create('audit_log', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('actor_user_id')->nullable();
            $table->uuid('device_id')->nullable();
            $table->string('action', 64);
            $table->string('subject_type', 64)->nullable();
            $table->uuid('subject_id')->nullable();
            $table->jsonb('before')->nullable();
            $table->jsonb('after')->nullable();
            $table->jsonb('context')->nullable()->comment('request_id, ip, app version');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['business_id', 'created_at']);
            $table->index(['business_id', 'subject_type', 'subject_id']);
        });

        // Businesses: visible as the current business, or to a member of it.
        RowLevelSecurity::enable(
            'businesses',
            using: 'id = app_current_business() OR id IN (SELECT business_id FROM memberships WHERE user_id = app_current_user())',
            withCheck: 'id = app_current_business()',
        );

        // Memberships: a person may list their own memberships in every business.
        RowLevelSecurity::enable(
            'memberships',
            using: 'business_id = app_current_business() OR user_id = app_current_user()',
            withCheck: 'business_id = app_current_business()',
        );

        foreach (['business_currencies', 'stores', 'counters', 'roles', 'membership_stores', 'audit_log'] as $table) {
            RowLevelSecurity::enableFor($table);
        }

        RowLevelSecurity::makeAppendOnly('audit_log');
    }

    public function down(): void
    {
        foreach (['audit_log', 'membership_stores', 'memberships', 'roles', 'counters', 'stores', 'business_currencies', 'businesses'] as $table) {
            Schema::dropIfExists($table);
        }

        RowLevelSecurity::dropFunctions();
    }
};

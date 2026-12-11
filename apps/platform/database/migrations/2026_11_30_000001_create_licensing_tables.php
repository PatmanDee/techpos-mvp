<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Plans, modules and licences (ADR 0016).
 *
 * - `modules` and `plans` are global: they describe what ZimOrbit sells and
 *   belong to no business. Prices are USD minor units (ADR 0002).
 * - `business_licences` is a tenant table with forced row-level security,
 *   and append-only: every change is a new version.
 *
 * Expand only. `businesses.plan` (a string from Stage 2) is no longer read;
 * it is dropped in a later release.
 */
return new class extends Migration
{
    /**
     * @var list<array{key: string, price_minor: int|null, price_unit: string|null}>
     */
    private const array MODULES = [
        ['key' => 'core', 'price_minor' => null, 'price_unit' => null],
        ['key' => 'selling', 'price_minor' => null, 'price_unit' => null],
        ['key' => 'inventory', 'price_minor' => null, 'price_unit' => null],
        ['key' => 'fiscal', 'price_minor' => 1000, 'price_unit' => 'device'],
        ['key' => 'messaging', 'price_minor' => 0, 'price_unit' => 'business'],
    ];

    /**
     * Indicative prices from spec section 18, per shop per month.
     *
     * @var list<array{key: string, name: string, price_minor: int, modules: list<string>, max_shops: int|null, max_devices: int|null, max_staff: int|null}>
     */
    private const array PLANS = [
        ['key' => 'free', 'name' => 'Free', 'price_minor' => 0, 'modules' => ['core', 'selling', 'inventory'], 'max_shops' => 1, 'max_devices' => 1, 'max_staff' => 3],
        ['key' => 'stock_only', 'name' => 'Stock only', 'price_minor' => 500, 'modules' => ['core', 'inventory'], 'max_shops' => 1, 'max_devices' => 2, 'max_staff' => 5],
        ['key' => 'shop', 'name' => 'Shop', 'price_minor' => 1000, 'modules' => ['core', 'selling', 'inventory'], 'max_shops' => 1, 'max_devices' => 3, 'max_staff' => 10],
        ['key' => 'business', 'name' => 'Business', 'price_minor' => 2500, 'modules' => ['core', 'selling', 'inventory'], 'max_shops' => 3, 'max_devices' => 9, 'max_staff' => 30],
    ];

    public function up(): void
    {
        Schema::create('modules', function (Blueprint $table) {
            $table->string('key', 32)->primary();
            $table->bigInteger('price_minor')->nullable()->comment('Add-ons only: USD minor units per price_unit per month');
            $table->char('currency', 3)->default('USD');
            $table->string('price_unit', 16)->nullable()->comment('device | business');
            $table->smallInteger('position')->default(0);
            $table->timestampsTz();
        });

        Schema::create('plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('key', 32)->unique();
            $table->string('name');
            $table->bigInteger('price_minor')->comment('USD minor units per shop per month');
            $table->char('currency', 3)->default('USD');
            $table->jsonb('modules')->comment('Module keys; core is always included');
            $table->integer('max_shops')->nullable()->comment('Null: no limit');
            $table->integer('max_devices')->nullable()->comment('Null: no limit');
            $table->integer('max_staff')->nullable()->comment('Active people, owner included. Null: no limit');
            $table->smallInteger('position')->default(0);
            $table->timestampsTz();
            $table->timestampTz('archived_at')->nullable();
        });

        DB::statement('ALTER TABLE modules ADD CONSTRAINT modules_price CHECK (price_minor IS NULL OR price_minor >= 0)');
        DB::statement("ALTER TABLE modules ADD CONSTRAINT modules_currency CHECK (currency = 'USD')");
        DB::statement('ALTER TABLE plans ADD CONSTRAINT plans_price CHECK (price_minor >= 0)');
        DB::statement("ALTER TABLE plans ADD CONSTRAINT plans_currency CHECK (currency = 'USD')");
        DB::statement('ALTER TABLE plans ADD CONSTRAINT plans_limits CHECK (coalesce(max_shops, 1) >= 1 AND coalesce(max_devices, 0) >= 0 AND coalesce(max_staff, 1) >= 1)');

        Schema::create('business_licences', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->integer('version')->comment('1, 2, 3... per business; the highest is the current licence');
            $table->foreignUuid('plan_id')->constrained('plans');
            $table->jsonb('add_ons')->comment('Module keys added on top of the plan');
            $table->date('starts_on');
            $table->date('ends_on')->nullable()->comment('Last day of the licence, in Harare. Null: no end');
            $table->smallInteger('grace_days');
            $table->boolean('is_trial');
            $table->timestampTz('suspended_at')->nullable()->comment('Suspended by an operator, whatever the dates');
            $table->bigInteger('plan_price_minor')->comment('Copy of the plan price at the time, USD per shop per month');
            $table->jsonb('add_on_prices')->comment('Copy of each add-on price at the time, USD minor units');
            $table->char('currency', 3);
            $table->string('change_type', 32);
            $table->text('note')->nullable();
            $table->uuid('created_by_user_id')->nullable()->comment('Null when the system started it (onboarding)');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['business_id', 'version']);
        });

        DB::statement('ALTER TABLE business_licences ADD CONSTRAINT business_licences_dates CHECK (ends_on IS NULL OR ends_on >= starts_on)');
        DB::statement('ALTER TABLE business_licences ADD CONSTRAINT business_licences_grace CHECK (grace_days BETWEEN 0 AND 90)');

        RowLevelSecurity::enableFor('business_licences');
        RowLevelSecurity::makeAppendOnly('business_licences');

        // Last time each person opened this business's back office (client health).
        Schema::table('memberships', function (Blueprint $table) {
            $table->timestampTz('last_seen_at')->nullable();
        });

        $now = now();

        foreach (self::MODULES as $position => $module) {
            DB::table('modules')->insert([...$module, 'currency' => 'USD', 'position' => $position, 'created_at' => $now, 'updated_at' => $now]);
        }

        foreach (self::PLANS as $position => $plan) {
            DB::table('plans')->insert([
                ...$plan,
                'id' => (string) Str::uuid7(),
                'modules' => json_encode($plan['modules'], JSON_THROW_ON_ERROR),
                'currency' => 'USD',
                'position' => $position,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // Businesses created before licences get the default trial from the
        // day they were created, with Fiscal when they are VAT-registered.
        // Row-level security applies here too, so each row is written as its
        // own business.
        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE
                b record;
                shop_plan uuid;
                started date;
            BEGIN
                PERFORM set_config('app.platform_operator', 'on', true);
                SELECT id INTO shop_plan FROM plans WHERE key = 'shop';

                FOR b IN SELECT id, created_at, vat_registered FROM businesses LOOP
                    PERFORM set_config('app.business_id', b.id::text, true);
                    started := (coalesce(b.created_at, now()) AT TIME ZONE 'Africa/Harare')::date;

                    INSERT INTO business_licences (id, business_id, version, plan_id, add_ons, starts_on, ends_on,
                        grace_days, is_trial, plan_price_minor, add_on_prices, currency, change_type, note, created_at)
                    VALUES (gen_random_uuid(), b.id, 1, shop_plan,
                        CASE WHEN b.vat_registered THEN '["fiscal"]'::jsonb ELSE '[]'::jsonb END,
                        started, started + 30, 7, true, 1000,
                        CASE WHEN b.vat_registered THEN '{"fiscal": 1000}'::jsonb ELSE '{}'::jsonb END,
                        'USD', 'started', 'Default trial for a business created before licences', now());
                END LOOP;

                PERFORM set_config('app.business_id', '', true);
                PERFORM set_config('app.platform_operator', '', true);
            END $$;
        SQL);
    }

    public function down(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->dropColumn('last_seen_at');
        });

        Schema::dropIfExists('business_licences');
        Schema::dropIfExists('plans');
        Schema::dropIfExists('modules');
    }
};

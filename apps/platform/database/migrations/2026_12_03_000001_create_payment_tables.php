<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Stage 3d (ADR 0019): payment methods, prices per method and fee rules.
 *
 * - `imtt_rates` is global and append-only: ZimOrbit keeps the national IMTT
 *   rate per currency, as it keeps VAT (ADR 0017).
 * - `payment_methods` is a tenant table: the built-in methods (a `key`) and
 *   the business's own (a `name`), changed in place and audited.
 * - `payment_method_prices` (CUR-09) and `payment_fee_rules` (PAY-12) are
 *   tenant tables and append-only: a new rule is a new row, in force from
 *   `effective_at`; of two for the same time, the one saved last (`seq`).
 * - Existing businesses get the built-in methods, and their Owner role
 *   gets `payments.manage`.
 *
 * Not synced to devices yet: the PowerSync streams come after the phone
 * spike (Stage 2.5).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('imtt_rates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->char('currency', 3);
            $table->decimal('rate_percent', 7, 4);
            $table->date('effective_from')->comment('First day in force, in Harare');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['currency', 'effective_from']);
        });
        DB::statement('ALTER TABLE imtt_rates ADD CONSTRAINT imtt_rates_rate CHECK (rate_percent >= 0 AND rate_percent <= 100)');
        RowLevelSecurity::makeAppendOnly('imtt_rates');

        // Spec 6.5: 2% on USD and 1.5% on ZiG electronic transactions since 1 January 2026.
        foreach (['USD' => '2', 'ZWG' => '1.5'] as $currency => $rate) {
            DB::table('imtt_rates')->insert([
                'id' => (string) Str::uuid7(),
                'currency' => $currency,
                'rate_percent' => $rate,
                'effective_from' => '2026-01-01',
            ]);
        }

        Schema::create('payment_methods', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->string('key', 16)->nullable()->comment('A built-in method (cash, card, ...); null for the business\'s own');
            $table->string('name', 40)->nullable()->comment('Only for the business\'s own methods');
            $table->boolean('enabled');
            $table->jsonb('currencies')->comment('ISO codes the method takes, in the business\'s order');
            $table->boolean('needs_reference');
            $table->smallInteger('position');
            $table->timestampsTz();
            $table->timestampTz('archived_at')->nullable()->comment('Only the business\'s own methods are archived');
            $table->unique(['business_id', 'key']);
            $table->unique(['business_id', 'id']);
        });
        DB::statement('ALTER TABLE payment_methods ADD CONSTRAINT payment_methods_name CHECK ((key IS NULL) = (name IS NOT NULL))');
        DB::statement('ALTER TABLE payment_methods ADD CONSTRAINT payment_methods_archived CHECK (archived_at IS NULL OR key IS NULL)');
        DB::statement('CREATE UNIQUE INDEX payment_methods_name_unique ON payment_methods (business_id, lower(name)) WHERE name IS NOT NULL');
        RowLevelSecurity::enableFor('payment_methods');

        Schema::create('payment_method_prices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('payment_method_id');
            $table->char('currency', 3)->comment('The sale currency');
            $table->string('type', 16)->comment('surcharge | discount');
            $table->decimal('percent', 7, 4);
            $table->bigInteger('fixed_minor')->comment('In the sale currency');
            $table->timestampTz('effective_at');
            $table->uuid('set_by_user_id')->nullable();
            $table->bigInteger('seq')->generatedAs()->always()->comment('Save order: of two rows for the same time, the later save wins');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['business_id', 'payment_method_id', 'currency', 'effective_at']);
            $table->unique('seq');
            $table->foreign(['business_id', 'payment_method_id'])->references(['business_id', 'id'])->on('payment_methods');
        });
        DB::statement("ALTER TABLE payment_method_prices ADD CONSTRAINT payment_method_prices_rule CHECK (type IN ('surcharge', 'discount') AND percent >= 0 AND percent <= 100 AND fixed_minor >= 0)");
        RowLevelSecurity::enableFor('payment_method_prices');
        RowLevelSecurity::makeAppendOnly('payment_method_prices');

        Schema::create('payment_fee_rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('payment_method_id');
            $table->char('currency', 3)->comment('The tender currency');
            $table->decimal('percent', 7, 4)->comment('The provider\'s fee the business pays');
            $table->bigInteger('fixed_minor')->comment('In the tender currency');
            $table->boolean('business_bears_imtt')->comment('Add IMTT at the national rate (imtt_rates)');
            $table->timestampTz('effective_at');
            $table->uuid('set_by_user_id')->nullable();
            $table->bigInteger('seq')->generatedAs()->always()->comment('Save order: of two rows for the same time, the later save wins');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['business_id', 'payment_method_id', 'currency', 'effective_at']);
            $table->unique('seq');
            $table->foreign(['business_id', 'payment_method_id'])->references(['business_id', 'id'])->on('payment_methods');
        });
        DB::statement('ALTER TABLE payment_fee_rules ADD CONSTRAINT payment_fee_rules_rule CHECK (percent >= 0 AND percent <= 100 AND fixed_minor >= 0)');
        RowLevelSecurity::enableFor('payment_fee_rules');
        RowLevelSecurity::makeAppendOnly('payment_fee_rules');

        // Each business is written as that business, because row-level
        // security applies here too. The defaults match
        // App\Domain\Payments\PaymentMethodKey.
        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE
                b record;
                every_currency jsonb;
                sale_currencies jsonb;
            BEGIN
                PERFORM set_config('app.platform_operator', 'on', true);

                FOR b IN SELECT id FROM businesses LOOP
                    PERFORM set_config('app.business_id', b.id::text, true);

                    SELECT coalesce(jsonb_agg(currency ORDER BY position), '[]'::jsonb) INTO every_currency
                    FROM business_currencies WHERE business_id = b.id AND archived_at IS NULL;

                    SELECT coalesce(jsonb_agg(currency ORDER BY position), '[]'::jsonb) INTO sale_currencies
                    FROM business_currencies WHERE business_id = b.id AND archived_at IS NULL AND is_transaction_currency;

                    INSERT INTO payment_methods (id, business_id, key, enabled, currencies, needs_reference, position, created_at, updated_at)
                    VALUES (gen_random_uuid(), b.id, 'cash', true, every_currency, false, 0, now(), now()),
                           (gen_random_uuid(), b.id, 'card', true, sale_currencies, true, 1, now(), now()),
                           (gen_random_uuid(), b.id, 'bank_transfer', true, sale_currencies, true, 2, now(), now()),
                           (gen_random_uuid(), b.id, 'ecocash', true, sale_currencies, true, 3, now(), now()),
                           (gen_random_uuid(), b.id, 'onemoney', false, sale_currencies, true, 4, now(), now()),
                           (gen_random_uuid(), b.id, 'account', false, sale_currencies, false, 5, now(), now()),
                           (gen_random_uuid(), b.id, 'store_credit', false, sale_currencies, false, 6, now(), now());

                    UPDATE roles
                    SET permissions = permissions || '["payments.manage"]'::jsonb
                    WHERE business_id = b.id
                      AND key = 'owner'
                      AND NOT permissions ? 'payments.manage';
                END LOOP;

                PERFORM set_config('app.business_id', '', true);
                PERFORM set_config('app.platform_operator', '', true);
            END $$;
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_fee_rules');
        Schema::dropIfExists('payment_method_prices');
        Schema::dropIfExists('payment_methods');
        Schema::dropIfExists('imtt_rates');
    }
};

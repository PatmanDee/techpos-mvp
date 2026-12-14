<?php

use App\Support\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 6 slice 1 (ADR 0031): customers and consent (CUS-01 to CUS-05,
 * POS-07). Expand only.
 *
 * - customer_groups: a name and an optional price level (CUS-04). Mutable,
 *   archived, never deleted; names unique among active groups.
 * - customers: the profile (CUS-01). Mutable, archived, never deleted. A
 *   phone (E.164) is unique per business across every row that holds one;
 *   a row merged into another (the same phone added on two tills) and an
 *   erased row (CUS-05) hold none. consents_* cache the newest consent of
 *   each purpose. The credit book's columns come with slice 3.
 * - customer_consents: the consent history (CUS-02), append-only: who
 *   recorded which purpose, granted or withdrawn, where, when and with
 *   which wording.
 * - sales.customer_id: the customer attached at the till (POS-07). No
 *   foreign key: the customer may arrive after the sale (ADR 0006).
 * - The Owner role of every business gets customers.erase.
 * - Every new table has forced row-level security.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_groups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->string('name', 60);
            $table->uuid('price_level_id')->nullable()->comment('CUS-04: the level its customers buy at; null for Retail');
            $table->timestampsTz();
            $table->timestampTz('archived_at')->nullable();
            $table->unique(['business_id', 'id']);
        });
        DB::statement('CREATE UNIQUE INDEX customer_groups_name_unique ON customer_groups (business_id, lower(name)) WHERE archived_at IS NULL');

        Schema::create('customers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->string('name', 120)->comment('Empty once erased (CUS-05)');
            $table->string('phone', 20)->nullable()->comment('E.164 mobile; null once merged or erased');
            $table->string('email', 190)->nullable();
            $table->text('address')->nullable();
            $table->string('tin', 16)->nullable()->comment('Digits; for fiscal invoices (FIS-05)');
            $table->string('vat_number', 16)->nullable()->comment('Digits; needs a TIN');
            $table->text('notes')->nullable();
            $table->uuid('customer_group_id')->nullable();
            $table->uuid('price_level_id')->nullable()->comment("CUS-04: overrides the group's level; null to follow the group");
            $table->boolean('consents_details')->default(false)->comment('Cache of the newest details consent');
            $table->boolean('consents_messages')->default(false)->comment('Cache of the newest messages consent');
            $table->string('created_via', 16)->comment('backoffice or till');
            $table->uuid('created_by_membership_id')->nullable();
            $table->uuid('device_id')->nullable()->comment('The till that added it');
            $table->timestampTz('device_created_at')->nullable();
            $table->uuid('merged_into_id')->nullable()->comment('The customer who already had this phone when a till uploaded it');
            $table->timestampsTz();
            $table->timestampTz('archived_at')->nullable();
            $table->timestampTz('erased_at')->nullable()->comment('CUS-05: personal fields cleared; the row stays for its sales');
            $table->unique(['business_id', 'id']);
            $table->index(['business_id', 'customer_group_id']);
            $table->index(['business_id', 'merged_into_id']);
            $table->foreign(['business_id', 'customer_group_id'])->references(['business_id', 'id'])->on('customer_groups');
            $table->foreign(['business_id', 'merged_into_id'])->references(['business_id', 'id'])->on('customers');
        });
        DB::statement('CREATE UNIQUE INDEX customers_phone_unique ON customers (business_id, phone) WHERE phone IS NOT NULL');
        DB::statement("ALTER TABLE customers ADD CONSTRAINT customers_created_via CHECK (created_via IN ('backoffice', 'till'))");
        DB::statement("ALTER TABLE customers ADD CONSTRAINT customers_name CHECK (name <> '' OR erased_at IS NOT NULL)");

        Schema::create('customer_consents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained();
            $table->uuid('customer_id');
            $table->string('purpose', 16)->comment('details: keep their details; messages: WhatsApp and SMS');
            $table->boolean('granted');
            $table->string('source', 16)->comment('till, backoffice or erasure');
            $table->string('wording', 16)->nullable()->comment('The version of the words read to the customer');
            $table->uuid('membership_id')->nullable()->comment('Who recorded it');
            $table->uuid('device_id')->nullable();
            $table->timestampTz('occurred_at')->comment('Device time on a till');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['business_id', 'customer_id']);
            $table->foreign(['business_id', 'customer_id'])->references(['business_id', 'id'])->on('customers');
        });
        DB::statement("ALTER TABLE customer_consents ADD CONSTRAINT customer_consents_purpose CHECK (purpose IN ('details', 'messages'))");
        DB::statement("ALTER TABLE customer_consents ADD CONSTRAINT customer_consents_source CHECK (source IN ('till', 'backoffice', 'erasure'))");

        Schema::table('sales', function (Blueprint $table) {
            $table->uuid('customer_id')->nullable()->comment('POS-07: the customer attached at the till');
            $table->index(['business_id', 'customer_id']);
        });

        RowLevelSecurity::enableFor('customer_groups');
        RowLevelSecurity::enableFor('customers');
        RowLevelSecurity::enableFor('customer_consents');
        RowLevelSecurity::makeAppendOnly('customer_consents');

        // Each business is written as that business, because row-level
        // security applies here too. Safe to run twice.
        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE
                b record;
            BEGIN
                PERFORM set_config('app.platform_operator', 'on', true);

                FOR b IN SELECT id FROM businesses LOOP
                    PERFORM set_config('app.business_id', b.id::text, true);

                    UPDATE roles
                    SET permissions = permissions || '["customers.erase"]'::jsonb
                    WHERE business_id = b.id
                      AND key = 'owner'
                      AND NOT permissions ? 'customers.erase';
                END LOOP;

                PERFORM set_config('app.business_id', '', true);
                PERFORM set_config('app.platform_operator', '', true);
            END $$;
        SQL);
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropIndex(['business_id', 'customer_id']);
            $table->dropColumn('customer_id');
        });
        Schema::dropIfExists('customer_consents');
        Schema::dropIfExists('customers');
        Schema::dropIfExists('customer_groups');
    }
};

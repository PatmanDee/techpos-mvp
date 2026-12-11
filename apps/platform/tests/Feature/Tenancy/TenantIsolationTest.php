<?php

use App\Domain\Tenancy\CrossTenantAccess;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| ADR 0003: every query is scoped to the current business, by the Eloquent
| scope (first guard) and by PostgreSQL row-level security (second guard).
| These tests deliberately try to cross the boundary and must fail.
*/

beforeEach(function () {
    $this->a = createBusiness('Shop A', storeCode: 'HRE1');
    $this->b = createBusiness('Shop B', storeCode: 'BYO1');
    $this->bStore = inBusiness($this->b, fn () => Store::query()->sole());

    inBusiness($this->a);
});

describe('first guard: Eloquent scope', function () {
    it('only returns the current business\'s rows', function () {
        expect(Store::query()->pluck('code')->all())->toBe(['HRE1']);
    });

    it('cannot find another business\'s row by id', function () {
        expect(Store::query()->find($this->bStore->id))->toBeNull();
    });

    it('cannot update another business\'s rows through a query', function () {
        expect(Store::query()->whereKey($this->bStore->id)->update(['name' => 'Hijacked']))->toBe(0);
        expect(inBusiness($this->b, fn () => Store::query()->sole()->name))->not->toBe('Hijacked');
    });

    it('fills business_id from the context on create', function () {
        $store = Store::query()->create(['name' => 'Second branch', 'code' => 'HRE2']);

        expect($store->business_id)->toBe($this->a->id);
    });

    it('refuses to create a row for another business', function () {
        Store::query()->create(['name' => 'Planted', 'code' => 'PLNT', 'business_id' => $this->b->id]);
    })->throws(CrossTenantAccess::class);

    it('refuses to move a row to another business', function () {
        $store = Store::query()->sole();
        $store->business_id = $this->b->id;
        $store->save();
    })->throws(CrossTenantAccess::class);

    it('returns nothing, rather than everything, without a business context', function () {
        app(TenantContext::class)->forget();

        expect(Store::query()->count())->toBe(0);
    });

    it('refuses to create tenant rows without a business context', function () {
        app(TenantContext::class)->forget();

        Store::query()->create(['name' => 'Orphan', 'code' => 'ORPH']);
    })->throws(CrossTenantAccess::class);
});

describe('second guard: PostgreSQL row-level security', function () {
    it('hides other businesses\' rows even from raw SQL', function () {
        $codes = array_column(DB::select('select code from stores order by code'), 'code');

        expect($codes)->toBe(['HRE1']);
    });

    it('rejects a raw insert for another business', function () {
        DB::transaction(fn () => DB::insert(
            "insert into stores (id, business_id, name, code, created_at, updated_at) values (gen_random_uuid(), ?, 'Planted', 'PLNT', now(), now())",
            [$this->b->id],
        ));
    })->throws(QueryException::class, 'row-level security');

    it('cannot change another business\'s rows with raw SQL', function () {
        $affected = DB::update("update stores set name = 'Hijacked' where id = ?", [$this->bStore->id]);

        expect($affected)->toBe(0);
    });

    it('returns no rows to raw SQL without a business context', function () {
        app(TenantContext::class)->forget();

        expect(DB::select('select id from stores'))->toBe([]);
    });

    it('hides other businesses from the businesses table', function () {
        $names = array_column(DB::select('select name from businesses order by name'), 'name');

        expect($names)->toBe(['Shop A'])
            ->and(Business::query()->find($this->b->id))->toBeNull();
    });

    it('runs as a database role that cannot bypass row-level security', function () {
        $role = DB::selectOne('select rolsuper, rolbypassrls from pg_roles where rolname = current_user');

        expect($role->rolsuper)->toBeFalse()
            ->and($role->rolbypassrls)->toBeFalse();
    });

    it('forces row-level security on every tenant table, including for the table owner', function () {
        // Tables with a business_id that are deliberately NOT row-level secured,
        // each with the reason. Adding a table here needs a review.
        $exempt = [
            // Device tokens are looked up before the business is known; finding
            // the token is what sets the business (DeviceAccessToken).
            'personal_access_tokens',
            // ZimOrbit operators' own log (ADR 0015): it records actions across
            // businesses, is append-only, and no business-facing page reads it.
            'platform_audit_log',
        ];

        $tables = collect(DB::select(<<<'SQL'
            select c.relname, c.relrowsecurity, c.relforcerowsecurity
            from pg_class c
            join information_schema.columns col on col.table_name = c.relname and col.column_name = 'business_id'
            where c.relkind = 'r' and col.table_schema = 'public'
        SQL))->reject(fn ($table) => in_array($table->relname, $exempt, true));

        expect($tables)->not->toBeEmpty();

        foreach ($tables as $table) {
            expect($table->relrowsecurity && $table->relforcerowsecurity)
                ->toBeTrue("{$table->relname} must enable and force row-level security");
        }
    });
});

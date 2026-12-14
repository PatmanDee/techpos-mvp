<?php

use App\Domain\Audit\Audit;
use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Identity\Actions\ManageRoles;
use App\Domain\Identity\Data\RoleDefinition;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Permission;
use App\Domain\Identity\SystemRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
| LPV-03, ADR 0024: the Activity page shows the business's audit log, newest
| first, as plain sentences: who did what, when, from the back office or a
| till. The owner sees it, and anyone whose role has "View activity"
| (`activity.view`), which only the owner gives. Filters: person, area,
| dates. Entries are read, never changed. Sentences use only safe fields:
| no raw ids, PIN hashes or cost amounts.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Tendai Moyo']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->actingAs($this->owner);
});

/**
 * A role with the given permissions, given to a new person.
 *
 * @param  list<Permission>  $permissions
 */
function personWith(array $permissions, string $name = 'Rudo Banda'): User
{
    $role = inBusiness(test()->business, fn () => app(ManageRoles::class)->create(new RoleDefinition(
        name: 'Role '.$name,
        permissions: [Permission::AccessBackOffice, ...$permissions],
        maxDiscountPercent: '0',
        refundLimit: null,
    )));
    $person = User::factory()->create(['name' => $name]);
    $membership = addMember(test()->business, $person);
    inBusiness(test()->business, fn () => Membership::query()->whereKey($membership->id)->update(['role_id' => $role->id]));

    return $person;
}

/**
 * The page's entries as [summary, actor] pairs, newest first.
 *
 * @return list<array{0: string, 1: string|null}>
 */
function activitySummaries(array $query = []): array
{
    $entries = test()->get(route('business.activity', $query))->assertOk()->viewData('page')['props']['entries'];

    return array_map(fn (array $entry) => [$entry['summary'], $entry['actor']], $entries);
}

describe('who may see it', function () {
    it('lets the owner in, through the permission every owner role has', function () {
        expect(inBusiness($this->business, fn () => Role::query()->where('key', 'owner')->sole()->grants(Permission::ViewActivity)))->toBeTrue()
            ->and(SystemRole::Owner->permissions())->toContain(Permission::ViewActivity)
            ->and(SystemRole::Manager->permissions())->not->toContain(Permission::ViewActivity);

        $this->get(route('business.activity'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('business/activity'));
    });

    it('lets in someone whose role has View activity, and keeps out a manager without it', function () {
        $this->actingAs(personWith([Permission::ViewActivity]))->get(route('business.activity'))->assertOk();

        $manager = User::factory()->create();
        addMember($this->business, $manager, SystemRole::Manager);
        $this->actingAs($manager)->get(route('business.activity'))->assertForbidden();
    });

    it('gives View activity to the owner role of a business made before it existed', function () {
        // As the role was stored before this release.
        inBusiness($this->business, fn () => DB::table('roles')->where('key', 'owner')->update([
            'permissions' => json_encode(array_values(array_diff(array_map(fn (Permission $p) => $p->value, Permission::cases()), ['activity.view']))),
        ]));

        $migration = require database_path('migrations/2026_12_11_000001_add_activity_view_permission.php');
        $migration->up();

        expect(inBusiness($this->business, fn () => Role::query()->where('key', 'owner')->sole()->grants(Permission::ViewActivity)))->toBeTrue()
            ->and(inBusiness($this->business, fn () => Role::query()->where('key', 'manager')->sole()->grants(Permission::ViewActivity)))->toBeFalse();
    });
});

describe('the entries', function () {
    it('shows the business\'s activity newest first, as sentences with who and when', function () {
        $this->post(route('business.categories.store'), ['name' => 'Bakery'])->assertSessionHasNoErrors();
        $this->travel(1)->minutes();
        $this->post(route('business.price-levels.store'), ['name' => 'Contractors'])->assertSessionHasNoErrors();

        $entries = $this->get(route('business.activity'))->viewData('page')['props']['entries'];

        expect($entries[0])->toMatchArray(['summary' => 'Added the price level Contractors', 'actor' => 'Tendai Moyo', 'area' => 'products'])
            ->and($entries[1])->toMatchArray(['summary' => 'Added the category Bakery', 'actor' => 'Tendai Moyo'])
            ->and($entries[0]['at'])->toBeString();
    });

    it('names people by name and says what changed, without ids or secrets', function () {
        $cashier = User::factory()->create(['name' => 'Chipo Dube']);
        addMember($this->business, $cashier, SystemRole::Cashier);
        $membership = inBusiness($this->business, fn () => Membership::query()->where('user_id', $cashier->id)->sole());
        $manager = inBusiness($this->business, fn () => Role::query()->where('key', 'manager')->sole());

        $this->put(route('business.employees.update', $membership), ['role_id' => $manager->id])->assertSessionHasNoErrors();
        $this->put(route('business.employees.pin', $membership), ['pin' => '4826'])->assertSessionHasNoErrors();

        $summaries = array_column(activitySummaries(), 0);

        expect($summaries)->toContain('Set the till PIN of Chipo Dube')
            ->and($summaries)->toContain('Changed the role of Chipo Dube from Cashier to Manager')
            ->and($summaries)->toContain('Added Chipo Dube as Cashier');

        $json = json_encode($this->get(route('business.activity'))->viewData('page')['props']['entries']);
        expect($json)->not->toContain($cashier->id)
            ->and($json)->not->toContain('4826')
            ->and($json)->not->toContain('pin_hash');
    });

    it('describes an action it does not know in a safe general way', function () {
        inBusiness($this->business, fn () => AuditLogEntry::query()->create(['action' => 'something.new', 'after' => ['secret' => 'x']]));

        expect(activitySummaries()[0])->toBe(['Something new', null]);
    });

    it('never shows another business\'s activity', function () {
        $other = createBusiness('Other Shop', 'OTH1');
        inBusiness($other, fn () => AuditLogEntry::query()->create(['action' => 'category.created', 'after' => ['name' => 'Theirs']]));

        expect(array_column(activitySummaries(), 0))->not->toContain('Added the category Theirs');
    });
});

describe('filters', function () {
    it('filters by person, area and dates, and offers the people and areas', function () {
        $clerk = personWith([Permission::ManageCatalogue], 'Rudo Banda');

        $this->post(route('business.categories.store'), ['name' => 'Bakery']);
        $this->actingAs($clerk)->post(route('business.categories.store'), ['name' => 'Drinks']);
        $this->actingAs($this->owner);

        $byClerk = activitySummaries(['person' => $clerk->id]);
        expect($byClerk)->toBe([['Added the category Drinks', 'Rudo Banda']]);

        expect(array_column(activitySummaries(['area' => 'staff']), 0))->each->not->toContain('category')
            ->and(array_column(activitySummaries(['area' => 'products']), 0))->toContain('Added the category Bakery');

        expect(activitySummaries(['from' => now()->addDay()->toDateString()]))->toBe([])
            ->and(activitySummaries(['to' => now()->subDay()->toDateString()]))->toBe([]);

        $this->get(route('business.activity'))->assertInertia(fn (Assert $page) => $page
            ->where('people', fn ($people) => collect($people)->pluck('name')->contains('Rudo Banda'))
            ->has('areas')
            ->where('filters', ['person' => null, 'area' => null, 'from' => null, 'to' => null]));
    });

    it('ignores filters it does not understand', function () {
        $this->post(route('business.categories.store'), ['name' => 'Bakery']);

        $this->get(route('business.activity', ['person' => 'not-a-uuid', 'area' => 'everything', 'from' => 'yesterday']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters', ['person' => null, 'area' => null, 'from' => null, 'to' => null])
                ->where('entries.0.summary', 'Added the category Bakery'));
    });

    it('comes in pages of 25', function () {
        inBusiness($this->business, function () {
            foreach (range(1, 30) as $i) {
                AuditLogEntry::query()->create(['action' => 'category.created', 'after' => ['name' => 'C'.$i]]);
            }
        });

        $this->get(route('business.activity'))->assertInertia(fn (Assert $page) => $page
            ->has('entries', 25)
            ->where('pagination.per_page', 25));
    });
});

// ADR 0025: overrides and approvals at the till, written when the sale arrives.
it('describes price overrides and approvals at the till under Sales', function () {
    inBusiness($this->business, fn () => app(Audit::class)->record('sale.price_overridden', after: [
        'receipt' => 'MBR1-POS1-000007', 'item' => 'Cement 50kg', 'from' => 'USD 12.00', 'to' => 'USD 11.00', 'approver' => 'Tendai Moyo',
    ]));
    $this->travel(1)->minutes();
    inBusiness($this->business, fn () => app(Audit::class)->record('sale.cart_discount_approved', after: [
        'receipt' => 'MBR1-POS1-000008', 'discount' => 'USD 2.00', 'approver' => 'Tendai Moyo',
    ]));

    expect(array_column(activitySummaries(['area' => 'sales']), 0))->toBe([
        'Gave USD 2.00 off receipt MBR1-POS1-000008, approved by Tendai Moyo',
        'Changed the price of Cement 50kg from USD 12.00 to USD 11.00 on receipt MBR1-POS1-000007, approved by Tendai Moyo',
    ]);
});

// ADR 0026: refunds and voids from the till, written when they arrive.
it('describes refunds and voids from the till under Sales', function () {
    inBusiness($this->business, fn () => app(Audit::class)->record('refund.created', after: [
        'receipt' => 'MBR1-POS1-000010', 'sale_receipt' => 'MBR1-POS1-000007', 'total' => 'USD 4.75', 'cashier' => 'Rudo Banda',
    ]));
    $this->travel(1)->minutes();
    inBusiness($this->business, fn () => app(Audit::class)->record('refund.approved', after: [
        'receipt' => 'MBR1-POS1-000011', 'sale_receipt' => null, 'total' => 'USD 9.50', 'approver' => 'Tendai Moyo',
    ]));
    $this->travel(1)->minutes();
    inBusiness($this->business, fn () => app(Audit::class)->record('sale.voided', after: [
        'receipt' => 'MBR1-POS1-000008', 'total' => 'USD 9.50', 'approver' => 'Tendai Moyo',
    ]));

    expect(array_column(activitySummaries(['area' => 'sales']), 0))->toBe([
        'Voided receipt MBR1-POS1-000008 (USD 9.50), approved by Tendai Moyo',
        'Refunded USD 9.50 on receipt MBR1-POS1-000011, approved by Tendai Moyo',
        'Refunded USD 4.75 from receipt MBR1-POS1-000007 on receipt MBR1-POS1-000010',
    ]);
});

// RET-04, ADR 0026 part 9: an exchange, once both halves are on the server.
it('describes an exchange from the till under Sales', function () {
    inBusiness($this->business, fn () => app(Audit::class)->record('exchange.made', after: [
        'receipt' => 'MBR1-POS1-000012', 'sale_receipt' => 'MBR1-POS1-000013', 'returned' => 'USD 4.75',
        'credit' => 'USD 3.00', 'new_total' => 'USD 3.00', 'cashier' => 'Rudo Banda',
    ]));

    expect(array_column(activitySummaries(['area' => 'sales']), 0))->toBe([
        'Exchanged USD 4.75 of goods on receipt MBR1-POS1-000012 for USD 3.00 on receipt MBR1-POS1-000013 (USD 3.00 credit)',
    ]);
});

// LPV-01, ADR 0030: an open ticket deleted on a till, named or not.
it('describes a deleted open ticket under Sales', function () {
    inBusiness($this->business, function () {
        app(Audit::class)->record('ticket.deleted', after: [
            'number' => 7, 'name' => null, 'total' => 'USD 9.50', 'lines' => 1, 'reason' => 'Gone', 'cashier' => 'Rudo Banda', 'approver' => null,
        ]);
        $this->travel(1)->minute();
        app(Audit::class)->record('ticket.deleted', after: [
            'number' => 8, 'name' => 'Table 4', 'total' => 'USD 12.00', 'lines' => 3, 'reason' => 'Left', 'cashier' => 'Rudo Banda', 'approver' => 'Tendai Moyo',
        ]);
    });

    expect(array_column(activitySummaries(['area' => 'sales']), 0))->toBe([
        'Deleted open ticket 8, Table 4 (USD 12.00, 3 lines), approved by Tendai Moyo',
        'Deleted open ticket 7 (USD 9.50, 1 line)',
    ]);
});

// TKT-02, ADR 0030 part 6b: tickets merged and split on a till.
it('describes merged and split open tickets under Sales', function () {
    inBusiness($this->business, function () {
        app(Audit::class)->record('ticket.merged', after: [
            'number' => 8, 'name' => 'Table 5', 'total' => 'USD 4.75', 'lines' => 1,
            'into_number' => 7, 'into_name' => 'Table 4', 'cashier' => 'Rudo Banda', 'flag' => null,
        ]);
        $this->travel(1)->minute();
        app(Audit::class)->record('ticket.merged', after: [
            'number' => 9, 'name' => null, 'total' => 'USD 9.50', 'lines' => 2,
            'into_number' => 7, 'into_name' => null, 'cashier' => 'Rudo Banda', 'flag' => 'ticket_merge_stale',
        ]);
        $this->travel(1)->minute();
        app(Audit::class)->record('ticket.split', after: [
            'number' => 10, 'name' => 'Rudo', 'total' => 'USD 4.75', 'lines' => 1,
            'from_number' => 7, 'from_name' => 'Table 4', 'cashier' => 'Rudo Banda', 'flag' => null,
        ]);
    });

    expect(array_column(activitySummaries(['area' => 'sales']), 0))->toBe([
        'Split 1 line (USD 4.75) from open ticket 7, Table 4 into ticket 10, Rudo',
        'Merged open ticket 9 (USD 9.50, 2 lines) into ticket 7, from an out-of-date copy',
        'Merged open ticket 8, Table 5 (USD 4.75, 1 line) into ticket 7, Table 4',
    ]);
});

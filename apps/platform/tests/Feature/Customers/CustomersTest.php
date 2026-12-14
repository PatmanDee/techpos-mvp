<?php

use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Customers\CustomerPriceLevel;
use App\Domain\Customers\Models\Customer;
use App\Domain\Customers\Models\CustomerConsent;
use App\Domain\Customers\Models\CustomerGroup;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Identity\SystemRole;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
| CUS-01 to CUS-05, ADR 0031: customers in the back office. A name, a
| mobile number unique in the business (archived customers included), and
| optional email, address, TIN, VAT number and notes; a group and a price
| level (CUS-04). Adding one needs the customer's consent to keep their
| details; messages are a separate, optional consent. Consent is a history
| that is added to, never changed (CUS-02). Archived, never deleted; erasing
| (CUS-05) clears the personal details and keeps the row for its sales.
| Audit entries carry no personal details.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Tendai Moyo']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->sole());
    $this->actingAs($this->owner);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function customerForm(array $overrides = []): array
{
    return [
        'name' => 'Rudo Chikwanha',
        'phone' => '0772 123 456',
        'email' => 'rudo@example.co.zw',
        'address' => '14 Mbuya Nehanda Street, Harare',
        'tin' => '2000123456',
        'vat_number' => '220012345',
        'notes' => 'Buys cement for her building jobs.',
        'customer_group_id' => null,
        'price_level_id' => null,
        'consents_details' => true,
        'consents_messages' => true,
        ...$overrides,
    ];
}

/**
 * @param  array<string, mixed>  $form
 */
function addCustomer(array $form): TestResponse
{
    return test()->post(route('business.customers.store'), $form);
}

function onlyCustomer(): Customer
{
    return inBusiness(test()->business, fn () => Customer::query()->sole());
}

function customerGroup(string $name = 'Builders', ?string $levelKey = 'wholesale'): CustomerGroup
{
    test()->post(route('business.customer-groups.store'), [
        'name' => $name,
        'price_level_id' => $levelKey === null ? null : customerLevelId(test()->business, $levelKey),
    ])->assertSessionHasNoErrors();

    return inBusiness(test()->business, fn () => CustomerGroup::query()->where('name', $name)->sole());
}

function customerLevelId(Business $business, string $key): string
{
    return inBusiness($business, fn () => PriceLevel::query()->where('key', $key)->sole()->id);
}

/**
 * @return list<array{purpose: string, granted: bool, source: string}>
 */
function consentsOf(Customer $customer): array
{
    return inBusiness(test()->business, fn () => array_values(CustomerConsent::query()
        ->where('customer_id', $customer->id)
        ->orderBy('id')
        ->get()
        ->map(fn (CustomerConsent $c): array => ['purpose' => $c->purpose->value, 'granted' => $c->granted, 'source' => $c->source->value])
        ->all()));
}

describe('adding and changing customers (CUS-01)', function () {
    it('adds a customer with their details and consent', function () {
        addCustomer(customerForm())->assertRedirect(route('business.customers.show', onlyCustomer()));

        expect(onlyCustomer())
            ->name->toBe('Rudo Chikwanha')
            ->phone->toBe('+263772123456')
            ->email->toBe('rudo@example.co.zw')
            ->address->toBe('14 Mbuya Nehanda Street, Harare')
            ->tin->toBe('2000123456')
            ->vat_number->toBe('220012345')
            ->notes->toBe('Buys cement for her building jobs.')
            ->consents_details->toBeTrue()
            ->consents_messages->toBeTrue()
            ->created_via->toBe('backoffice')
            ->created_by_membership_id->toBe($this->ownerMembership->id)
            ->archived_at->toBeNull();

        expect(consentsOf(onlyCustomer()))->toBe([
            ['purpose' => 'details', 'granted' => true, 'source' => 'backoffice'],
            ['purpose' => 'messages', 'granted' => true, 'source' => 'backoffice'],
        ]);
    });

    it('needs a name, a mobile number and consent to keep the details', function () {
        addCustomer(['name' => '  Farai  ', 'phone' => '+263 71 234 5678', 'consents_details' => true])->assertSessionHasNoErrors();

        expect(onlyCustomer())->name->toBe('Farai')->phone->toBe('+263712345678')->email->toBeNull()->consents_messages->toBeFalse()
            ->and(consentsOf(onlyCustomer()))->toBe([
                ['purpose' => 'details', 'granted' => true, 'source' => 'backoffice'],
                ['purpose' => 'messages', 'granted' => false, 'source' => 'backoffice'],
            ]);
    });

    it('refuses a customer without what is needed', function (array $form, string $field, string $message) {
        addCustomer(customerForm($form))->assertSessionHasErrors([$field => __($message)]);

        expect(inBusiness($this->business, fn () => Customer::query()->count()))->toBe(0);
    })->with([
        'no name' => [['name' => ''], 'name', 'backoffice.customers.errors.name_required'],
        'no phone' => [['phone' => ''], 'phone', 'backoffice.customers.errors.phone_required'],
        'a landline' => [['phone' => '024 2700 123'], 'phone', 'backoffice.customers.errors.phone_invalid'],
        'no consent to keep details' => [['consents_details' => false], 'consents_details', 'backoffice.customers.errors.details_consent'],
        'a TIN with letters' => [['tin' => '20001234AB'], 'tin', 'backoffice.customers.errors.tin'],
        'a short VAT number' => [['vat_number' => '2200'], 'vat_number', 'backoffice.customers.errors.vat_number'],
        'a VAT number without a TIN' => [['tin' => null], 'vat_number', 'backoffice.customers.errors.vat_needs_tin'],
        'a bad email' => [['email' => 'rudo-at-example'], 'email', 'backoffice.customers.errors.email'],
    ]);

    it('keeps one customer per phone number, archived customers included', function () {
        addCustomer(customerForm());
        $this->post(route('business.customers.archive', onlyCustomer()));

        addCustomer(customerForm(['name' => 'Another Rudo', 'phone' => '+263772123456']))
            ->assertSessionHasErrors(['phone' => __('backoffice.customers.errors.phone_archived', ['name' => 'Rudo Chikwanha'])]);

        $this->post(route('business.customers.restore', onlyCustomer()));

        addCustomer(customerForm(['name' => 'Another Rudo', 'phone' => '0772123456']))
            ->assertSessionHasErrors(['phone' => __('backoffice.customers.errors.phone_taken', ['name' => 'Rudo Chikwanha'])]);
    });

    it('changes a customer and audits only which fields changed', function () {
        addCustomer(customerForm());
        $customer = onlyCustomer();

        $this->put(route('business.customers.update', $customer), customerForm(['name' => 'Rudo Moyo', 'email' => null, 'notes' => 'Pays on Fridays.']))
            ->assertRedirect(route('business.customers.show', $customer));

        expect(onlyCustomer())->name->toBe('Rudo Moyo')->email->toBeNull()->notes->toBe('Pays on Fridays.')
            ->and(audited($this->business, 'customer.updated')->after)->toBe(['fields' => ['name', 'email', 'notes']])
            ->and(audited($this->business, 'customer.updated')->before)->toBeNull()
            ->and(audited($this->business, 'customer.created')->after)->toBe(['via' => 'backoffice']);
    });

    it('lets a customer keep their own number when edited', function () {
        addCustomer(customerForm());

        $this->put(route('business.customers.update', onlyCustomer()), customerForm(['phone' => '0772 123 456']))->assertSessionHasNoErrors();
    });

    it('archives and restores a customer', function () {
        addCustomer(customerForm());
        $customer = onlyCustomer();

        $this->post(route('business.customers.archive', $customer))->assertRedirect();
        expect(onlyCustomer()->archived_at)->not->toBeNull();

        $this->post(route('business.customers.restore', $customer))->assertRedirect();
        expect(onlyCustomer()->archived_at)->toBeNull();
    });
});

describe('consent (CUS-02)', function () {
    it('records a change of consent as a new entry and keeps the history', function () {
        addCustomer(customerForm());
        $customer = onlyCustomer();

        $this->post(route('business.customers.consent', $customer), ['purpose' => 'messages', 'granted' => false])->assertRedirect();

        expect(onlyCustomer()->consents_messages)->toBeFalse()
            ->and(consentsOf($customer))->toHaveCount(3)
            ->and(audited($this->business, 'customer.consent_changed')->after)->toEqual(['purpose' => 'messages', 'granted' => false]);
    });

    it('does not record a consent that did not change', function () {
        addCustomer(customerForm());

        $this->post(route('business.customers.consent', onlyCustomer()), ['purpose' => 'messages', 'granted' => true])->assertRedirect();

        expect(consentsOf(onlyCustomer()))->toHaveCount(2);
    });

    it('does not let the form change consent: only the consent action does', function () {
        addCustomer(customerForm());

        $this->put(route('business.customers.update', onlyCustomer()), customerForm(['consents_messages' => false]));

        expect(onlyCustomer()->consents_messages)->toBeTrue()->and(consentsOf(onlyCustomer()))->toHaveCount(2);
    });

    it('keeps the consent history append-only in the database', function () {
        addCustomer(customerForm());

        inBusiness($this->business, fn () => DB::update('update customer_consents set granted = false'));
    })->throws(QueryException::class);
});

describe('groups and price levels (CUS-04)', function () {
    it('adds, renames and archives a group with a price level', function () {
        $group = customerGroup('Builders', 'wholesale');

        expect($group->price_level_id)->toBe(customerLevelId($this->business, 'wholesale'));

        $this->put(route('business.customer-groups.update', $group), ['name' => 'Contractors', 'price_level_id' => null])->assertSessionHasNoErrors();
        $this->post(route('business.customer-groups.archive', $group))->assertRedirect();

        $group = inBusiness($this->business, fn () => CustomerGroup::query()->sole());
        expect($group)->name->toBe('Contractors')->price_level_id->toBeNull()->archived_at->not->toBeNull()
            ->and(audited($this->business, 'customer_group.created')->after)->toBe(['name' => 'Builders'])
            ->and(audited($this->business, 'customer_group.updated')->after)->toBe(['name' => 'Contractors']);
    });

    it('keeps group names unique among active groups', function () {
        customerGroup('Builders');

        $this->post(route('business.customer-groups.store'), ['name' => 'builders'])
            ->assertSessionHasErrors(['name' => __('backoffice.customer_groups.errors.name_taken')]);
    });

    it('works out the level a customer buys at: their own, else their group\'s, else Retail', function () {
        $group = customerGroup('Builders', 'wholesale');
        addCustomer(customerForm(['customer_group_id' => $group->id]));
        $customer = onlyCustomer();

        $level = fn () => inBusiness($this->business, fn () => app(CustomerPriceLevel::class)->of(onlyCustomer()));

        expect($level())->toBe(customerLevelId($this->business, 'wholesale'));

        $this->put(route('business.customers.update', $customer), customerForm(['customer_group_id' => $group->id, 'price_level_id' => customerLevelId($this->business, 'retail')]));
        expect($level())->toBe(customerLevelId($this->business, 'retail'));

        $this->put(route('business.customers.update', $customer), customerForm(['customer_group_id' => null]));
        expect($level())->toBeNull();

        $this->put(route('business.customers.update', $customer), customerForm(['customer_group_id' => $group->id]));
        $this->post(route('business.customer-groups.archive', $group));
        expect($level())->toBeNull();
    });

    it('refuses a group or level from another business', function () {
        $other = createBusiness('Shop B', 'BYO1', User::factory()->withTwoFactor()->create());

        addCustomer(customerForm(['price_level_id' => customerLevelId($other, 'wholesale')]))->assertSessionHasErrors('price_level_id');
    });
});

describe('the list and one customer (CUS-03)', function () {
    it('lists customers, searchable by name or phone', function () {
        addCustomer(customerForm());
        addCustomer(customerForm(['name' => 'Tapiwa Dube', 'phone' => '0712 000 111', 'tin' => null, 'vat_number' => null]));

        $this->get(route('business.customers.index', ['q' => '0712']))->assertInertia(fn (Assert $page) => $page
            ->component('business/customers/index')
            ->has('customers', 1)
            ->where('customers.0.name', 'Tapiwa Dube')
            ->where('customers.0.phone', '+263712000111')
            ->where('counts.active', 2));

        $this->get(route('business.customers.index', ['q' => 'rudo']))->assertInertia(fn (Assert $page) => $page
            ->has('customers', 1)->where('customers.0.name', 'Rudo Chikwanha'));
    });

    it('shows what a customer bought and spent, net of refunds and without voided sales', function () {
        addCustomer(customerForm());
        $customer = onlyCustomer();
        [, $token] = syncDevice($this->business);
        $this->token = $token;

        $usd = saleItems(['customer_id' => $customer->id]);
        $zwg = saleItems(['customer_id' => $customer->id, 'receipt_number' => 'HRE1-POS1-000002', 'currency' => 'ZWG', 'rate' => '26', 'total_minor' => 26000]);
        $voided = saleItems(['customer_id' => $customer->id, 'receipt_number' => 'HRE1-POS1-000003']);
        $someoneElse = saleItems(['receipt_number' => 'HRE1-POS1-000004']);
        upload([...$usd, ...$zwg, ...$voided, ...$someoneElse])->assertOk();
        upload([[
            'op' => 'PUT', 'table' => 'sale_voids', 'id' => $voidId = (string) Str::uuid7(),
            'data' => ['sale_id' => $voided[0]['id'], 'cashier_membership_id' => $this->ownerMembership->id, 'approved_by_membership_id' => $this->ownerMembership->id, 'reason' => 'Wrong items'],
            'idempotency_key' => "sale_voids:{$voidId}", 'device_ts' => '2026-11-27T10:20:00+02:00',
        ]])->assertOk();
        $this->actingAs($this->owner);

        $this->get(route('business.customers.show', $customer))->assertInertia(fn (Assert $page) => $page
            ->component('business/customers/show')
            ->where('customer.name', 'Rudo Chikwanha')
            ->where('spend.in_base', ['currency' => 'USD', 'minor' => 1950, 'amount' => '19.50'])
            ->where('spend.per_currency', [['currency' => 'USD', 'minor' => 950, 'amount' => '9.50'], ['currency' => 'ZWG', 'minor' => 26000, 'amount' => '260.00']])
            ->where('spend.sales', 2)
            ->has('purchases.data', 3)
            ->where('purchases.data.0.receipt_number', 'HRE1-POS1-000003')
            ->where('purchases.data.0.voided', true)
            ->has('consents', 2));
    });

    it('downloads a customer\'s data as JSON (CUS-05)', function () {
        addCustomer(customerForm());

        $response = $this->get(route('business.customers.export', onlyCustomer()))->assertOk()->assertDownload();
        $data = json_decode((string) $response->streamedContent(), true);

        expect($data['customer'])->toMatchArray(['name' => 'Rudo Chikwanha', 'phone' => '+263772123456', 'tin' => '2000123456'])
            ->and($data['consents'])->toHaveCount(2)
            ->and($data['purchases'])->toBe([])
            ->and(audited($this->business, 'customer.exported')->after)->toBeNull();
    });
});

describe('erasing a customer (CUS-05)', function () {
    it('clears the personal details, frees the phone and withdraws consent, keeping the row', function () {
        addCustomer(customerForm());
        $customer = onlyCustomer();

        $this->post(route('business.customers.erase', $customer), ['password' => 'password', 'confirm' => 'Rudo Chikwanha'])
            ->assertRedirect(route('business.customers.index'));

        $erased = inBusiness($this->business, fn () => Customer::query()->find($customer->id));
        expect($erased)
            ->name->toBe('')->phone->toBeNull()->email->toBeNull()->address->toBeNull()
            ->tin->toBeNull()->vat_number->toBeNull()->notes->toBeNull()
            ->consents_details->toBeFalse()->consents_messages->toBeFalse()
            ->erased_at->not->toBeNull()
            ->and(array_slice(consentsOf($customer), 2))->toBe([
                ['purpose' => 'details', 'granted' => false, 'source' => 'erasure'],
                ['purpose' => 'messages', 'granted' => false, 'source' => 'erasure'],
            ]);

        addCustomer(customerForm(['name' => 'New Rudo']))->assertSessionHasNoErrors();
    });

    it('needs the password and the name typed', function (array $form, string $field) {
        addCustomer(customerForm());

        $this->post(route('business.customers.erase', onlyCustomer()), $form)->assertSessionHasErrors($field);

        expect(onlyCustomer()->erased_at)->toBeNull();
    })->with([
        'wrong password' => [['password' => 'nope', 'confirm' => 'Rudo Chikwanha'], 'password'],
        'wrong name' => [['password' => 'password', 'confirm' => 'Rudo'], 'confirm'],
    ]);

    it('lets only the owner erase', function () {
        addCustomer(customerForm());
        $manager = User::factory()->withTwoFactor()->create();
        addMember($this->business, $manager, SystemRole::Manager);

        $this->actingAs($manager)->post(route('business.customers.erase', onlyCustomer()), ['password' => 'password', 'confirm' => 'Rudo Chikwanha'])->assertForbidden();
        $this->actingAs($manager)->get(route('business.customers.show', onlyCustomer()))->assertOk();
    });

    it('shows Erased customer in Activity, with no personal details in the log', function () {
        addCustomer(customerForm());
        $this->post(route('business.customers.erase', onlyCustomer()), ['password' => 'password', 'confirm' => 'Rudo Chikwanha']);

        $summaries = array_column($this->get(route('business.activity', ['area' => 'customers']))->viewData('page')['props']['entries'], 'summary');

        expect($summaries)->toBe(['Erased a customer\'s details on request', 'Added the customer Erased customer'])
            ->and(inBusiness($this->business, fn () => DB::table('audit_log')->where('action', 'like', 'customer.%')->get()->toJson()))
            ->not->toContain('Rudo')->not->toContain('772123456');
    });
});

describe('who may keep customers', function () {
    it('lets someone with "Manage customers" keep customers and groups', function () {
        $person = stockPerson($this->business, [Permission::ManageCustomers]);

        $this->actingAs($person)->get(route('business.customers.index'))->assertOk();
        $this->actingAs($person)->get(route('business.customer-groups.index'))->assertOk();
        $this->actingAs($person)->post(route('business.customers.store'), customerForm())->assertRedirect();
    });

    it('keeps out everyone else', function () {
        $person = stockPerson($this->business, [Permission::ViewReports, Permission::ReceiveStock]);

        $this->actingAs($person)->get(route('business.customers.index'))->assertForbidden();
        $this->actingAs($person)->post(route('business.customers.store'), customerForm())->assertForbidden();
        $this->actingAs($person)->post(route('business.customer-groups.store'), ['name' => 'Builders'])->assertForbidden();
    });

    it('does not open another business\'s customer', function () {
        addCustomer(customerForm());
        $customer = onlyCustomer();
        $other = User::factory()->withTwoFactor()->create();
        createBusiness('Shop B', 'BYO1', $other);

        $this->actingAs($other)->get(route('business.customers.show', $customer))->assertNotFound();
        $this->actingAs($other)->post(route('business.customers.archive', $customer))->assertNotFound();
    });

    it('refuses a raw insert of a customer into another business', function () {
        $other = createBusiness('Shop B', 'BYO1', User::factory()->withTwoFactor()->create());
        inBusiness($this->business);

        DB::transaction(fn () => DB::insert(
            "insert into customers (id, business_id, name, created_via, created_at, updated_at) values (gen_random_uuid(), ?, 'Planted', 'backoffice', now(), now())",
            [$other->id],
        ));
    })->throws(QueryException::class, 'row-level security');

    it('says what happened in Activity', function () {
        addCustomer(customerForm());
        $this->post(route('business.customers.archive', onlyCustomer()));
        app(TenantContext::class)->forget();

        $summaries = array_column($this->get(route('business.activity', ['area' => 'customers']))->viewData('page')['props']['entries'], 'summary');

        expect($summaries)->toBe(['Archived the customer Rudo Chikwanha', 'Added the customer Rudo Chikwanha']);
    });
});

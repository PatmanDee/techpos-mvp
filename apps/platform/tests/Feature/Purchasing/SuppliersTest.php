<?php

use App\Domain\Identity\Permission;
use App\Domain\Purchasing\Models\Supplier;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
| SUP-01, ADR 0028: suppliers. Who stock is bought from: name, contact,
| phone, WhatsApp number, payment terms and currency. Archived, never
| deleted; names are unique among active suppliers. Anyone who receives
| stock or manages products may keep them. Every change is audited.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Tendai Moyo']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->actingAs($this->owner);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function supplierForm(array $overrides = []): array
{
    return [
        'name' => 'Bulawayo Wholesalers',
        'contact_name' => 'Sipho Ndlovu',
        'phone' => '029 226 1234',
        'whatsapp' => '0772 123 456',
        'email' => 'orders@bw.co.zw',
        'address' => '12 Fife Street, Bulawayo',
        'terms_days' => '30',
        'currency' => 'USD',
        'vat_number' => '220012345',
        'note' => null,
        ...$overrides,
    ];
}

/**
 * @param  array<string, mixed>  $form
 */
function addSupplier(array $form): TestResponse
{
    return test()->post(route('business.suppliers.store'), $form);
}

function onlySupplier(): Supplier
{
    return inBusiness(test()->business, fn () => Supplier::query()->sole());
}

describe('adding and changing suppliers', function () {
    it('adds a supplier with its contact, terms and currency', function () {
        addSupplier(supplierForm())->assertRedirect(route('business.suppliers.index'));

        expect(onlySupplier())
            ->name->toBe('Bulawayo Wholesalers')
            ->contact_name->toBe('Sipho Ndlovu')
            ->phone->toBe('029 226 1234')
            ->whatsapp->toBe('+263772123456')
            ->email->toBe('orders@bw.co.zw')
            ->address->toBe('12 Fife Street, Bulawayo')
            ->terms_days->toBe(30)
            ->currency->toBe('USD')
            ->vat_number->toBe('220012345')
            ->archived_at->toBeNull();

        expect(audited($this->business, 'supplier.created')->after)->toBe(['name' => 'Bulawayo Wholesalers']);
    });

    it('needs only a name', function () {
        addSupplier(['name' => '  Mai Rudo Vegetables  '])->assertSessionHasNoErrors();

        expect(onlySupplier())->name->toBe('Mai Rudo Vegetables')->whatsapp->toBeNull()->terms_days->toBeNull()->currency->toBeNull();
    });

    it('changes a supplier', function () {
        addSupplier(supplierForm());
        $supplier = onlySupplier();

        $this->put(route('business.suppliers.update', $supplier), supplierForm(['name' => 'BW Cash and Carry', 'terms_days' => null, 'currency' => 'ZWG']))
            ->assertRedirect(route('business.suppliers.index'));

        expect(onlySupplier())->name->toBe('BW Cash and Carry')->terms_days->toBeNull()->currency->toBe('ZWG')
            ->and(audited($this->business, 'supplier.updated'))
            ->before->toBe(['name' => 'Bulawayo Wholesalers'])
            ->after->toBe(['name' => 'BW Cash and Carry']);
    });

    it('archives and restores a supplier, never deleting it', function () {
        addSupplier(supplierForm());
        $supplier = onlySupplier();

        $this->post(route('business.suppliers.archive', $supplier))->assertRedirect();
        expect(onlySupplier()->archived_at)->not->toBeNull();

        $this->post(route('business.suppliers.restore', $supplier))->assertRedirect();
        expect(onlySupplier()->archived_at)->toBeNull()
            ->and(audited($this->business, 'supplier.archived')->after)->toBe(['name' => 'Bulawayo Wholesalers'])
            ->and(audited($this->business, 'supplier.restored')->after)->toBe(['name' => 'Bulawayo Wholesalers']);
    });

    it('keeps names unique among active suppliers, whatever the case', function () {
        addSupplier(supplierForm());
        addSupplier(supplierForm(['name' => 'bulawayo wholesalers']))->assertSessionHasErrors('name');

        $this->post(route('business.suppliers.archive', onlySupplier()));
        addSupplier(supplierForm(['name' => 'bulawayo wholesalers']))->assertSessionHasNoErrors();

        $archived = inBusiness($this->business, fn () => Supplier::query()->whereNotNull('archived_at')->sole());
        $this->post(route('business.suppliers.restore', $archived))->assertSessionHasErrors('name');
    });

    it('lets two businesses use the same name', function () {
        addSupplier(supplierForm());
        $other = User::factory()->withTwoFactor()->create();
        createBusiness('Shop B', 'BYO1', $other);

        $this->actingAs($other)->post(route('business.suppliers.store'), supplierForm())->assertSessionHasNoErrors();
    });

    it('refuses what a supplier cannot hold', function (array $overrides, string $field) {
        addSupplier(supplierForm($overrides))->assertSessionHasErrors($field);
    })->with([
        'no name' => [['name' => ' '], 'name'],
        'a long name' => [['name' => str_repeat('a', 121)], 'name'],
        'a WhatsApp number that is not a mobile' => [['whatsapp' => '024 2700000'], 'whatsapp'],
        'a bad email' => [['email' => 'orders at bw'], 'email'],
        'terms over a year' => [['terms_days' => '400'], 'terms_days'],
        'terms that are not days' => [['terms_days' => '2.5'], 'terms_days'],
        'a currency the business does not take' => [['currency' => 'BWP'], 'currency'],
    ]);

    it('adds a supplier from the goods received form and goes back to it', function () {
        $this->from(route('business.stock.receipts.create'))
            ->post(route('business.suppliers.store'), supplierForm(['from_receipt' => true]))
            ->assertRedirect(route('business.stock.receipts.create'))
            ->assertInertiaFlash('created_supplier', ['id' => onlySupplier()->id, 'name' => 'Bulawayo Wholesalers', 'currency' => 'USD']);
    });
});

describe('the suppliers list', function () {
    it('lists active suppliers by name, searchable, with archived ones on request', function () {
        addSupplier(supplierForm(['name' => 'Zambezi Foods']));
        addSupplier(supplierForm(['name' => 'Bulawayo Wholesalers']));
        addSupplier(supplierForm(['name' => 'Old Mill']));
        $this->post(route('business.suppliers.archive', inBusiness($this->business, fn () => Supplier::query()->where('name', 'Old Mill')->sole())));

        $this->get(route('business.suppliers.index'))->assertInertia(fn (Assert $page) => $page
            ->component('business/suppliers/index')
            ->where('suppliers.0.name', 'Bulawayo Wholesalers')
            ->where('suppliers.0.whatsapp', '+263772123456')
            ->where('suppliers.0.terms_days', 30)
            ->where('suppliers.1.name', 'Zambezi Foods')
            ->has('suppliers', 2)
            ->where('pagination.total', 2)
            ->where('counts', ['active' => 2, 'archived' => 1])
        );

        $this->get(route('business.suppliers.index', ['status' => 'archived']))->assertInertia(fn (Assert $page) => $page
            ->has('suppliers', 1)->where('suppliers.0.name', 'Old Mill')->where('suppliers.0.archived', true));
        $this->get(route('business.suppliers.index', ['q' => 'zamb']))->assertInertia(fn (Assert $page) => $page
            ->has('suppliers', 1)->where('suppliers.0.name', 'Zambezi Foods'));
    });

    it('opens the form with the business\'s currencies', function () {
        addSupplier(supplierForm());

        $this->get(route('business.suppliers.create'))->assertInertia(fn (Assert $page) => $page
            ->component('business/suppliers/form')->where('supplier', null)->where('currencies', ['USD', 'ZWG', 'ZAR']));
        $this->get(route('business.suppliers.edit', onlySupplier()))->assertInertia(fn (Assert $page) => $page
            ->where('supplier.name', 'Bulawayo Wholesalers')->where('supplier.terms_days', '30')->where('supplier.whatsapp', '+263772123456'));
    });

    it('does not open another business\'s supplier', function () {
        addSupplier(supplierForm());
        $supplier = onlySupplier();
        $other = User::factory()->withTwoFactor()->create();
        createBusiness('Shop B', 'BYO1', $other);

        $this->actingAs($other)->get(route('business.suppliers.edit', $supplier))->assertNotFound();
        $this->actingAs($other)->post(route('business.suppliers.archive', $supplier))->assertNotFound();
    });

    it('says what happened in Activity', function () {
        addSupplier(supplierForm());
        $this->post(route('business.suppliers.archive', onlySupplier()));

        $summaries = array_column($this->get(route('business.activity', ['area' => 'suppliers']))->viewData('page')['props']['entries'], 'summary');

        expect($summaries)->toBe(['Archived the supplier Bulawayo Wholesalers', 'Added the supplier Bulawayo Wholesalers']);
    });
});

describe('who may keep suppliers', function () {
    it('lets someone who receives stock or manages products keep suppliers', function (Permission $permission) {
        $person = stockPerson($this->business, [$permission]);

        $this->actingAs($person)->get(route('business.suppliers.index'))->assertOk();
        $this->actingAs($person)->post(route('business.suppliers.store'), supplierForm())->assertRedirect();
    })->with([Permission::ReceiveStock, Permission::ManageCatalogue]);

    it('keeps out everyone else', function () {
        $person = stockPerson($this->business, [Permission::AdjustStock, Permission::ViewReports]);

        $this->actingAs($person)->get(route('business.suppliers.index'))->assertForbidden();
        $this->actingAs($person)->post(route('business.suppliers.store'), supplierForm())->assertForbidden();
    });

    it('needs the Inventory module', function () {
        $plan = plan('shop');
        $plan->forceFill(['modules' => ['core', 'selling']])->save();
        setLicence($this->business, ['plan_id' => $plan->id]);

        $this->get(route('business.suppliers.index'))->assertForbidden();
    });
});

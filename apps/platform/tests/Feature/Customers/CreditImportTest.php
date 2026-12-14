<?php

use App\Domain\Credit\Actions\UpdateCreditSettings;
use App\Domain\Credit\CreditTerms;
use App\Domain\Credit\Models\AccountEntry;
use App\Domain\Customers\Actions\ManageCustomers;
use App\Domain\Customers\Data\CustomerData;
use App\Domain\Customers\Models\Customer;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Brick\Money\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Stage 6 slice 3b, ADR 0033 part 10 (CRD-07, MIG-07): opening balances
| from the paper credit book as a CSV file, read like the product import
| (ADR 0022). Customers are found by mobile number; credit is turned on for
| those given a limit. Every row is checked first and nothing is saved
| unless every row is good, so a file can be fixed and uploaded again.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    [$this->rudo, $this->simba] = inBusiness($this->business, function () {
        $rudo = app(ManageCustomers::class)->create(new CustomerData('Rudo Chikwanha', '+263772123456'), true, null);
        app(UpdateCreditSettings::class)->handle($rudo, new CreditTerms(Money::ofMinor(5000, 'USD'), 30), null);
        $simba = app(ManageCustomers::class)->create(new CustomerData('Simba Ncube', '+263772000111'), true, null);

        return [$rudo->refresh(), $simba];
    });
    app(TenantContext::class)->forget();
    $this->actingAs($this->owner);
});

function importOpenings(string $csv): TestResponse
{
    return test()->post(route('business.credit-book.import.store'), [
        'file' => UploadedFile::fake()->createWithContent('book.csv', $csv),
    ]);
}

/**
 * @return list<array{customer: string, kind: string, amount: string, at: string, due: string|null}>
 */
function importedEntries(): array
{
    return inBusiness(test()->business, fn () => AccountEntry::query()->orderBy('occurred_at')->get()->map(fn (AccountEntry $e): array => [
        'customer' => Customer::query()->findOrFail($e->customer_id)->name,
        'kind' => $e->kind->value,
        'amount' => (string) Money::ofMinor($e->amount_minor, $e->currency),
        'at' => $e->occurred_at->toIso8601String(),
        'due' => $e->due_at?->toIso8601String(),
    ])->all());
}

describe('importing (CRD-07)', function () {
    it('brings in each customer\'s balance and turns credit on where a limit is given', function () {
        importOpenings("Phone,Name,Owed,Date,Currency,Limit,Days to pay\n+263772123456,Rudo,35.00,2026-11-01,,,\n0772000111,Simba,500.00,2026-10-15,ZWG,1000.00,14\n")
            ->assertRedirect(route('business.credit-book.index'))->assertSessionHasNoErrors();

        $simba = inBusiness($this->business, fn () => $this->simba->refresh());
        expect(importedEntries())->toBe([
            ['customer' => 'Simba Ncube', 'kind' => 'opening_balance', 'amount' => 'ZWG 500.00', 'at' => '2026-10-14T22:00:00+00:00', 'due' => '2026-10-28T22:00:00+00:00'],
            ['customer' => 'Rudo Chikwanha', 'kind' => 'opening_balance', 'amount' => 'USD 35.00', 'at' => '2026-10-31T22:00:00+00:00', 'due' => '2026-11-30T22:00:00+00:00'],
        ])->and([$simba->credit_enabled, $simba->credit_currency, $simba->credit_limit_minor, $simba->credit_terms_days])->toBe([true, 'ZWG', 100000, 14]);
    });

    it('reads headers whatever their case and dates left out as today', function () {
        importOpenings("phone , OWED\n+263772123456,12.50\n")->assertSessionHasNoErrors();

        expect(importedEntries()[0]['amount'])->toBe('USD 12.50')
            ->and(importedEntries()[0]['at'])->toBe(now('Africa/Harare')->startOfDay()->utc()->toIso8601String());
    });

    it('audits the import without personal details', function () {
        importOpenings("Phone,Owed,Currency,Limit\n+263772123456,35.00,,\n+263772000111,20.00,USD,50.00\n");

        $log = inBusiness($this->business, fn () => DB::table('audit_log')->where('action', 'credit.opening_imported')->get());
        expect($log)->toHaveCount(1)
            ->and(json_decode((string) $log[0]->after, true))->toEqual(['rows' => 2, 'credit_turned_on' => 1])
            ->and(inBusiness($this->business, fn () => DB::table('audit_log')->count()))->toBeGreaterThan(2)
            ->and(inBusiness($this->business, fn () => DB::table('audit_log')->get()->toJson()))->not->toContain('772123456');
    });
});

describe('a file with mistakes (MIG-07)', function () {
    it('saves nothing and names every bad row', function () {
        importOpenings(implode("\n", [
            'Phone,Owed,Date,Currency,Limit',
            '+263772123456,"35,00",,,',
            '+263772999999,10.00,,,',
            '+263772000111,10.00,,,',
            '+263772123456,10.00,,ZWG,',
            '+263772000111,10.00,2099-01-01,USD,50.00',
        ])."\n")->assertSessionHasErrors([
            'rows.2' => 'Row 2: enter what is owed as an amount above zero with a point, for example 35.00.',
            'rows.3' => 'Row 3: no customer has this mobile number. Add them first.',
            'rows.4' => 'Row 4: credit is off for Simba Ncube. Give a limit to turn it on.',
            'rows.5' => 'Row 5: the same customer as row 2.',
            'rows.6' => 'Row 6: the same customer as row 4.',
        ]);

        expect(importedEntries())->toBe([])
            ->and(inBusiness($this->business, fn () => $this->simba->refresh()->credit_currency))->toBeNull();
    });

    it('checks the currency, the date and a balance already brought in', function () {
        $this->post(route('business.customers.credit.opening', $this->rudo), ['amount' => '5.00', 'on' => '2026-11-01']);

        importOpenings("Phone,Owed,Date,Currency,Limit\n+263772123456,35.00,,,\n+263772000111,10.00,2099-01-01,USD,50.00\n")->assertSessionHasErrors([
            'rows.2' => 'Row 2: Rudo Chikwanha already has an opening balance. Put any difference right with an adjustment.',
            'rows.3' => 'Row 3: enter the date from the book, today or earlier, like 2026-11-01.',
        ]);
        importOpenings("Phone,Owed,Currency\n+263772123456,35.00,ZWG\n")->assertSessionHasErrors([
            'rows.2' => 'Row 2: Rudo Chikwanha\'s account is in USD.',
        ]);
    });

    it('refuses a file without the columns it needs, or with one it does not know', function () {
        importOpenings("Name,Owed\nRudo,35.00\n")->assertSessionHasErrors(['file' => 'The file needs a Phone column and an Owed column.']);
        importOpenings("Phone,Owed,Colour\n+263772123456,35.00,red\n")->assertSessionHasErrors(['file' => 'The file has a column this import does not know: Colour.']);
        importOpenings("Phone,Owed\n")->assertSessionHasErrors(['file' => 'The file has no rows.']);
    });

    it('finds only this business\'s customers', function () {
        $other = User::factory()->withTwoFactor()->create();
        $shop = createBusiness('Shop B', 'BYO1', $other);
        inBusiness($shop, fn () => app(ManageCustomers::class)->create(new CustomerData('Tendai', '+263772555555'), true, null));
        app(TenantContext::class)->forget();

        importOpenings("Phone,Owed\n+263772555555,35.00\n")->assertSessionHasErrors(['rows.2' => 'Row 2: no customer has this mobile number. Add them first.']);
    });
});

describe('the page', function () {
    it('offers a template to fill in', function () {
        $csv = $this->get(route('business.credit-book.import.template'))->assertOk()->streamedContent();

        expect(trim($csv))->toBe("Phone,Name,Owed,Date,Currency,Limit,\"Days to pay\"\n+263772123456,\"Rudo Chikwanha\",35.00,2026-11-01,USD,50.00,30");
    });

    it('is for people who manage credit', function () {
        $this->get(route('business.credit-book.import.index'))->assertOk();

        $this->actingAs(stockPerson($this->business, [Permission::ManageCustomers]));
        $this->get(route('business.credit-book.import.index'))->assertForbidden();
        importOpenings("Phone,Owed\n+263772123456,35.00\n")->assertForbidden();
    });
});

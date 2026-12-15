<?php

use App\Domain\Audit\ActivityFeed;
use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Cash\Models\CashMovement;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Permission;
use App\Domain\Identity\SystemRole;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
| EXP-01, SHF-03, ADR 0035: expenses in the back office. Recording one paid
| outside the till in any enabled currency at the day's stored rate, with a
| warning when it looks recorded already; recording an older till pay-out as
| an expense, once; reversing one, once; the private receipt photo; and who
| may do which, on a plan with Insights.
*/

beforeEach(function () {
    $this->travelTo('2026-11-27 18:00:00');
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Tendai Moyo']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->sole());
    $this->shopId = firstShop($this->business)->id;
    $this->shiftId = (string) Str::uuid7();
    $this->actingAs($this->owner);
});

function postExpense(array $data = []): TestResponse
{
    return test()->post(route('business.expenses.store'), [
        'key' => (string) Str::uuid7(),
        'store_id' => test()->shopId,
        'category' => 'rent',
        'currency' => 'USD',
        'amount' => '120.50',
        'method' => 'cash',
        'spent_on' => '2026-11-25',
        ...$data,
    ]);
}

/** A till pay-out, uploaded; leaves the owner signed in. Returns its id. */
function expensePayOut(array $event = []): string
{
    [, $token] = syncDevice(test()->business, 'P'.Str::upper(Str::random(3)));
    $items = cashEventItems('pay_out', ['amount_minor' => 700, 'note' => 'Bread for staff', ...$event]);
    upload([...shiftOpenItems(shiftId: (string) Str::uuid7()), ...$items], $token)->assertOk();
    app('auth')->forgetGuards();
    test()->actingAs(test()->owner);

    return $items[0]['id'];
}

describe('recording an expense', function () {
    it('stores it at the rate of the day it was paid, and moves no till cash', function () {
        expenseRate($this->business, 'ZWG', '25', '2026-11-20 08:00:00');
        expenseRate($this->business, 'ZWG', '30', '2026-11-26 08:00:00');

        postExpense(['currency' => 'ZWG', 'amount' => '500', 'category' => 'electricity', 'note' => ' Meter 12 '])
            ->assertSessionHasNoErrors()->assertRedirect(route('business.expenses.index'));

        expect(expenseRows($this->business))->toBe([['electricity', 50000, 'ZWG', '25.000000', '2026-11-25', false]]);
        inBusiness($this->business, function () {
            $expense = Expense::query()->sole();
            $entry = AuditLogEntry::query()->where('action', 'expense.recorded')->sole();

            expect($expense->note)->toBe('Meter 12')
                ->and($expense->store_id)->toBe($this->shopId)
                ->and($expense->membership_id)->toBe($this->ownerMembership->id)
                ->and(CashMovement::query()->count())->toBe(0)
                ->and($entry->after)->toEqual(['currency' => 'ZWG', 'amount_minor' => 50000, 'category' => 'electricity'])
                ->and(app(ActivityFeed::class)->rows(AuditLogEntry::query()->whereKey($entry->id)->get())[0])
                ->toMatchArray(['area' => 'expenses', 'summary' => 'Recorded an expense of ZWG 500.00: electricity']);
        });
    });

    it('uses today\'s rate for a day before the business had one', function () {
        expenseRate($this->business, 'ZWG', '30', '2026-11-26 08:00:00');
        postExpense(['currency' => 'ZWG'])->assertSessionHasNoErrors();

        expect(expenseRows($this->business)[0][3])->toBe('30.000000');
    });

    it('records one for the whole business', function () {
        postExpense(['store_id' => null])->assertSessionHasNoErrors();

        expect(inBusiness($this->business, fn () => Expense::query()->sole()->store_id))->toBeNull();
    });

    it('writes once for a repeated submit', function () {
        $key = (string) Str::uuid7();
        postExpense(['key' => $key])->assertSessionHasNoErrors();
        postExpense(['key' => $key])->assertSessionHasNoErrors();

        expect(expenseRows($this->business))->toHaveCount(1)
            ->and(inBusiness($this->business, fn () => AuditLogEntry::query()->where('action', 'expense.recorded')->count()))->toBe(1);
    });

    it('refuses what cannot be right, in plain words', function (array $data, string $field, string $message) {
        postExpense($data)->assertSessionHasErrors([$field => $message]);

        expect(expenseRows($this->business))->toBe([]);
    })->with([
        'nothing spent' => [['amount' => '0.00'], 'amount', 'Enter an amount above zero, such as 12.50.'],
        'below zero' => [['amount' => '-5'], 'amount', 'Enter an amount above zero, such as 12.50.'],
        'a third decimal' => [['amount' => '1.005'], 'amount', 'Enter an amount above zero, such as 12.50.'],
        'a day to come' => [['spent_on' => '2026-11-28'], 'spent_on', 'Choose today or an earlier day.'],
        'an unknown category' => [['category' => 'stock'], 'category', 'Choose what it was for.'],
        'other without a note' => [['category' => 'other'], 'note', 'Say what it was for.'],
        'a currency not used' => [['currency' => 'GBP'], 'currency', 'Choose a currency you use.'],
        'a currency with no rate' => [['currency' => 'ZWG'], 'currency', 'There is no exchange rate for ZWG. Set one under Settings first.'],
        'on account' => [['method' => 'account'], 'method', 'Choose how it was paid.'],
        'no such shop' => [['store_id' => '01930000-0000-7000-8000-000000000000'], 'store_id', 'Choose one of your shops.'],
    ]);

    it('refuses another business\'s shop', function () {
        $other = createBusiness('Shop B', 'HRE2', User::factory()->withTwoFactor()->create());

        postExpense(['store_id' => firstShop($other)->id])->assertSessionHasErrors('store_id');
    });
});

describe('the duplicate warning', function () {
    it('warns about the same amount within a day, and saves it when told to', function () {
        postExpense()->assertSessionHasNoErrors();
        postExpense(['spent_on' => '2026-11-26', 'category' => 'wages'])
            ->assertSessionHasErrors(['duplicate' => 'USD 120.50 for rent was already recorded for 25 Nov 2026. Check that this is another expense.']);
        expect(expenseRows($this->business))->toHaveCount(1);

        postExpense(['spent_on' => '2026-11-26', 'category' => 'wages', 'confirmed' => '1'])->assertSessionHasNoErrors();
        expect(expenseRows($this->business))->toHaveCount(2);
    });

    it('does not warn about another amount, currency or day', function (array $data) {
        expenseRate($this->business, 'ZWG', '25', '2026-11-01 08:00:00');
        postExpense()->assertSessionHasNoErrors();
        postExpense($data)->assertSessionHasNoErrors();
    })->with([[['amount' => '120.51']], [['currency' => 'ZWG']], [['spent_on' => '2026-11-27']], [['spent_on' => '2026-11-23']]]);

    it('does not warn about an expense that was reversed', function () {
        postExpense();
        $id = inBusiness($this->business, fn () => Expense::query()->sole()->id);
        $this->post(route('business.expenses.reverse', $id), ['reason' => 'Wrong shop']);

        postExpense()->assertSessionHasNoErrors();
    });

    it('warns in the office about one already paid at the till', function () {
        expensePayOut(['reason' => 'expense', 'expense_category' => 'transport', 'rate' => '1', 'amount_minor' => 12050]);

        postExpense(['spent_on' => '2026-11-27'])->assertSessionHasErrors('duplicate');
    });
});

describe('recording a till pay-out as an expense', function () {
    it('records it once, on the pay-out\'s day, without moving cash again', function () {
        $event = expensePayOut();

        $this->get(route('business.expenses.index'))->assertInertia(fn (Assert $page) => $page
            ->where('pay_outs.count', 1)
            ->where('pay_outs.data.0.id', $event)
            ->where('pay_outs.data.0.amount', '7.00')
            ->where('pay_outs.data.0.note', 'Bread for staff'));

        $this->post(route('business.expenses.pay-out', $event), ['category' => 'wages'])->assertSessionHasNoErrors();
        $this->post(route('business.expenses.pay-out', $event), ['category' => 'rent'])->assertSessionHasNoErrors();

        expect(expenseRows($this->business))->toBe([['wages', 700, 'USD', '1.000000', '2026-11-27', false]])
            ->and(inBusiness($this->business, fn () => CashMovement::query()->count()))->toBe(1)
            ->and(inBusiness($this->business, fn () => AuditLogEntry::query()->where('action', 'expense.recorded')->count()))->toBe(1);

        $this->get(route('business.expenses.index'))->assertInertia(fn (Assert $page) => $page->where('pay_outs.count', 0));
    });

    it('never offers or takes money that is not spending', function (string $reason) {
        $event = expensePayOut(['reason' => $reason]);

        $this->get(route('business.expenses.index'))->assertInertia(fn (Assert $page) => $page->where('pay_outs.count', 0));
        $this->post(route('business.expenses.pay-out', $event), ['category' => 'rent'])
            ->assertSessionHasErrors(['category' => 'This pay-out cannot be recorded as an expense.']);

        expect(expenseRows($this->business))->toBe([]);
    })->with(['owner_withdrawal', 'bank_deposit', 'stock_purchase']);

    it('warns when it looks typed in already', function () {
        postExpense(['amount' => '7.00', 'spent_on' => '2026-11-27'])->assertSessionHasNoErrors();
        $event = expensePayOut();

        $this->post(route('business.expenses.pay-out', $event), ['category' => 'rent'])->assertSessionHasErrors('duplicate');
        $this->post(route('business.expenses.pay-out', $event), ['category' => 'rent', 'confirmed' => '1'])->assertSessionHasNoErrors();
        expect(expenseRows($this->business))->toHaveCount(2);
    });

    it('does not find another business\'s pay-out', function () {
        $event = expensePayOut();
        $stranger = User::factory()->withTwoFactor()->create();
        createBusiness('Shop B', 'HRE2', $stranger);
        app('auth')->forgetGuards();

        $this->actingAs($stranger)->post(route('business.expenses.pay-out', $event), ['category' => 'rent'])->assertNotFound();
    });
});

describe('reversing', function () {
    it('undoes it at the same rate on the same day, once, whoever asks', function () {
        expenseRate($this->business, 'ZWG', '25', '2026-11-20 08:00:00');
        postExpense(['currency' => 'ZWG', 'amount' => '500']);
        expenseRate($this->business, 'ZWG', '30', '2026-11-26 08:00:00');
        $id = inBusiness($this->business, fn () => Expense::query()->sole()->id);

        $this->post(route('business.expenses.reverse', $id), ['reason' => 'Typed twice'])->assertSessionHasNoErrors();
        $this->post(route('business.expenses.reverse', $id), ['reason' => 'Me too'])->assertSessionHasNoErrors();

        expect(expenseRows($this->business))->toEqualCanonicalizing([
            ['rent', 50000, 'ZWG', '25.000000', '2026-11-25', false],
            ['rent', -50000, 'ZWG', '25.000000', '2026-11-25', true],
        ])->and(inBusiness($this->business, fn () => AuditLogEntry::query()->where('action', 'expense.reversed')->count()))->toBe(1)
            ->and(inBusiness($this->business, fn () => CashMovement::query()->count()))->toBe(0);

        $this->get(route('business.expenses.index'))->assertInertia(fn (Assert $page) => $page
            ->has('expenses.data', 1)
            ->where('expenses.data.0.reversed', true)
            ->where('expenses.data.0.reversed_note', 'Typed twice')
            ->where('total.amount', '0.00'));
    });

    it('needs a reason and never reverses a reversal', function () {
        postExpense();
        $id = inBusiness($this->business, fn () => Expense::query()->sole()->id);
        $this->post(route('business.expenses.reverse', $id), [])->assertSessionHasErrors(['reason' => 'Say why you are reversing it.']);
        $this->post(route('business.expenses.reverse', $id), ['reason' => 'Wrong']);
        $reversal = inBusiness($this->business, fn () => Expense::query()->whereNotNull('reverses_id')->sole()->id);

        $this->post(route('business.expenses.reverse', $reversal), ['reason' => 'Undo'])->assertSessionHasErrors('reason');
        expect(expenseRows($this->business))->toHaveCount(2);
    });
});

describe('the list', function () {
    it('filters by shop, category and day, with the total at stored rates', function () {
        expenseRate($this->business, 'ZWG', '25', '2026-11-01 08:00:00');
        postExpense(['amount' => '10']);
        postExpense(['amount' => '250', 'currency' => 'ZWG', 'category' => 'transport', 'spent_on' => '2026-11-26']);
        postExpense(['amount' => '3', 'store_id' => null]);
        $list = fn (array $query) => $this->get(route('business.expenses.index', $query))->assertOk();

        $list([])->assertInertia(fn (Assert $page) => $page->component('business/expenses/index')
            ->has('expenses.data', 3)
            ->where('expenses.data.0.category', 'Transport')
            ->where('expenses.data.0.rate', '25')
            ->where('total', ['currency' => 'USD', 'amount' => '23.00']));
        $list(['store' => 'business'])->assertInertia(fn (Assert $page) => $page->has('expenses.data', 1)->where('total.amount', '3.00'));
        $list(['store' => $this->shopId])->assertInertia(fn (Assert $page) => $page->has('expenses.data', 2)->where('total.amount', '20.00'));
        $list(['category' => 'transport'])->assertInertia(fn (Assert $page) => $page->has('expenses.data', 1)->where('total.amount', '10.00'));
        $list(['from' => '2026-11-26', 'to' => '2026-11-26'])->assertInertia(fn (Assert $page) => $page->has('expenses.data', 1));
    });
});

describe('the receipt photo', function () {
    beforeEach(fn () => Storage::fake('local'));

    it('keeps it on the private disk as WebP and serves it through the back office', function () {
        postExpense(['photo' => UploadedFile::fake()->image('receipt.jpg', 2000, 3000)])->assertSessionHasNoErrors();
        $expense = inBusiness($this->business, fn () => Expense::query()->sole());

        expect($expense->photo_path)->toBe("expense-receipts/{$this->business->id}/{$expense->id}.webp");
        Storage::disk('local')->assertExists($expense->photo_path);
        $bytes = Storage::disk('local')->get($expense->photo_path);
        expect(getimagesizefromstring($bytes)[1])->toBe(1600)
            ->and(config('filesystems.disks.'.config('pos.receipts.disk').'.visibility'))->not->toBe('public');

        $this->get(route('business.expenses.photo', $expense->id))->assertOk()->assertHeader('Content-Type', 'image/webp');
    });

    it('refuses anything but a photo, and keeps no file', function () {
        postExpense(['photo' => UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf')])
            ->assertSessionHasErrors(['photo' => 'Choose a JPEG, PNG or WebP photo.']);

        expect(Storage::disk('local')->allFiles("expense-receipts/{$this->business->id}"))->toBe([]);
    });

    it('is not found without a photo or from another business', function () {
        postExpense();
        $plain = inBusiness($this->business, fn () => Expense::query()->sole()->id);
        $this->get(route('business.expenses.photo', $plain))->assertNotFound();

        postExpense(['amount' => '9', 'photo' => UploadedFile::fake()->image('r.png', 50, 50)]);
        $withPhoto = inBusiness($this->business, fn () => Expense::query()->whereNotNull('photo_path')->sole()->id);
        $stranger = User::factory()->withTwoFactor()->create();
        createBusiness('Shop B', 'HRE2', $stranger);
        $this->actingAs($stranger)->get(route('business.expenses.photo', $withPhoto))->assertNotFound();
    });
});

describe('who may (ADR 0035)', function () {
    it('gives the new right to Owner and Manager only', function () {
        $having = array_values(array_filter(SystemRole::cases(), fn (SystemRole $role): bool => in_array(Permission::ManageExpenses, $role->permissions(), true)));

        expect($having)->toBe([SystemRole::Owner, SystemRole::Manager]);
    });

    it('rolls back and forward, giving the right to the Owner and Manager roles of older businesses', function () {
        $migration = require database_path('migrations/2026_12_30_000001_create_expenses.php');
        $migration->down();
        expect(Schema::hasTable('expenses'))->toBeFalse()->and(Schema::hasColumn('cash_events', 'expense_category'))->toBeFalse();
        // As the roles were stored before this release.
        inBusiness($this->business, fn () => DB::statement("UPDATE roles SET permissions = permissions - 'expenses.manage'"));

        $migration->up();

        $having = inBusiness($this->business, fn () => Role::query()->orderBy('key')->get()->filter(fn (Role $r): bool => $r->grants(Permission::ManageExpenses))->pluck('key')->values()->all());
        expect($having)->toBe([SystemRole::Manager, SystemRole::Owner])->and(Schema::hasTable('expenses'))->toBeTrue();
    });

    it('lets people who read reports look, and only those with the right record', function () {
        postExpense();
        $id = inBusiness($this->business, fn () => Expense::query()->sole()->id);

        $this->actingAs(stockPerson($this->business, [Permission::ViewReports]));
        $this->get(route('business.expenses.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('can_manage', false)->where('pay_outs', null));
        $this->get(route('business.expenses.create'))->assertForbidden();
        postExpense()->assertForbidden();
        $this->post(route('business.expenses.reverse', $id), ['reason' => 'x'])->assertForbidden();
        $this->post(route('business.expenses.pay-out', $id), ['category' => 'rent'])->assertForbidden();

        $this->actingAs(stockPerson($this->business, [Permission::ManageExpenses], 'Chipo Dube'));
        $this->get(route('business.expenses.create'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('business/expenses/create')->has('categories', 7)->where('today', '2026-11-27'));

        $this->actingAs(stockPerson($this->business, [Permission::ViewCostPrices], 'Farai Ncube'));
        $this->get(route('business.expenses.index'))->assertForbidden();
        $this->get(route('business.expenses.photo', $id))->assertForbidden();
    });

    it('needs a plan with Insights', function (string $plan) {
        setLicence($this->business, ['plan_id' => plan($plan)->id]);

        $this->get(route('business.expenses.index'))->assertForbidden();
        postExpense()->assertForbidden();
        $this->get(route('business.profit'))->assertForbidden();
    })->with(['free', 'stock_only']);

    it('hides the right from the roles page without Insights', function () {
        $hasRight = fn ($groups): bool => collect($groups)->flatMap(fn ($g) => $g['permissions'])->pluck('value')->contains('expenses.manage');

        $this->get(route('business.roles.index'))->assertInertia(fn (Assert $page) => $page->where('permissionGroups', fn ($g) => $hasRight($g)));
        setLicence($this->business, ['plan_id' => plan('free')->id]);
        $this->get(route('business.roles.index'))->assertInertia(fn (Assert $page) => $page->where('permissionGroups', fn ($g) => ! $hasRight($g)));
    });
});

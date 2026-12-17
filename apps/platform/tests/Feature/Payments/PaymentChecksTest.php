<?php

use App\Domain\Audit\ActivityFeed;
use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Permission;
use App\Domain\Identity\SystemRole;
use App\Domain\Payments\Models\PaymentMethod;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
| PAY-10, PAY-11, LPV-06, SHF-09, ADR 0036 slice 1: checking electronic
| payments by hand. Which payments are listed, accepting one, marking one
| not received, undoing either; references used more than once; who may; and
| that the sale itself never changes.
*/

beforeEach(function () {
    $this->travelTo('2026-11-27 18:00:00');
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Tendai Moyo']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->sole());
    [$this->device, $this->token] = syncDevice($this->business);
    turnOnPaymentChecks($this->business);
    $this->tenderId = (string) Str::uuid7();
    $this->actingAs($this->owner);
});

/** Uploads, then goes back to the back office as the owner. */
function uploadPayments(array $items): void
{
    upload($items)->assertOk();
    app('auth')->forgetGuards();
    test()->actingAs(test()->owner);
}

function decidePayment(string $tender, string $what, array $data = []): TestResponse
{
    return test()->post(route('business.payment-checks.'.$what, $tender), ['reason' => 'Seen on the merchant phone', ...$data]);
}

function checkInForce(string $tender): ?string
{
    return inBusiness(test()->business, fn () => DB::table('payment_check_states')->where('tender_id', $tender)->value('check_id'));
}

/** @return list<string> */
function listedPayments(array $query = []): array
{
    return array_column(test()->get(route('business.payment-checks.index', $query))->assertOk()->viewData('page')['props']['payments']['data'], 'id');
}

describe('the list', function () {
    it('shows the payments of checked methods only, from sales and on account, with totals', function () {
        $onAccount = (string) Str::uuid7();
        uploadPayments([
            ...electronicSale('MP1', tender: ['id' => $this->tenderId]),
            ...electronicSale('SLIP1', tender: ['method' => 'card']),
            ...saleItems(sale: ['receipt_number' => 'HRE1-POS1-000009']),
            electronicAccountPayment('MP2', ['id' => $onAccount]),
            electronicAccountPayment(null, ['method' => 'cash']),
        ]);

        expect(listedPayments())->toBe([$onAccount, $this->tenderId]);

        $this->get(route('business.payment-checks.index'))->assertInertia(fn (Assert $page) => $page
            ->component('business/payment-checks/index')
            ->where('payments.data.1.method', 'EcoCash')
            ->where('payments.data.1.amount', '9.50')
            ->where('payments.data.1.currency', 'USD')
            ->where('payments.data.1.reference', 'MP1')
            ->where('payments.data.1.by', 'Tendai Moyo')
            ->where('payments.data.1.at', '2026-11-27 10:15')
            ->where('payments.data.1.result', 'unverified')
            ->where('payments.data.0.receipt', null)
            ->where('totals', [[
                'method' => 'EcoCash', 'currency' => 'USD', 'taken' => '16.50', 'accepted' => '0.00',
                'not_received' => '0.00', 'unverified' => '16.50', 'unverified_count' => 2,
            ]])
            ->where('cashiers', [['name' => 'Tendai Moyo', 'currency' => 'USD', 'amount' => '16.50', 'count' => 2]]));
    });

    it('lists a voided sale\'s payment apart and keeps it out of the totals', function () {
        $this->saleId = (string) Str::uuid7();
        uploadPayments([...electronicSale('MP1', ['id' => $this->saleId], ['id' => $this->tenderId]), ...voidItems()]);

        expect(listedPayments(['status' => 'unverified']))->toBe([])
            ->and(listedPayments(['status' => 'voided']))->toBe([$this->tenderId]);
        $this->get(route('business.payment-checks.index'))
            ->assertInertia(fn (Assert $page) => $page->where('totals', [])->where('cashiers', [])->where('payments.data.0.voided', true));
    });

    it('adds a method\'s payments when checking it is switched on, and keeps the choice when a form does not send it', function () {
        uploadPayments(electronicSale('SLIP1', tender: ['id' => $this->tenderId, 'method' => 'card']));
        expect(listedPayments())->toBe([]);
        $card = inBusiness($this->business, fn () => PaymentMethod::query()->where('key', 'card')->sole());
        $save = fn (array $data) => $this->put(route('business.payment-methods.update', $card), ['enabled' => true, 'currencies' => ['USD'], 'needs_reference' => true, ...$data])->assertSessionHasNoErrors();

        $save(['checked' => true]);
        expect(listedPayments())->toBe([$this->tenderId])
            ->and(audited($this->business, 'payment_method.updated')->after)->toHaveKey('checked', true);

        $save([]);
        expect(listedPayments())->toBe([$this->tenderId]);
    });

    it('never checks cash, account or store credit', function () {
        $cash = inBusiness($this->business, fn () => PaymentMethod::query()->where('key', 'cash')->sole());
        $this->put(route('business.payment-methods.update', $cash), ['enabled' => true, 'currencies' => ['USD'], 'needs_reference' => false, 'checked' => true])->assertSessionHasNoErrors();

        expect(inBusiness($this->business, fn () => $cash->refresh()->checked))->toBeFalse();
    });

    it('filters by status, method, cashier, shop and the Harare day of the sale, not of the sync', function () {
        $rudo = addMember($this->business, User::factory()->create(['name' => 'Rudo Banda']));
        $late = (string) Str::uuid7();
        $items = array_map(fn (array $i): array => [...$i, 'device_ts' => '2026-11-20T00:30:00+02:00'], electronicSale('OLD', ['cashier_membership_id' => $rudo->id], ['id' => $late]));
        uploadPayments([...electronicSale('MP1', tender: ['id' => $this->tenderId]), ...$items]);
        decidePayment($this->tenderId, 'accept')->assertSessionHasNoErrors();
        $ecocash = inBusiness($this->business, fn () => PaymentMethod::query()->where('key', 'ecocash')->sole());

        expect(listedPayments(['status' => 'unverified']))->toBe([$late])
            ->and(listedPayments(['status' => 'accepted']))->toBe([$this->tenderId])
            ->and(listedPayments(['status' => 'not_received']))->toBe([])
            ->and(listedPayments(['from' => '2026-11-20', 'to' => '2026-11-20']))->toBe([$late])
            ->and(listedPayments(['to' => '2026-11-19']))->toBe([])
            ->and(listedPayments(['cashier' => $rudo->id]))->toBe([$late])
            ->and(listedPayments(['method' => $ecocash->id]))->toHaveCount(2)
            ->and(listedPayments(['store' => firstShop($this->business)->id]))->toHaveCount(2)
            ->and(listedPayments(['store' => (string) Str::uuid7()]))->toBe([]);
        $this->get(route('business.payment-checks.index', ['status' => 'maybe']))->assertSessionHasErrors('status');
    });

    it('downloads the list as CSV, keeping a formula as text', function () {
        uploadPayments(electronicSale('=1+1', ['receipt_number' => 'HRE1-POS1-000077']));

        $csv = $this->get(route('business.payment-checks.export'))->assertOk()->streamedContent();
        $rows = array_map(fn (string $line): array => str_getcsv($line, ',', '"', ''), array_values(array_filter(explode("\n", $csv))));

        expect($rows)->toBe([
            ['Taken', 'Shop', 'Cashier', 'Receipt', 'Method', 'Reference', 'Currency', 'Amount', 'Result', 'Sale voided', 'Reference used more than once', 'Checked by', 'Reason'],
            ['2026-11-27 10:15', 'Main shop', 'Tendai Moyo', 'HRE1-POS1-000077', 'EcoCash', "'=1+1", 'USD', '9.50', 'Not checked yet', 'No', 'No', '', ''],
        ]);
    });

    it('names the shops whose tills have still to sync', function () {
        uploadPayments(electronicSale('MP1'));
        $this->travel(3)->days();

        $this->get(route('business.payment-checks.index'))->assertInertia(fn (Assert $page) => $page->where('not_synced', ['Main shop']));
    });
});

describe('references used more than once', function () {
    it('finds the same reference however it was typed, on one method', function () {
        $again = (string) Str::uuid7();
        $onAccount = (string) Str::uuid7();
        uploadPayments([
            ...electronicSale('MP25.1127-A1', ['receipt_number' => 'R-1'], ['id' => $this->tenderId]),
            ...electronicSale('mp25 1127 a1', ['receipt_number' => 'R-2'], ['id' => $again]),
            electronicAccountPayment('MP251127A1', ['id' => $onAccount]),
            ...electronicSale('MP251127A1', tender: ['method' => 'onemoney']),
            ...electronicSale('OTHER'),
            ...electronicSale(null),
            ...electronicSale('-'),
            ...electronicSale('.'),
        ]);

        expect(reusedTenders($this->business))->toBe(collect([$this->tenderId, $again, $onAccount])->sort()->values()->all())
            ->and(listedPayments(['status' => 'reused']))->toHaveCount(3);
        $this->get(route('business.payment-checks.show', $this->tenderId))->assertInertia(fn (Assert $page) => $page
            ->component('business/payment-checks/show')
            ->where('payment.reused', true)
            ->has('same_reference', 2)
            ->where('same_reference', fn ($rows): bool => collect($rows)->pluck('receipt')->contains('R-2') && collect($rows)->pluck('by')->unique()->all() === ['Tendai Moyo']));
    });

    it('does not flag a sale voided and rung up again with the same reference', function () {
        $this->saleId = (string) Str::uuid7();
        uploadPayments([...electronicSale('MP1', ['id' => $this->saleId]), ...voidItems(), ...electronicSale('MP1')]);

        expect(reusedTenders($this->business))->toBe([]);
    });
});

describe('deciding', function () {
    it('accepts a payment with a reason, audits it, and changes nothing on the sale', function () {
        uploadPayments(electronicSale('MP1', ['receipt_number' => 'HRE1-POS1-000005'], ['id' => $this->tenderId, 'fee_minor' => 10]));
        $rows = fn () => inBusiness($this->business, fn () => [DB::table('sales')->get()->all(), DB::table('sale_tenders')->get()->all(), DB::table('sale_flags')->count()]);
        $before = $rows();

        decidePayment($this->tenderId, 'accept', ['reason' => ' Seen on the phone '])->assertSessionHasNoErrors();

        expect(paymentResult($this->business, $this->tenderId))->toBe('accepted')
            ->and(paymentDecisions($this->business))->toBe([['accepted', 'Seen on the phone']])
            ->and($rows())->toEqual($before);
        inBusiness($this->business, function () {
            $entry = AuditLogEntry::query()->where('action', 'payment_check.accepted')->sole();

            expect($entry->after)->toEqual(['method' => 'ecocash', 'currency' => 'USD', 'amount_minor' => 950, 'receipt' => 'HRE1-POS1-000005'])
                ->and(app(ActivityFeed::class)->rows(AuditLogEntry::query()->whereKey($entry->id)->get())[0])
                ->toMatchArray(['area' => 'money', 'summary' => 'Accepted a payment of USD 9.50 by EcoCash, receipt HRE1-POS1-000005']);
        });
        $this->get(route('business.payment-checks.index'))->assertInertia(fn (Assert $page) => $page
            ->where('totals.0.accepted', '9.50')->where('totals.0.unverified', '0.00')
            ->where('payments.data.0.decided_by', 'Tendai Moyo')->where('payments.data.0.reason', 'Seen on the phone'));
    });

    it('marks a payment on account not received', function () {
        uploadPayments([electronicAccountPayment('MP9', ['id' => $this->tenderId])]);

        decidePayment($this->tenderId, 'not-received', ['reason' => 'Not on the phone'])->assertSessionHasNoErrors();

        expect(paymentResult($this->business, $this->tenderId))->toBe('not_received');
        inBusiness($this->business, fn () => expect(app(ActivityFeed::class)->rows(AuditLogEntry::query()->where('action', 'payment_check.not_received')->get())[0]['summary'])
            ->toBe('Marked a payment of USD 7.00 by EcoCash as not received, paid on account'));
    });

    it('undoes a decision with a new row, and it can be decided again', function () {
        uploadPayments(electronicSale('MP1', tender: ['id' => $this->tenderId]));
        decidePayment($this->tenderId, 'accept');

        decidePayment($this->tenderId, 'undo', ['check' => checkInForce($this->tenderId), 'reason' => 'Wrong one'])->assertSessionHasNoErrors();
        expect(paymentResult($this->business, $this->tenderId))->toBeNull();

        decidePayment($this->tenderId, 'not-received', ['reason' => 'Never came'])->assertSessionHasNoErrors();
        expect(paymentResult($this->business, $this->tenderId))->toBe('not_received')
            ->and(paymentDecisions($this->business))->toBe([['accepted', 'Seen on the merchant phone'], ['undone', 'Wrong one'], ['not_received', 'Never came']]);
        $this->get(route('business.payment-checks.show', $this->tenderId))->assertInertia(fn (Assert $page) => $page
            ->has('history', 3)->where('history.0.result', 'not_received')->where('history.0.by', 'Tendai Moyo'));
    });

    it('writes once for a repeated submit', function () {
        uploadPayments(electronicSale('MP1', tender: ['id' => $this->tenderId]));
        decidePayment($this->tenderId, 'accept')->assertSessionHasNoErrors();
        decidePayment($this->tenderId, 'accept')->assertSessionHasNoErrors();
        $check = checkInForce($this->tenderId);
        decidePayment($this->tenderId, 'undo', ['check' => $check])->assertSessionHasNoErrors();
        decidePayment($this->tenderId, 'undo', ['check' => $check])->assertSessionHasNoErrors();

        expect(paymentDecisions($this->business))->toHaveCount(2)
            ->and(inBusiness($this->business, fn () => AuditLogEntry::query()->where('action', 'like', 'payment_check.%')->count()))->toBe(2);
    });

    it('keeps the first of two people\'s decisions and tells the second who decided', function () {
        uploadPayments(electronicSale('MP1', tender: ['id' => $this->tenderId]));
        decidePayment($this->tenderId, 'accept');
        $first = checkInForce($this->tenderId);
        $rudo = stockPerson($this->business, [Permission::ReconcilePayments]);

        $this->actingAs($rudo);
        decidePayment($this->tenderId, 'not-received')->assertSessionHasErrors(['reason' => 'Tendai Moyo already decided this payment: Accepted. Look at it again.']);
        expect(paymentResult($this->business, $this->tenderId))->toBe('accepted');

        // The owner undoes and decides again; the second person's page is out of date.
        $this->actingAs($this->owner);
        decidePayment($this->tenderId, 'undo', ['check' => $first]);
        decidePayment($this->tenderId, 'not-received');
        $this->actingAs($rudo);
        decidePayment($this->tenderId, 'undo', ['check' => $first])->assertSessionHasErrors(['reason' => 'This decision was already changed. Look at the payment again.']);
        expect(paymentResult($this->business, $this->tenderId))->toBe('not_received');
    });

    it('needs a reason', function (string $what) {
        uploadPayments(electronicSale('MP1', tender: ['id' => $this->tenderId]));

        decidePayment($this->tenderId, $what, ['reason' => '  ', 'check' => (string) Str::uuid7()])->assertSessionHasErrors('reason');
        expect(paymentDecisions($this->business))->toBe([]);
    })->with(['accept', 'not-received', 'undo']);

    it('lets nobody but an owner accept, or undo a decision on, a payment they took themselves', function () {
        $rudo = stockPerson($this->business, [Permission::ReconcilePayments]);
        $member = inBusiness($this->business, fn () => Membership::query()->where('user_id', $rudo->id)->sole());
        $ownersOwn = (string) Str::uuid7();
        uploadPayments([
            ...electronicSale('MP1', ['cashier_membership_id' => $member->id], ['id' => $this->tenderId]),
            ...electronicSale('MP2', tender: ['id' => $ownersOwn]),
        ]);
        $message = ['reason' => 'You took this payment yourself. Ask someone else to check it.'];

        $this->actingAs($rudo);
        decidePayment($this->tenderId, 'accept')->assertSessionHasErrors($message);
        decidePayment($this->tenderId, 'not-received')->assertSessionHasNoErrors();
        decidePayment($this->tenderId, 'undo', ['check' => checkInForce($this->tenderId)])->assertSessionHasErrors($message);
        expect(paymentResult($this->business, $this->tenderId))->toBe('not_received');

        $this->actingAs($this->owner);
        decidePayment($ownersOwn, 'accept')->assertSessionHasNoErrors();
    });
});

describe('who may', function () {
    it('gives the right to Owner, Manager and Accountant', function () {
        $having = array_values(array_filter(SystemRole::cases(), fn (SystemRole $role): bool => in_array(Permission::ReconcilePayments, $role->permissions(), true)));

        expect($having)->toBe([SystemRole::Owner, SystemRole::Manager, SystemRole::Accountant]);
    });

    it('refuses people without the right, plans without Payments, and a flag that is off', function (string $case) {
        uploadPayments(electronicSale('MP1', tender: ['id' => $this->tenderId]));
        match ($case) {
            'no right' => $this->actingAs(stockPerson($this->business, [Permission::ViewReports])),
            'plan' => setLicence($this->business, ['plan_id' => plan('free')->id]),
            'flag' => turnOnPaymentChecks($this->business, false),
        };

        $this->get(route('business.payment-checks.index'))->assertForbidden();
        $this->get(route('business.payment-checks.export'))->assertForbidden();
        $this->get(route('business.payment-checks.show', $this->tenderId))->assertForbidden();
        decidePayment($this->tenderId, 'accept')->assertForbidden();
        decidePayment($this->tenderId, 'not-received')->assertForbidden();
        decidePayment($this->tenderId, 'undo', ['check' => (string) Str::uuid7()])->assertForbidden();
        expect($this->get(route('business.notifications'))->json('notices.*.key'))->not->toContain('payments-old', 'payments-reused');
    })->with(['no right', 'plan', 'flag']);

    it('tells the pages whether the feature is on', function () {
        $features = fn (): array => $this->get(route('dashboard'))->viewData('page')['props']['auth']['features'];
        expect($features())->toBe(['payment_checks']);

        turnOnPaymentChecks($this->business, false);
        expect($features())->toBe([]);
    });

    it('rolls back and forward, giving older businesses the right and the checked methods', function () {
        $migration = require database_path('migrations/2026_12_31_000001_create_payment_checks.php');
        $migration->down();
        expect(Schema::hasTable('payment_checks'))->toBeFalse()->and(Schema::hasColumn('payment_methods', 'checked'))->toBeFalse();
        inBusiness($this->business, fn () => DB::statement("UPDATE roles SET permissions = permissions - 'payments.reconcile'"));

        $migration->up();

        inBusiness($this->business, function () {
            expect(Role::query()->orderBy('key')->get()->filter(fn (Role $r): bool => $r->grants(Permission::ReconcilePayments))->pluck('key')->values()->all())
                ->toBe([SystemRole::Accountant, SystemRole::Manager, SystemRole::Owner])
                ->and(DB::table('payment_methods')->where('checked', true)->orderBy('key')->pluck('key')->all())->toBe(['ecocash', 'onemoney']);
        });
    });
});

describe('tenancy and the ledger (ADR 0003, ADR 0004)', function () {
    beforeEach(function () {
        uploadPayments(electronicSale('MP1', tender: ['id' => $this->tenderId]));
        decidePayment($this->tenderId, 'accept')->assertSessionHasNoErrors();
        $this->stranger = User::factory()->withTwoFactor()->create();
        $this->other = createBusiness('Shop B', 'HRE2', $this->stranger);
        turnOnPaymentChecks($this->other);
    });

    it('hides payments and checks from another business', function () {
        $this->actingAs($this->stranger);
        expect(listedPayments())->toBe([]);
        $this->get(route('business.payment-checks.show', $this->tenderId))->assertNotFound();
        decidePayment($this->tenderId, 'accept')->assertNotFound();
        decidePayment($this->tenderId, 'undo', ['check' => (string) Str::uuid7()])->assertNotFound();
        expect(inBusiness($this->other, fn () => [DB::table('payment_checks')->count(), DB::table('payment_check_states')->count()]))->toBe([0, 0]);
    });

    it('refuses writes into another business', function (string $table, array $extra) {
        inBusiness($this->other, fn () => DB::transaction(fn () => DB::table($table)->insert([
            'id' => (string) Str::uuid7(), 'business_id' => $this->business->id, 'tender_type' => 'sale', 'tender_id' => (string) Str::uuid7(), 'result' => 'accepted', ...$extra,
        ])));
    })->with([
        'checks' => ['payment_checks', ['reason' => 'x']],
        'states' => ['payment_check_states', ['check_id' => '01a27dba-5bce-72e1-a5df-06a8dd575b68']],
    ])->throws(QueryException::class, 'row-level security');

    it('never changes or removes a decision', function (string $change) {
        inBusiness($this->business, fn () => DB::transaction(fn () => $change === 'delete' ? DB::table('payment_checks')->delete() : DB::table('payment_checks')->update(['reason' => 'x'])));
    })->with(['delete', 'update'])->throws(QueryException::class, 'append-only');
});

describe('the shift summary and the bell', function () {
    it('splits a checked method into accepted, not received and not checked, and leaves others as they were', function () {
        $this->shiftId = (string) Str::uuid7();
        $refused = (string) Str::uuid7();
        $sale = fn (string $ref, array $tender = []): array => electronicSale($ref, ['shift_id' => $this->shiftId], $tender);
        uploadPayments([...shiftOpenItems(), ...$sale('A', ['id' => $this->tenderId]), ...$sale('B', ['id' => $refused]), ...$sale('C'), ...$sale('S', ['method' => 'card'])]);
        decidePayment($this->tenderId, 'accept');
        decidePayment($refused, 'not-received');
        $methods = fn (): array => collect($this->get(route('business.shifts.show', $this->shiftId))->viewData('page')['props']['summary']['methods'])->sortBy('method')->values()->all();

        expect($methods())->toBe([
            ['method' => 'card', 'currency' => 'USD', 'amount' => '9.50', 'unverified' => true],
            ['method' => 'ecocash', 'currency' => 'USD', 'amount' => '28.50', 'unverified' => true, 'checks' => ['accepted' => '9.50', 'not_received' => '9.50', 'unverified' => '9.50']],
        ]);

        turnOnPaymentChecks($this->business, false);
        expect($methods()[1])->toBe(['method' => 'ecocash', 'currency' => 'USD', 'amount' => '28.50', 'unverified' => true]);
    });

    it('warns of payments not checked for more than 3 days and of undecided reused references', function () {
        $second = (string) Str::uuid7();
        uploadPayments([...electronicSale('MP1', tender: ['id' => $this->tenderId]), ...electronicSale('MP1', tender: ['id' => $second])]);
        $titles = fn (): array => collect($this->get(route('business.notifications'))->json('notices'))->pluck('title', 'key')->only(['payments-old', 'payments-reused'])->all();

        expect($titles())->toBe(['payments-reused' => '2 payments share a reference with another payment']);
        $this->travel(4)->days();
        expect($titles())->toBe(['payments-old' => '2 payments not checked for more than 3 days', 'payments-reused' => '2 payments share a reference with another payment']);

        decidePayment($this->tenderId, 'accept');
        decidePayment($second, 'not-received');
        expect($titles())->toBe([]);
    });
});

<?php

use App\Domain\Identity\Actions\ManageRoles;
use App\Domain\Identity\Data\RoleDefinition;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\Models\BusinessCurrency;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Support\SessionKey;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Stage 6 slice 4a, ADR 0034, ADR 0024: shifts in the back office. Sales ▸
| Shifts lists every till shift with its shop, till, who opened it, when it
| opened and closed, and per currency the expected, counted and difference;
| filters by shop, till, person, dates, open or closed, and over the
| threshold (SHF-07); CSV. A shift opens its summary (SHF-08, SHF-09), laid
| out to print and to send on WhatsApp. A shift left open on a lost till is
| closed from the office. Seeing shifts takes "See reports"; closing one
| takes "Approve others".
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Tendai Moyo', 'phone' => '+263772000111']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->sole());
    [$this->device, $this->token] = syncDevice($this->business);
    $this->shiftId = (string) Str::uuid7();
    $this->saleId = (string) Str::uuid7();
    $this->saleLineId = (string) Str::uuid7();
    $this->variantId = (string) Str::uuid7();
});

/**
 * A back-office person whose role has these rights.
 *
 * @param  list<Permission>  $permissions
 */
function shiftPersonWith(array $permissions, string $name = 'Rudo Banda'): User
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
 * A day at the till: a USD 20 and ZAR 50 float, a cash sale (USD 10 in,
 * ZWG 20 change out), an EcoCash sale of USD 9.50, a pay-in of USD 10, a
 * pay-out of USD 3, a drop of USD 5, a no-sale, then a close counting USD
 * 31 (a dollar short) and ZAR 50. Expected USD 20 + 10 + 10 - 3 - 5 = 32.
 */
function shiftDay(bool $close = true): void
{
    $ecocash = saleItems(
        sale: ['shift_id' => test()->shiftId, 'receipt_number' => 'MBR1-POS1-000002'],
        tender: ['kind' => 'electronic', 'method' => 'ecocash', 'amount_minor' => 950, 'in_sale_currency_minor' => 950, 'reference' => 'MP1234'],
        saleId: (string) Str::uuid7(),
    );

    upload([
        ...shiftOpenItems(),
        ...shiftSale(),
        ...array_values(array_filter($ecocash, fn (array $item): bool => $item['table'] !== 'sale_change_parts')),
        ...cashEventItems('pay_in', ['amount_minor' => 1000, 'reason' => 'float_top_up']),
        ...cashEventItems('pay_out', ['amount_minor' => 300, 'reason' => 'other', 'note' => 'Tea and sugar']),
        ...cashEventItems('drop', ['amount_minor' => 500, 'reason' => null]),
        ...cashEventItems('no_sale'),
        ...($close ? shiftCountItems('close', [['USD', 2000, 1], ['USD', 1000, 1], ['USD', 100, 1], ['ZAR', 5000, 1]], ['expected' => ['USD' => 3200, 'ZAR' => 5000, 'ZWG' => -2000]]) : []),
    ])->assertOk();

    app('auth')->forgetGuards();
    test()->actingAs(test()->owner);
}

describe('the shifts list', function () {
    it('lists each shift with its till, who opened it and per currency the difference', function () {
        shiftDay();

        $this->get(route('business.shifts.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('business/shifts/index')
                ->has('shifts.data', 1)
                ->where('shifts.data.0.id', $this->shiftId)
                ->where('shifts.data.0.till', 'Test phone')
                ->where('shifts.data.0.opened_by', 'Tendai Moyo')
                ->where('shifts.data.0.status', 'closed')
                ->where('shifts.data.0.results.0', ['currency' => 'USD', 'expected' => '32.00', 'counted' => '31.00', 'variance' => '-1.00', 'over' => false])
                ->where('shifts.data.0.over', false)
                ->where('shifts.pagination.total', 1)
                ->where('can_close', true));
    });

    it('shows an open shift with how long it has been open', function () {
        shiftDay(close: false);

        $this->get(route('business.shifts.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('shifts.data.0.status', 'open')
                ->where('shifts.data.0.results', [])
                ->where('shifts.data.0.open_days', fn (int $days): bool => $days >= 1));
    });

    it('filters by over the threshold, open or closed, till and person', function () {
        shiftDay();
        $other = (string) Str::uuid7();
        upload(shiftOpenItems($other, at: '2026-11-28T08:00:00+02:00'))->assertOk();
        app('auth')->forgetGuards();
        $this->actingAs($this->owner);

        $ids = fn (array $query): array => array_column($this->get(route('business.shifts.index', $query))->viewData('page')['props']['shifts']['data'], 'id');

        expect($ids([]))->toBe([$other, $this->shiftId])
            ->and($ids(['status' => 'open']))->toBe([$other])
            ->and($ids(['status' => 'closed']))->toBe([$this->shiftId])
            ->and($ids(['over' => '1']))->toBe([])
            ->and($ids(['device' => $this->device->id]))->toHaveCount(2)
            ->and($ids(['cashier' => $this->ownerMembership->id]))->toHaveCount(2)
            ->and($ids(['from' => '2026-11-28', 'to' => '2026-11-28']))->toBe([$other]);
    });

    it('filters by whole Harare days, so a shift just after midnight is on its own day', function () {
        // 00:30 in Harare is 22:30 UTC the day before; 23:30 is still the same day.
        $early = (string) Str::uuid7();
        $late = (string) Str::uuid7();
        upload([...shiftOpenItems($early, at: '2026-11-28T00:30:00+02:00'), ...shiftOpenItems($late, at: '2026-11-28T23:30:00+02:00')])->assertOk();
        $next = (string) Str::uuid7();
        upload(shiftOpenItems($next, at: '2026-11-29T00:30:00+02:00'))->assertOk();
        app('auth')->forgetGuards();
        $this->actingAs($this->owner);

        $ids = fn (array $query): array => array_column($this->get(route('business.shifts.index', $query))->viewData('page')['props']['shifts']['data'], 'id');

        expect($ids(['from' => '2026-11-28', 'to' => '2026-11-28']))->toBe([$late, $early])
            ->and($ids(['to' => '2026-11-27']))->toBe([])
            ->and($ids(['from' => '2026-11-29']))->toBe([$next]);
    });

    it('downloads the list as CSV, one row per currency', function () {
        shiftDay();

        $csv = $this->get(route('business.shifts.export'))->assertOk()->streamedContent();
        $rows = array_map(fn (string $line): array => str_getcsv($line, ',', '"', ''), array_values(array_filter(explode("\n", $csv))));

        expect($rows[0])->toBe(['Shop', 'Till', 'Opened by', 'Opened', 'Closed', 'Status', 'Currency', 'Float', 'Expected', 'Counted', 'Difference', 'Over the threshold'])
            ->and($rows[1])->toBe(['Main shop', 'Test phone', 'Tendai Moyo', '2026-11-27 08:00', '2026-11-27 18:00', 'Closed', 'USD', '20.00', '32.00', '31.00', '-1.00', 'No'])
            ->and($rows)->toHaveCount(4);
    });

    it('is only for people who see reports', function () {
        $this->actingAs(shiftPersonWith([Permission::ManageCatalogue]))
            ->get(route('business.shifts.index'))->assertForbidden();

        $this->actingAs(shiftPersonWith([Permission::ViewReports], 'Chipo'))
            ->get(route('business.shifts.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can_close', false));
    });
});

describe('the summary (SHF-08, SHF-09)', function () {
    it('shows each currency from the float to the difference, other methods, counts and cashiers', function () {
        shiftDay();

        $this->get(route('business.shifts.show', $this->shiftId))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('business/shifts/show')
                ->where('summary.status', 'closed')
                ->where('summary.cash.0', [
                    'currency' => 'USD',
                    'float' => '20.00', 'sales' => '10.00', 'refunds' => '0.00', 'voids' => '0.00',
                    'pay_ins' => '10.00', 'pay_outs' => '-3.00', 'drops' => '-5.00', 'account_payments' => '0.00',
                    'expected' => '32.00', 'counted' => '31.00', 'variance' => '-1.00', 'threshold' => '1.00', 'over' => false,
                ])
                ->where('summary.methods', [['method' => 'ecocash', 'currency' => 'USD', 'amount' => '9.50', 'unverified' => true]])
                ->where('summary.counts', ['sales' => 2, 'refunds' => 0, 'voids' => 0, 'no_sales' => 1])
                ->where('summary.cashiers.0.name', 'Tendai Moyo')
                ->where('summary.cashiers.0.sales', 2)
                ->has('summary.events', 4)
                ->where('summary.whatsapp', fn (string $url): bool => str_starts_with($url, 'https://wa.me/263772000111?text=')));
    });

    it('lists an electronic payment on account with the other methods, and leaves a cash one to the drawer (SHF-09, CRD-03)', function () {
        $payment = function (string $method, int $minor): array {
            $id = (string) Str::uuid7();

            return [
                'op' => 'PUT', 'table' => 'account_payments', 'id' => $id, 'idempotency_key' => "account_payments:{$id}", 'device_ts' => '2026-11-27T15:00:00+02:00',
                'data' => [
                    'id' => $id, 'customer_id' => (string) Str::uuid7(), 'payment_method_id' => null, 'method' => $method, 'currency' => 'USD',
                    'amount_minor' => $minor, 'rate' => '1', 'account_currency' => 'USD', 'account_minor' => $minor, 'account_rate' => '1',
                    'reference' => null, 'membership_id' => test()->ownerMembership->id, 'shift_id' => test()->shiftId,
                ],
            ];
        };
        upload([...shiftOpenItems(), $payment('ecocash', 700), $payment('cash', 200)])->assertOk();
        app('auth')->forgetGuards();
        $this->actingAs($this->owner);

        $this->get(route('business.shifts.show', $this->shiftId))
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.methods', [['method' => 'ecocash', 'currency' => 'USD', 'amount' => '7.00', 'unverified' => true]])
                ->where('summary.cash.0.account_payments', '2.00'));
    });

    it('works out the expected cash of an open shift, with nothing counted yet', function () {
        shiftDay(close: false);

        $this->get(route('business.shifts.show', $this->shiftId))
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.status', 'open')
                ->where('summary.cash.0.expected', '32.00')
                ->where('summary.cash.0.counted', null)
                ->where('summary.cash.0.variance', null));
    });

    it('never shows another business\'s shift', function () {
        shiftDay();
        $stranger = User::factory()->withTwoFactor()->create();
        createBusiness('Shop B', 'HRE2', $stranger);

        $this->actingAs($stranger)->get(route('business.shifts.show', $this->shiftId))->assertNotFound();
    });
});

describe('closing a shift from the office', function () {
    it('closes an open shift with no count, audited', function () {
        shiftDay(close: false);

        $this->post(route('business.shifts.close', $this->shiftId), ['reason' => 'The till phone was stolen'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('business.shifts.show', $this->shiftId));

        $count = inBusiness($this->business, fn () => DB::table('shift_counts')->where('kind', 'office_close')->sole());

        expect($count->reason)->toBe('The till phone was stolen')
            ->and($count->device_id)->toBeNull()
            // The shop's stream carries it back to the till, which then shows the shift as closed.
            ->and($count->store_id)->toBe($this->device->store_id)
            ->and(audited($this->business, 'shift.closed_by_office')->after)->toBe([])
            ->and(session(SessionKey::FLASH_DATA)['toast']['message'] ?? null)->toBe(__('backoffice.shifts.closed'));
    });

    it('flags the till\'s own close when it arrives later', function () {
        shiftDay(close: false);
        $this->post(route('business.shifts.close', $this->shiftId), ['reason' => 'Lost'])->assertSessionHasNoErrors();

        upload(shiftCountItems('close', [['USD', 3200, 1]]))->assertOk()->assertJsonPath('flagged.0.reason', 'already_closed');
    });

    it('refuses to close a shift that is already closed', function () {
        shiftDay();

        $this->post(route('business.shifts.close', $this->shiftId), ['reason' => 'Again'])
            ->assertSessionHasErrors(['reason' => __('backoffice.shifts.errors.closed')]);
    });

    it('needs a reason', function () {
        shiftDay(close: false);

        $this->post(route('business.shifts.close', $this->shiftId), ['reason' => ''])->assertSessionHasErrors('reason');
    });

    it('needs the right to approve others', function () {
        shiftDay(close: false);

        $this->actingAs(shiftPersonWith([Permission::ViewReports]))
            ->post(route('business.shifts.close', $this->shiftId), ['reason' => 'Lost'])->assertForbidden();
    });
});

describe('activity, the bell and the currency settings', function () {
    it('describes each shift and cash entry in plain words', function () {
        shiftDay();

        $summaries = array_column($this->get(route('business.activity', ['area' => 'shifts']))->viewData('page')['props']['entries'], 'summary');

        expect($summaries)->toContain(
            'Opened a shift with a float of USD 20.00, ZAR 50.00',
            'Paid USD 10.00 into the drawer: float top-up',
            'Paid USD 3.00 out of the drawer: other',
            'Took USD 5.00 to the safe',
            'Opened the drawer without a sale',
            // ZWG 20 went out as change with no ZWG float: the drawer is 20 over what it should hold.
            'Closed a shift. Difference: USD -1.00, ZAR 0.00, ZWG 20.00',
        );
    });

    it('rings the bell for a shift open for more than a day', function () {
        shiftDay(close: false);

        expect(collect($this->getJson(route('business.notifications'))->json('notices'))->firstWhere('key', 'shifts'))->toMatchArray(['tone' => 'warning', 'href' => route('business.shifts.index', ['status' => 'open'])]);
    });

    it('sets the notes and coins counted and the variance threshold for a currency', function () {
        $this->actingAs($this->owner)->put(route('business.currencies.update', 'ZAR'), [
            'enabled' => true, 'priced_in' => false, 'smallest_cash' => '1.00',
            'denominations' => ['200.00', '100.00', '50.00', '20.00', '10.00', '5.00'],
            'variance_threshold' => '10.00',
        ])->assertSessionHasNoErrors();

        $zar = inBusiness($this->business, fn () => BusinessCurrency::query()->where('currency', 'ZAR')->sole());

        expect($zar->cash_denominations)->toBe([20000, 10000, 5000, 2000, 1000, 500])
            ->and($zar->variance_threshold_minor)->toBe(1000);
    });

    it('refuses a note smaller than the smallest cash denomination', function () {
        $this->actingAs($this->owner)->put(route('business.currencies.update', 'USD'), [
            'enabled' => true, 'priced_in' => true, 'smallest_cash' => '1.00',
            'denominations' => ['0.50'],
        ])->assertSessionHasErrors('denominations.0');
    });
});

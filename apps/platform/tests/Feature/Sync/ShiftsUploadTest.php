<?php

use App\Domain\Cash\Models\CashMovement;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\SystemRole;
use App\Domain\Shifts\Models\ShiftResult;
use App\Features\TillShifts;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;

/*
| Stage 6 slice 4a, ADR 0034 (SHF-01, SHF-02, SHF-04 to SHF-07, SHF-10,
| RET-06, ADR 0004, ADR 0006): shifts and cash-up from what tills upload.
| A till opens a shift with a float per currency, sells into it, pays cash
| in and out, drops cash to the safe and closes with a count. The server
| writes the cash movements, works out what should have been in the drawer
| and flags what is wrong. Nothing is refused.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Tendai Moyo']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->sole());
    [$this->device, $this->token] = syncDevice($this->business);
    [$this->otherDevice, $this->otherToken] = syncDevice($this->business, 'POS2');
    $this->shiftId = (string) Str::uuid7();
    $this->saleId = (string) Str::uuid7();
    $this->saleLineId = (string) Str::uuid7();
    $this->variantId = (string) Str::uuid7();
});

/**
 * @return array<string, array{float: int, expected: int, counted: int, variance: int, over: bool}>
 */
function shiftResults(): array
{
    return inBusiness(test()->business, fn () => ShiftResult::query()->where('shift_id', test()->shiftId)->orderBy('currency')->get()
        ->mapWithKeys(fn (ShiftResult $r): array => [$r->currency => [
            'float' => $r->float_minor,
            'expected' => $r->expected_minor,
            'counted' => $r->counted_minor,
            'variance' => $r->variance_minor,
            'over' => $r->over_threshold,
        ]])->all());
}

/**
 * @return list<string>
 */
function shiftFlags(): array
{
    return inBusiness(test()->business, fn () => DB::table('shift_flags')->orderBy('reason')->pluck('reason')->all());
}

/**
 * @return array<string, int>
 */
function shiftDrawer(?string $shiftId = null): array
{
    return inBusiness(test()->business, fn () => CashMovement::query()->where('shift_id', $shiftId ?? test()->shiftId)
        ->selectRaw('currency, sum(amount_minor)::bigint as total')->groupBy('currency')->orderBy('currency')
        ->pluck('total', 'currency')->map(fn (mixed $v): int => (int) $v)->all());
}

describe('opening a shift (SHF-01)', function () {
    it('keeps the shift and its float per currency, ZAR included, and audits it', function () {
        upload(shiftOpenItems())->assertOk()->assertJsonPath('flagged', []);

        $shift = inBusiness($this->business, fn () => DB::table('shifts')->sole());

        expect($shift->device_id)->toBe($this->device->id)
            ->and($shift->store_id)->toBe($this->device->store_id)
            ->and(audited($this->business, 'shift.opened')->after)->toBe(['float' => ['USD' => 2000, 'ZAR' => 5000]]);
    });

    it('writes nothing twice when the same shift is uploaded again', function () {
        $items = shiftOpenItems();
        upload($items)->assertOk();
        upload($items)->assertOk();

        expect(inBusiness($this->business, fn () => DB::table('shifts')->count()))->toBe(1)
            ->and(inBusiness($this->business, fn () => DB::table('shift_counts')->count()))->toBe(1);
    });

    it('flags a second shift opened on a till whose shift is still open', function () {
        upload(shiftOpenItems())->assertOk();
        upload(shiftOpenItems((string) Str::uuid7(), at: '2026-11-27T09:00:00+02:00'))->assertOk();

        expect(shiftFlags())->toBe(['shift_overlap']);
    });
});

describe('selling into a shift', function () {
    it('puts a cash sale\'s drawer effects into its shift', function () {
        upload([...shiftOpenItems(), ...shiftSale()])->assertOk();

        expect(shiftDrawer())->toBe(['USD' => 1000, 'ZWG' => -2000]);
    });

    it('flags a sale with no shift once shifts are on, never refusing it', function () {
        Feature::for($this->business)->activate(TillShifts::class);

        upload(saleItems())->assertOk()->assertJsonPath('flagged.0.reason', 'no_shift');
    });

    it('does not flag a sale with no shift while shifts are off', function () {
        upload(saleItems())->assertOk()->assertJsonPath('flagged', []);
    });

    it('sends the flag in GET /api/v1/device', function () {
        $show = fn () => $this->withToken($this->token)->getJson('/api/v1/device');

        $show()->assertJsonPath('features.till_shifts', false);
        Feature::for($this->business)->activate(TillShifts::class);
        app('auth')->forgetGuards();
        $show()->assertJsonPath('features.till_shifts', true);
    });
});

describe('pay in, pay out, drops and no-sale (SHF-02, SHF-04, SHF-10)', function () {
    it('moves cash in, out and to the safe, and audits each', function () {
        upload([
            ...shiftOpenItems(),
            ...cashEventItems('pay_in', ['amount_minor' => 1000, 'reason' => 'float_top_up']),
            ...cashEventItems('pay_out', ['amount_minor' => 300, 'reason' => 'petty_cash', 'note' => 'Tea']),
            ...cashEventItems('drop', ['amount_minor' => 500, 'reason' => null]),
        ])->assertOk()->assertJsonPath('flagged', []);

        expect(shiftDrawer())->toBe(['USD' => 200])
            ->and(audited($this->business, 'cash.paid_in')->after)->toEqual(['currency' => 'USD', 'amount_minor' => 1000, 'reason' => 'float_top_up'])
            ->and(audited($this->business, 'cash.paid_out')->after)->toEqual(['currency' => 'USD', 'amount_minor' => 300, 'reason' => 'petty_cash'])
            ->and(audited($this->business, 'cash.dropped')->after)->toEqual(['currency' => 'USD', 'amount_minor' => 500]);
    });

    it('logs opening the drawer without a sale and moves no cash', function () {
        upload([...shiftOpenItems(), ...cashEventItems('no_sale')])->assertOk()->assertJsonPath('flagged', []);

        expect(shiftDrawer())->toBe([])
            ->and(audited($this->business, 'drawer.no_sale')->after)->toBe([]);
    });

    it('keeps a pay-out by someone who may not pay out, flagged', function () {
        $cashier = addMember($this->business, User::factory()->create(['name' => 'Rudo']), SystemRole::Cashier);

        upload([...shiftOpenItems(), ...cashEventItems('pay_out', ['membership_id' => $cashier->id])])->assertOk();

        expect(shiftDrawer())->toBe(['USD' => -500])
            ->and(shiftFlags())->toBe(['cash_not_allowed']);
    });

    it('lets a cashier pay out with the PIN of someone who may (SHF-02)', function () {
        $cashier = addMember($this->business, User::factory()->create(['name' => 'Rudo']), SystemRole::Cashier);

        upload([...shiftOpenItems(), ...cashEventItems('pay_out', [
            'membership_id' => $cashier->id,
            'approved_by_membership_id' => $this->ownerMembership->id,
        ])])->assertOk();

        expect(shiftDrawer())->toBe(['USD' => -500])
            ->and(shiftFlags())->toBe([]);
    });

    it('still flags a pay-out approved by someone who may not approve', function () {
        $cashier = addMember($this->business, User::factory()->create(['name' => 'Rudo']), SystemRole::Cashier);
        $other = addMember($this->business, User::factory()->create(['name' => 'Chipo']), SystemRole::Cashier);

        upload([...shiftOpenItems(), ...cashEventItems('pay_out', [
            'membership_id' => $cashier->id,
            'approved_by_membership_id' => $other->id,
        ])])->assertOk();

        expect(shiftFlags())->toBe(['cash_not_allowed']);
    });

    it('keeps a no-sale by someone who may not open the drawer, flagged', function () {
        $cashier = addMember($this->business, User::factory()->create(['name' => 'Rudo']), SystemRole::Cashier);

        upload([...shiftOpenItems(), ...cashEventItems('no_sale', ['membership_id' => $cashier->id])])->assertOk();

        expect(shiftFlags())->toBe(['cash_not_allowed']);
    });

    it('keeps a cash event whose shift has not arrived, flagged', function () {
        upload(cashEventItems('pay_in'))->assertOk();

        expect(shiftFlags())->toBe(['shift_missing']);
    });

    it('needs a note when the reason is other', function () {
        upload([...shiftOpenItems(), ...cashEventItems('pay_out', ['reason' => 'other'])])
            ->assertOk()->assertJsonPath('flagged.0.reason', 'invalid');
    });
});

describe('closing a shift (SHF-05 to SHF-07)', function () {
    it('works out expected, counted and the variance per currency, and audits the close', function () {
        upload([
            ...shiftOpenItems(),
            ...shiftSale(),
            ...cashEventItems('drop', ['amount_minor' => 1000, 'reason' => null]),
            // Expected USD 20 + 10 - 10 = 20; ZAR 50; ZWG -20 (change given).
            ...shiftCountItems('close', [['USD', 2000, 1], ['ZAR', 5000, 1]], ['expected' => ['USD' => 2000, 'ZAR' => 5000, 'ZWG' => -2000]]),
        ])->assertOk();

        expect(shiftResults())->toBe([
            'USD' => ['float' => 2000, 'expected' => 2000, 'counted' => 2000, 'variance' => 0, 'over' => false],
            'ZAR' => ['float' => 5000, 'expected' => 5000, 'counted' => 5000, 'variance' => 0, 'over' => false],
            // ZWG 20.00 over is within the default ZWG 25.00 threshold.
            'ZWG' => ['float' => 0, 'expected' => -2000, 'counted' => 0, 'variance' => 2000, 'over' => false],
        ])->and(shiftFlags())->toBe([])
            ->and(audited($this->business, 'shift.closed')->after)->toBe(['variance' => ['USD' => 0, 'ZAR' => 0, 'ZWG' => 2000]]);
    });

    it('accepts a variance over the threshold approved with a PIN and a reason', function () {
        $manager = addMember($this->business, User::factory()->create(['name' => 'Chipo']), SystemRole::Manager);

        upload([
            ...shiftOpenItems(),
            ...shiftCountItems('close', [['USD', 1000, 1], ['ZAR', 5000, 1]], [
                'approved_by_membership_id' => $manager->id,
                'reason' => 'Paid the bread man from the till',
            ]),
        ])->assertOk()->assertJsonPath('flagged', []);

        expect(shiftResults()['USD'])->toBe(['float' => 2000, 'expected' => 2000, 'counted' => 1000, 'variance' => -1000, 'over' => true])
            ->and(audited($this->business, 'shift.variance_approved')->after)->toEqual(['variance' => ['USD' => -1000], 'approver' => 'Chipo']);
    });

    it('flags an approval from someone who may not give approvals', function () {
        $cashier = addMember($this->business, User::factory()->create(['name' => 'Rudo']), SystemRole::Cashier);

        upload([
            ...shiftOpenItems(),
            ...shiftCountItems('close', [['USD', 1000, 1], ['ZAR', 5000, 1]], ['approved_by_membership_id' => $cashier->id, 'reason' => 'Short']),
        ])->assertOk();

        expect(shiftFlags())->toBe(['variance_unapproved']);
    });

    it('needs no approval within the threshold', function () {
        upload([...shiftOpenItems(), ...shiftCountItems('close', [['USD', 1000, 1], ['USD', 500, 1], ['USD', 100, 4], ['ZAR', 5000, 1]])])
            ->assertOk()->assertJsonPath('flagged', []);

        expect(shiftResults()['USD']['variance'])->toBe(-100)
            ->and(shiftResults()['USD']['over'])->toBeFalse();
    });

    it('flags a close whose expected cash differs from the server\'s', function () {
        upload([...shiftOpenItems(), ...shiftCountItems('close', [['USD', 2000, 1], ['ZAR', 5000, 1]], ['expected' => ['USD' => 2500, 'ZAR' => 5000]])])
            ->assertOk();

        expect(shiftFlags())->toBe(['expected_differs']);
    });

    it('flags a second close and keeps the first result', function () {
        upload([...shiftOpenItems(), ...shiftCountItems('close', [['USD', 2000, 1], ['ZAR', 5000, 1]])])->assertOk();
        upload(shiftCountItems('close', [['USD', 100, 1]], at: '2026-11-27T19:00:00+02:00'))->assertOk();

        expect(shiftResults()['USD']['counted'])->toBe(2000)
            ->and(shiftFlags())->toBe(['already_closed']);
    });

    it('keeps a mid-shift count without closing the shift', function () {
        upload([...shiftOpenItems(), ...shiftCountItems('mid', [['USD', 2000, 1]], at: '2026-11-27T13:00:00+02:00')])
            ->assertOk()->assertJsonPath('flagged', []);

        expect(shiftResults())->toBe([]);
    });

    it('refuses a count line whose count is not there', function () {
        $line = shiftItem('shift_count_lines', ['count_id' => (string) Str::uuid7(), 'position' => 1, 'currency' => 'USD', 'denomination_minor' => 100, 'quantity' => 1, 'loose' => false], '2026-11-27T18:00:00+02:00');

        upload([$line])->assertOk()->assertJsonPath('flagged.0.reason', 'unknown_shift_count');
    });

    it('refuses a negative count', function () {
        $items = shiftCountItems('close', [['USD', 100, -1]]);

        upload([...shiftOpenItems(), ...$items])->assertOk()->assertJsonFragment(['id' => $items[1]['id'], 'reason' => 'invalid']);
    });
});

describe('the void window is the shift (RET-06)', function () {
    it('allows a void the next day while the sale\'s shift is still open', function () {
        upload([...shiftOpenItems(), ...shiftSale()])->assertOk();

        upload(voidItems(['shift_id' => $this->shiftId], at: '2026-11-28T09:00:00+02:00'))->assertOk();

        expect(reversalFlags(inBusiness($this->business, fn () => DB::table('sale_voids')->value('id'))))->toBe([]);
    });

    it('flags a void in another shift', function () {
        upload([...shiftOpenItems(), ...shiftSale()])->assertOk();

        upload(voidItems(['shift_id' => (string) Str::uuid7()], at: '2026-11-27T12:00:00+02:00'))->assertOk();

        expect(reversalFlags(inBusiness($this->business, fn () => DB::table('sale_voids')->value('id'))))->toBe(['void_outside_window']);
    });

    it('flags a void after the sale\'s shift was closed', function () {
        upload([...shiftOpenItems(), ...shiftSale(), ...shiftCountItems('close', [['USD', 2000, 1]])])->assertOk();

        upload(voidItems(['shift_id' => $this->shiftId], at: '2026-11-27T19:00:00+02:00'))->assertOk();

        expect(reversalFlags(inBusiness($this->business, fn () => DB::table('sale_voids')->value('id'))))->toBe(['void_outside_window']);
    });
});

describe('tenancy and the ledger (ADR 0003, ADR 0004)', function () {
    it('hides every shift table from another business', function () {
        upload([
            ...shiftOpenItems(),
            ...cashEventItems('pay_in'),
            ...shiftCountItems('close', [['USD', 2000, 1]]),
        ])->assertOk();

        $other = createBusiness('Shop B', 'HRE2', User::factory()->withTwoFactor()->create());

        foreach (['shifts', 'shift_counts', 'shift_count_lines', 'cash_events', 'shift_results', 'shift_flags'] as $table) {
            expect(inBusiness($other, fn () => DB::table($table)->count()))->toBe(0, $table);
        }
    });

    it('refuses to write a shift row into another business', function () {
        $other = createBusiness('Shop B', 'HRE2', User::factory()->withTwoFactor()->create());

        expect(fn () => inBusiness($other, fn () => DB::table('shifts')->insert([
            'id' => (string) Str::uuid7(),
            'business_id' => $this->business->id,
            'store_id' => $this->device->store_id,
            'device_id' => $this->device->id,
            'device_created_at' => now(),
        ])))->toThrow(QueryException::class);
    });

    it('never changes or removes a shift, count, cash event, result or flag', function (string $table) {
        upload([...shiftOpenItems(), ...cashEventItems('pay_in'), ...shiftCountItems('close', [['USD', 2000, 1]])])->assertOk();

        inBusiness($this->business, fn () => DB::table($table)->delete());
    })->with(['shifts', 'shift_counts', 'shift_count_lines', 'cash_events', 'shift_results', 'shift_flags'])->throws(QueryException::class);
});

<?php

use App\Domain\Audit\ActivityFeed;
use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Cash\Models\CashMovement;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Identity\Models\Membership;
use App\Features\TillExpenses;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;

/*
| SHF-03, EXP-01, ADR 0035: an expense paid at a till is one row there, the
| pay-out with its category and rate. The server makes the linked expense
| and no second cash movement, so the cash counts once. Nothing is refused
| (ADR 0006).
*/

beforeEach(function () {
    $this->travelTo('2026-11-27 18:00:00');
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Tendai Moyo']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->sole());
    [$this->device, $this->token] = syncDevice($this->business);
    $this->shiftId = (string) Str::uuid7();
});

function tillExpenseItems(array $event = [], string $at = '2026-11-27T12:00:00+02:00'): array
{
    return cashEventItems('pay_out', ['reason' => 'expense', 'expense_category' => 'transport', 'rate' => '1', 'amount_minor' => 300, 'note' => 'Kombi to the wholesaler', ...$event], $at);
}

/** @return list<string> */
function tillExpenseFlags(): array
{
    return inBusiness(test()->business, fn () => DB::table('shift_flags')->orderBy('reason')->pluck('reason')->all());
}

it('makes one expense from a till pay-out and moves the cash once', function () {
    upload([...shiftOpenItems(), ...$items = tillExpenseItems()])->assertOk();
    // The till sends it again: nothing more happens.
    upload($items)->assertOk();

    inBusiness($this->business, function () use ($items) {
        $expense = Expense::query()->sole();

        expect($expense->cash_event_id)->toBe($items[0]['id'])
            ->and($expense->category->value)->toBe('transport')
            ->and((string) $expense->money())->toBe('USD 3.00')
            ->and($expense->rate)->toBe('1.000000')
            ->and($expense->store_id)->toBe($this->device->store_id)
            ->and($expense->method)->toBe('cash')
            ->and($expense->spent_on->format('Y-m-d'))->toBe('2026-11-27')
            ->and($expense->note)->toBe('Kombi to the wholesaler')
            ->and($expense->membership_id)->toBe($this->ownerMembership->id)
            ->and(CashMovement::query()->pluck('amount_minor')->all())->toBe([-300]);
    });
    expect(tillExpenseFlags())->toBe([]);
});

it('keeps the till\'s own rate, however late it arrives', function () {
    expenseRate($this->business, 'ZWG', '40', '2026-11-27 10:00:00');
    upload([...shiftOpenItems(), ...tillExpenseItems(['currency' => 'ZWG', 'amount_minor' => 2600, 'rate' => '26'])])->assertOk();

    expect(expenseRows($this->business))->toBe([['transport', 2600, 'ZWG', '26.000000', '2026-11-27', false]]);
});

it('counts an expense on its Harare day', function () {
    // 00:30 in Harare on the 27th is still the 26th in UTC.
    upload([...shiftOpenItems(), ...tillExpenseItems(at: '2026-11-27T00:30:00+02:00')])->assertOk();

    expect(expenseRows($this->business)[0][4])->toBe('2026-11-27');
});

it('keeps an expense with no category, or one it does not know, as other and flags it', function (?string $category) {
    upload([...shiftOpenItems(), ...tillExpenseItems(['expense_category' => $category])])->assertOk();

    expect(expenseRows($this->business))->toBe([['other', 300, 'USD', '1.000000', '2026-11-27', false]])
        ->and(tillExpenseFlags())->toBe(['expense_category_missing']);
})->with([null, 'fuel_2030']);

it('uses the rate then in force and flags it when the till sent none it can use', function (?string $rate) {
    expenseRate($this->business, 'ZWG', '25', '2026-11-27 08:00:00');
    expenseRate($this->business, 'ZWG', '30', '2026-11-27 14:00:00');
    upload([...shiftOpenItems(), ...tillExpenseItems(['currency' => 'ZWG', 'rate' => $rate])])->assertOk();

    expect(expenseRows($this->business)[0][3])->toBe('25.000000')
        ->and(tillExpenseFlags())->toBe(['expense_rate_missing']);
})->with([null, '0']);

it('keeps the pay-out and makes no expense when there is no rate at all', function () {
    upload([...shiftOpenItems(), ...tillExpenseItems(['currency' => 'ZWG', 'rate' => null])])->assertOk();

    expect(expenseRows($this->business))->toBe([])
        ->and(tillExpenseFlags())->toBe(['expense_rate_missing'])
        ->and(inBusiness($this->business, fn () => CashMovement::query()->count()))->toBe(1);
});

it('never takes another rate than 1 for the base currency', function () {
    upload([...shiftOpenItems(), ...tillExpenseItems(['rate' => '2'])])->assertOk();

    expect(expenseRows($this->business)[0][3])->toBe('1.000000')
        ->and(tillExpenseFlags())->toBe(['expense_rate_missing']);
});

it('makes no expense from any other reason', function (string $kind, string $reason) {
    upload([...shiftOpenItems(), ...cashEventItems($kind, ['reason' => $reason, 'note' => 'x', 'expense_category' => 'rent', 'rate' => '1'])])->assertOk();

    expect(expenseRows($this->business))->toBe([]);
})->with([
    ['pay_out', 'stock_purchase'], ['pay_out', 'owner_withdrawal'], ['pay_out', 'bank_deposit'], ['pay_out', 'petty_cash'], ['pay_in', 'expense'],
]);

it('sends the TillExpenses flag in GET /api/v1/device, off until turned on', function () {
    $show = fn () => $this->withToken($this->token)->getJson('/api/v1/device');

    $show()->assertJsonPath('features.till_expenses', false);
    Feature::for($this->business)->activate(TillExpenses::class);
    app('auth')->forgetGuards();
    $show()->assertJsonPath('features.till_expenses', true);
});

it('keeps till expenses on a plan without Insights', function () {
    setLicence($this->business, ['plan_id' => plan('free')->id]);
    upload([...shiftOpenItems(), ...tillExpenseItems()])->assertOk();

    expect(expenseRows($this->business))->toHaveCount(1);
});

it('writes one Activity line with the category and never the note', function () {
    upload([...shiftOpenItems(), ...tillExpenseItems()])->assertOk();

    inBusiness($this->business, function () {
        $entry = AuditLogEntry::query()->where('action', 'cash.paid_out')->sole();

        expect($entry->after)->toEqual(['currency' => 'USD', 'amount_minor' => 300, 'reason' => 'expense', 'category' => 'transport'])
            ->and(app(ActivityFeed::class)->rows(AuditLogEntry::query()->whereKey($entry->id)->get())[0]['summary'])
            ->toBe('Paid USD 3.00 out of the drawer for an expense: transport');
    });
});

describe('tenancy and the ledger (ADR 0003, ADR 0004)', function () {
    it('hides expenses from another business and refuses writes into it', function () {
        upload([...shiftOpenItems(), ...tillExpenseItems()])->assertOk();
        $other = createBusiness('Shop B', 'HRE2', User::factory()->withTwoFactor()->create());

        expect(inBusiness($other, fn () => DB::table('expenses')->count()))->toBe(0)
            ->and(fn () => inBusiness($other, fn () => DB::table('expenses')->insert([
                'id' => (string) Str::uuid7(), 'business_id' => $this->business->id, 'category' => 'rent', 'currency' => 'USD',
                'amount_minor' => 100, 'rate' => '1', 'method' => 'cash', 'spent_on' => '2026-11-27',
            ])))->toThrow(QueryException::class);
    });

    it('never changes or removes an expense', function (string $change) {
        upload([...shiftOpenItems(), ...tillExpenseItems()])->assertOk();

        inBusiness($this->business, fn () => $change === 'delete' ? DB::table('expenses')->delete() : DB::table('expenses')->update(['amount_minor' => 1]));
    })->with(['delete', 'update'])->throws(QueryException::class);
});

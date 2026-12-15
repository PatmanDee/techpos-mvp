<?php

use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Devices\Models\Device;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Identity\SystemRole;
use App\Domain\Profit\ProfitFilters;
use App\Domain\Profit\ProfitReport;
use App\Domain\Profit\ProfitStatement;
use App\Domain\Stock\StockLedger;
use App\Domain\Stock\StockMove;
use App\Domain\Tenancy\Models\Store;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
| EXP-03, ADR 0035: simple profit. Sales less VAT, refunds, cost of goods,
| payment fees, expenses and stock losses, on Harare days, in the base
| currency at stored rates and costs. A loaf sells at USD 9.50 with USD 1.27
| of VAT (8.23 without) and costs USD 5.00. The sums themselves are in
| /test-vectors/simple-profit.json; here is what goes into them.
*/

beforeEach(function () {
    $this->travelTo('2026-11-28 09:00:00');
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Tendai Moyo']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->sole());
    [$this->device, $this->token] = syncDevice($this->business);
    $this->shopId = $this->device->store_id;
    $this->bread = stockItem($this->business, 'Bread', 'BRD', 500);
    $this->variantId = $this->bread->id;
    $this->saleId = (string) Str::uuid7();
    $this->saleLineId = (string) Str::uuid7();
    $this->shiftId = (string) Str::uuid7();
});

/** One loaf sold on 27 November for cash. */
function profitSale(array $sale = [], array $line = [], array $tender = [], ?string $saleId = null): array
{
    $saleId ??= (string) Str::uuid7();

    return saleItems(sale: ['receipt_number' => 'MBR1-'.Str::random(6), ...$sale], line: ['item_id' => test()->variantId, ...$line], tender: $tender, saleId: $saleId);
}

/** @return array<int, array<string, mixed>> The items, all at another time. */
function profitAt(array $items, string $at): array
{
    return array_map(fn (array $item): array => [...$item, 'device_ts' => $at], $items);
}

function profitOf(string $from = '2026-11-27', ?string $to = null, ?string $storeId = null): ProfitStatement
{
    return inBusiness(test()->business, fn () => app(ProfitReport::class)->of(ProfitFilters::days($from, $to ?? $from, $storeId)));
}

/** @return array<string, int> The figures that are not zero, in minor units. */
function profitFigures(ProfitStatement $statement): array
{
    $p = $statement->profit;

    return array_filter([
        'sales' => $p->sales->getMinorAmount()->toInt(),
        'refunds' => $p->refunds->getMinorAmount()->toInt(),
        'left_out' => $p->leftOut->getMinorAmount()->toInt(),
        'cost_of_goods' => $p->costOfGoods->getMinorAmount()->toInt(),
        'fees' => $p->fees->getMinorAmount()->toInt(),
        'expenses' => $p->expenses->getMinorAmount()->toInt(),
        'stock_losses' => $p->stockLosses->getMinorAmount()->toInt(),
        'profit' => $p->profit->getMinorAmount()->toInt(),
    ]);
}

function profitMove(string $reason, string $quantity, ?int $cost = 500, string $at = '2026-11-27 10:00:00', ?string $variantId = null): void
{
    inBusiness(test()->business, fn () => app(StockLedger::class)->move(new StockMove(
        storeId: test()->shopId, variantId: $variantId ?? test()->variantId, quantity: $quantity, reason: $reason, sourceType: 'adjustment',
        sourceId: (string) Str::uuid7(), sourceLineId: (string) Str::uuid7(), occurredAt: CarbonImmutable::parse($at), membershipId: null, unitCostMinor: $cost,
    )));
}

function profitExpense(int $minor, ?string $storeId, string $day = '2026-11-27'): void
{
    inBusiness(test()->business, fn () => Expense::query()->create(['store_id' => $storeId, 'category' => 'rent', 'currency' => 'USD', 'amount_minor' => $minor, 'rate' => '1', 'method' => 'cash', 'spent_on' => $day]));
}

describe('sales and their cost', function () {
    it('takes VAT, cost and fees off a sale', function () {
        upload(profitSale(tender: ['kind' => 'electronic', 'method' => 'ecocash', 'fee_minor' => 20]))->assertOk();

        expect(profitFigures(profitOf()))->toBe(['sales' => 823, 'cost_of_goods' => 500, 'fees' => 20, 'profit' => 303])
            ->and(profitOf()->profit->coveredPercent)->toBe(100);
    });

    it('keeps the cost of the day when the item\'s cost changes later', function () {
        upload(profitSale())->assertOk();
        inBusiness($this->business, fn () => ProductVariant::query()->whereKey($this->variantId)->update(['cost_minor' => 900]));

        expect(profitFigures(profitOf())['cost_of_goods'])->toBe(500);
    });

    it('converts each sale and fee at its own stored rate', function () {
        upload([
            ...profitSale(['currency' => 'ZWG', 'rate' => '25', 'total_minor' => 23750, 'subtotal_minor' => 23750, 'tax_minor' => 3175], ['unit_price_minor' => 23750, 'amount_minor' => 23750, 'tax_minor' => 3175, 'total_minor' => 23750], ['kind' => 'electronic', 'method' => 'ecocash', 'currency' => 'ZWG', 'amount_minor' => 23750, 'rate' => '25', 'in_sale_currency_minor' => 23750, 'fee_minor' => 250]),
        ])->assertOk();

        expect(profitFigures(profitOf()))->toBe(['sales' => 823, 'cost_of_goods' => 500, 'fees' => 10, 'profit' => 313]);
    });

    it('counts a sale on its Harare day', function () {
        upload(profitAt(profitSale(), '2026-11-27T23:59:59+02:00'))->assertOk();
        upload(profitAt(profitSale(), '2026-11-28T00:00:00+02:00'))->assertOk();

        expect(profitFigures(profitOf())['sales'])->toBe(823)
            ->and(profitFigures(profitOf('2026-11-28'))['sales'])->toBe(823)
            ->and(profitFigures(profitOf('2026-11-27', '2026-11-28'))['sales'])->toBe(1646)
            ->and(profitFigures(profitOf('2026-11-26')))->toBe([]);
    });

    it('leaves a voided sale out completely, with its cost, fees and refunds', function () {
        upload([
            ...profitSale(line: ['id' => $this->saleLineId], tender: ['fee_minor' => 20], saleId: $this->saleId),
            ...refundItems(),
            ...voidItems(),
        ])->assertOk();

        expect(profitFigures(profitOf()))->toBe([]);
    });

    it('leaves out and counts a sale whose stored rate cannot be used', function () {
        upload([...profitSale(), ...profitSale(['rate' => '0'])])->assertOk();

        expect(profitFigures(profitOf()))->toBe(['sales' => 823, 'cost_of_goods' => 500, 'profit' => 323])
            ->and(profitOf()->unreadable)->toBe(1);
    });
});

describe('goods with no known cost', function () {
    it('leaves their sales out, says how much is covered and lists them', function () {
        $milk = stockItem($this->business, 'Milk', 'MLK');
        upload([...profitSale(), ...profitSale(line: ['item_id' => $milk->id, 'name' => 'Milk'])])->assertOk();
        // A cost typed in later does not fill in the past.
        inBusiness($this->business, fn () => ProductVariant::query()->whereKey($milk->id)->update(['cost_minor' => 400]));

        $statement = profitOf();

        expect(profitFigures($statement))->toBe(['sales' => 1646, 'left_out' => 823, 'cost_of_goods' => 500, 'profit' => 323])
            ->and($statement->profit->coveredPercent)->toBe(50)
            ->and($statement->uncostedItems)->toHaveCount(1)
            ->and($statement->uncostedItems[0]['name'])->toBe('Milk')
            ->and($statement->uncostedItems[0]['item_id'])->toBe($milk->id)
            ->and((string) $statement->uncostedItems[0]['amount'])->toBe('USD 8.23');
    });

    it('treats a custom amount as having no known cost, and a surcharge as having none to know', function () {
        upload(profitSale(line: ['item_id' => null, 'name' => 'Key cutting', 'kind' => 'custom']))->assertOk();
        upload(profitSale(line: ['item_id' => null, 'name' => 'Card surcharge', 'kind' => 'surcharge']))->assertOk();

        $statement = profitOf();

        expect(profitFigures($statement))->toBe(['sales' => 1646, 'left_out' => 823, 'profit' => 823])
            ->and(array_column($statement->uncostedItems, 'name'))->toBe(['Key cutting']);
    });

    it('leaves out a refund of goods it left out', function () {
        $milk = stockItem($this->business, 'Milk', 'MLK');
        upload([
            ...profitSale(line: ['id' => $this->saleLineId, 'item_id' => $milk->id, 'name' => 'Milk'], saleId: $this->saleId),
            ...refundItems(lines: [['item_id' => $milk->id, 'name' => 'Milk']]),
        ])->assertOk();

        expect(profitFigures(profitOf()))->toBe(['sales' => 823, 'refunds' => 411, 'left_out' => 412]);
    });
});

describe('refunds', function () {
    it('counts a refund on its own day, with the cost of goods put back', function () {
        upload([
            ...profitSale(line: ['id' => $this->saleLineId], saleId: $this->saleId),
            ...refundItems(at: '2026-11-28T08:00:00+02:00'),
        ])->assertOk();

        // 4.75 less 0.64 of VAT.
        expect(profitFigures(profitOf()))->toBe(['sales' => 823, 'cost_of_goods' => 500, 'profit' => 323])
            ->and(profitFigures(profitOf('2026-11-28')))->toBe(['refunds' => 411, 'cost_of_goods' => -500, 'profit' => 89]);
    });

    it('keeps the cost of a damaged return, and does not count it as a stock loss too', function () {
        upload([
            ...profitSale(line: ['id' => $this->saleLineId], saleId: $this->saleId),
            ...refundItems(lines: [['restock' => false]]),
        ])->assertOk();

        expect(profitFigures(profitOf()))->toBe(['sales' => 823, 'refunds' => 411, 'cost_of_goods' => 500, 'profit' => -88]);
    });

    it('counts a refund whose sale has not arrived by what went back in stock', function () {
        upload(refundItems())->assertOk();

        expect(profitFigures(profitOf()))->toBe(['refunds' => 411, 'cost_of_goods' => -500, 'profit' => 89]);
    });
});

describe('stock losses', function () {
    it('counts losses, corrections and count differences at cost', function () {
        foreach (['damaged' => '-1', 'expired' => '-1', 'theft' => '-2', 'other' => '-1', 'correction' => '1', 'count_correction' => '-1'] as $reason => $quantity) {
            profitMove($reason, $quantity);
        }

        expect(profitFigures(profitOf()))->toBe(['stock_losses' => 2500, 'profit' => -2500]);
    });

    it('leaves out opening stock and goods received, and shows own use without subtracting it', function () {
        profitMove('opening', '10');
        profitMove('received', '10');
        profitMove('receipt_reversed', '-10');
        profitMove('own_use', '-2');

        expect(profitFigures(profitOf()))->toBe([])
            ->and((string) profitOf()->ownUse)->toBe('USD 10.00');
    });

    it('lists stock lost with no known cost instead of counting it as nothing', function () {
        $milk = stockItem($this->business, 'Milk', 'MLK');
        profitMove('damaged', '-1.5', null, variantId: $milk->id);

        expect(profitFigures(profitOf()))->toBe([])
            ->and(profitOf()->uncostedLosses)->toBe([['name' => 'Milk', 'quantity' => '1.5']]);
    });
});

describe('expenses and shops', function () {
    it('counts whole-business expenses only under all shops, and says so', function () {
        $second = inBusiness($this->business, fn () => Store::query()->forceCreate(['name' => 'Avondale', 'code' => 'AVD1'])->id);
        upload(profitSale())->assertOk();
        profitExpense(100, $this->shopId);
        profitExpense(50, $second);
        profitExpense(30, null);
        profitExpense(999, $this->shopId, '2026-11-26');

        expect(profitFigures(profitOf()))->toBe(['sales' => 823, 'cost_of_goods' => 500, 'expenses' => 180, 'profit' => 143])
            ->and(profitOf()->wholeBusiness)->toBeNull()
            ->and(profitFigures(profitOf(storeId: $this->shopId)))->toBe(['sales' => 823, 'cost_of_goods' => 500, 'expenses' => 100, 'profit' => 223])
            ->and((string) profitOf(storeId: $this->shopId)->wholeBusiness)->toBe('USD 0.30')
            ->and(profitFigures(profitOf(storeId: $second)))->toBe(['expenses' => 50, 'profit' => -50]);
    });

    it('counts a till expense once, and stock bought with till cash not at all', function () {
        upload([
            ...shiftOpenItems(),
            ...cashEventItems('pay_out', ['reason' => 'expense', 'expense_category' => 'transport', 'rate' => '1', 'amount_minor' => 300]),
            ...cashEventItems('pay_out', ['reason' => 'stock_purchase', 'amount_minor' => 4000]),
        ])->assertOk();

        expect(profitFigures(profitOf()))->toBe(['expenses' => 300, 'profit' => -300]);
    });

    it('never counts another business', function () {
        upload(profitSale())->assertOk();
        $other = createBusiness('Shop B', 'HRE2', User::factory()->withTwoFactor()->create());
        $statement = inBusiness($other, fn () => app(ProfitReport::class)->of(ProfitFilters::days('2026-11-27', '2026-11-27')));

        expect(profitFigures($statement))->toBe([])->and($statement->waitingTills)->toBe([]);
    });
});

describe('tills that may have more to send', function () {
    it('names the active tills that have not synced since the period ended', function () {
        $sync = fn (string $name, ?string $at, string $created = '2026-11-01 08:00:00', string $status = 'active') => inBusiness($this->business, function () use ($name, $at, $created, $status) {
            [$device] = syncDevice($this->business, Str::upper(Str::random(4)));
            DB::table('devices')->where('id', $device->id)->update(['name' => $name, 'last_sync_at' => $at, 'created_at' => $created, 'status' => $status]);
        });
        inBusiness($this->business, fn () => Device::query()->whereKey($this->device->id)->delete());
        $sync('A synced after', '2026-11-27 22:30:00'); // 00:30 on the 28th in Harare
        $sync('B synced during', '2026-11-27 12:00:00');
        $sync('C never', null);
        $sync('D switched off', null, status: 'deactivated');
        $sync('E came later', null, '2026-11-28 07:00:00');

        expect(array_column(profitOf()->waitingTills, 'name'))->toBe(['B synced during', 'C never'])
            ->and(profitOf()->waitingTills[0]['last_sync_at'])->toBe('2026-11-27 14:00')
            // Today is still running: only tills not heard from today are named.
            ->and(array_column(profitOf('2026-11-28')->waitingTills, 'name'))->toBe(['B synced during', 'C never', 'E came later']);
    });
});

describe('the page', function () {
    it('shows this month so far, and a chosen period and shop', function () {
        upload(profitSale())->assertOk();
        app('auth')->forgetGuards();
        $this->actingAs($this->owner);

        $this->get(route('business.profit'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('business/profit')
            ->where('currency', 'USD')
            ->where('filters', ['store' => null, 'from' => '2026-11-01', 'to' => '2026-11-28'])
            ->where('figures.sales', '8.23')
            ->where('figures.profit', '3.23')
            ->where('covered_percent', 100)
            ->where('whole_business', null)
            ->where('presets.2', ['key' => 'this_week', 'from' => '2026-11-23', 'to' => '2026-11-28'])
            ->where('presets.4', ['key' => 'last_month', 'from' => '2026-10-01', 'to' => '2026-10-31']));

        $this->get(route('business.profit', ['from' => '2026-11-28', 'to' => '2026-11-28', 'store' => $this->shopId]))
            ->assertInertia(fn (Assert $page) => $page->where('figures.sales', '0.00')->where('covered_percent', null)->where('whole_business', '0.00'));
        $this->get(route('business.profit', ['from' => '2026-11-28', 'to' => '2026-11-27']))->assertSessionHasErrors('to');
    });

    it('links an item with no cost to its product', function () {
        $milk = stockItem($this->business, 'Milk', 'MLK');
        upload([
            ...profitSale(line: ['item_id' => $milk->id, 'name' => 'Milk']),
            ...profitSale(line: ['item_id' => null, 'name' => 'Key cutting', 'kind' => 'custom', 'total_minor' => 100, 'tax_minor' => 0]),
        ])->assertOk();
        app('auth')->forgetGuards();

        $this->actingAs($this->owner)->get(route('business.profit'))->assertInertia(fn (Assert $page) => $page
            ->where('uncosted_count', 2)
            ->where('uncosted_items.0', ['name' => 'Milk', 'product_id' => $milk->product_id, 'amount' => '8.23'])
            ->where('uncosted_items.1', ['name' => 'Key cutting', 'product_id' => null, 'amount' => '1.00']));
    });

    it('takes both See reports and See cost prices', function () {
        foreach ([[Permission::ViewReports], [Permission::ViewCostPrices], [Permission::ManageExpenses]] as $i => $permissions) {
            $this->actingAs(stockPerson($this->business, $permissions, "Person {$i}"))->get(route('business.profit'))->assertForbidden();
        }

        $this->actingAs(stockPerson($this->business, [Permission::ViewReports, Permission::ViewCostPrices], 'Both'))->get(route('business.profit'))->assertOk();

        $having = array_values(array_filter(SystemRole::cases(), fn (SystemRole $role): bool => array_diff(['reports.view', 'costs.view'], array_column($role->permissions(), 'value')) === []));
        expect($having)->toBe([SystemRole::Owner, SystemRole::Manager, SystemRole::Accountant]);
    });
});

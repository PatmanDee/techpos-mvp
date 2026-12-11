<?php

use App\Domain\Identity\Models\Membership;
use App\Domain\Stock\Models\StockLevel;
use App\Domain\Stock\Models\StockMovement;
use App\Domain\Stock\StockLedger;
use App\Domain\Stock\StockMove;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| ADR 0027 (INV-01, INV-02, spec 6.6.1): stock on hand is the sum of the
| ledger. stock_levels keeps that sum per shop and variant, updated in the
| same transaction as each movement by StockLedger::move(), and can always
| be rebuilt from the movements.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Shop A', 'HRE1', $this->owner);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->sole());
    [$this->device, $this->token] = syncDevice($this->business);
    [$this->otherDevice, $this->otherToken] = syncDevice($this->business, 'POS2');
    app(TenantContext::class)->forget();

    $this->bread = stockItem($this->business, 'Bread', 'BRD');
    $this->shop = firstShop($this->business);
});

/**
 * One sale of the bread, with its own ids.
 *
 * @return list<array<string, mixed>>
 */
function breadSale(string $quantity, string $receipt = 'HRE1-POS1-000001'): array
{
    return saleItems(
        sale: ['receipt_number' => $receipt],
        line: ['item_id' => test()->bread->id, 'quantity' => $quantity, 'unit_price_minor' => 950],
    );
}

function moveBread(string $quantity, string $reason = 'opening'): ?StockMovement
{
    return inBusiness(test()->business, fn () => app(StockLedger::class)->move(new StockMove(
        storeId: test()->shop->id,
        variantId: test()->bread->id,
        quantity: $quantity,
        reason: $reason,
        sourceType: 'adjustment',
        sourceId: (string) Str::uuid7(),
        sourceLineId: (string) Str::uuid7(),
        occurredAt: CarbonImmutable::parse('2026-11-27T08:00:00+02:00'),
    )));
}

it('keeps the moment of a movement given in another time zone', function () {
    moveBread('2');

    inBusiness($this->business);
    expect(StockMovement::query()->sole()->occurred_at->utc()->toIso8601String())->toBe('2026-11-27T06:00:00+00:00')
        ->and(StockLevel::query()->sole()->last_moved_at->utc()->toIso8601String())->toBe('2026-11-27T06:00:00+00:00');
});

it('moves the level with every sale, as the cashier who sold it', function () {
    upload(breadSale('1'))->assertOk();
    upload(breadSale('2', 'HRE1-POS1-000002'))->assertOk();

    expect(levelOf($this->business, $this->shop->id, $this->bread->id))->toBe('-3.000');

    inBusiness($this->business);
    expect(StockMovement::query()->pluck('membership_id')->unique()->all())->toBe([$this->ownerMembership->id])
        ->and(StockLevel::query()->sole()->last_moved_at->toIso8601String())->toBe('2026-11-27T08:15:00+00:00');
});

it('changes nothing when the same sale is uploaded again', function () {
    $items = breadSale('2');

    upload($items)->assertOk();
    upload($items)->assertOk();

    expect(levelOf($this->business, $this->shop->id, $this->bread->id))->toBe('-2.000');
});

it('writes a movement once, even when asked twice for the same source line', function () {
    $sourceLine = (string) Str::uuid7();
    $move = fn () => inBusiness($this->business, fn () => app(StockLedger::class)->move(new StockMove(
        storeId: $this->shop->id,
        variantId: $this->bread->id,
        quantity: '5',
        reason: 'opening',
        sourceType: 'adjustment',
        sourceId: (string) Str::uuid7(),
        sourceLineId: $sourceLine,
        occurredAt: CarbonImmutable::now(),
    )));

    expect($move())->toBeInstanceOf(StockMovement::class)
        ->and($move())->toBeNull()
        ->and(levelOf($this->business, $this->shop->id, $this->bread->id))->toBe('5.000');
});

it('puts stock back for a refund and a void', function () {
    $this->saleId = (string) Str::uuid7();
    $sale = saleItems(line: ['item_id' => $this->bread->id, 'quantity' => '2', 'unit_price_minor' => 475], saleId: $this->saleId);
    upload($sale)->assertOk();

    upload([[
        'op' => 'PUT',
        'table' => 'sale_voids',
        'id' => $voidId = (string) Str::uuid7(),
        'data' => [
            'id' => $voidId,
            'sale_id' => $this->saleId,
            'cashier_membership_id' => $this->ownerMembership->id,
            'approved_by_membership_id' => $this->ownerMembership->id,
            'reason' => 'Wrong items',
        ],
        'idempotency_key' => "sale_voids:{$voidId}",
        'device_ts' => '2026-11-27T10:20:00+02:00',
    ]])->assertOk();

    expect(levelOf($this->business, $this->shop->id, $this->bread->id))->toBe('0.000');
});

it('shows stock below zero when two offline tills sell the last 3 (spec acceptance: offline stock integrity)', function () {
    moveBread('3');

    upload(breadSale('3', 'HRE1-POS1-000001'))->assertOk();
    upload(breadSale('3', 'HRE1-POS2-000001'), $this->otherToken)->assertOk();

    inBusiness($this->business);
    expect(StockMovement::query()->where('source_type', 'sale')->count())->toBe(2)
        ->and(levelOf($this->business, $this->shop->id, $this->bread->id))->toBe('-3.000');
});

it('keeps each shop\'s stock apart', function () {
    $second = inBusiness($this->business, fn () => Store::query()->create(['name' => 'Bulawayo', 'code' => 'BYO1']));

    moveBread('4');
    inBusiness($this->business, fn () => app(StockLedger::class)->move(new StockMove(
        storeId: $second->id,
        variantId: $this->bread->id,
        quantity: '7',
        reason: 'opening',
        sourceType: 'adjustment',
        sourceId: (string) Str::uuid7(),
        sourceLineId: (string) Str::uuid7(),
        occurredAt: CarbonImmutable::now(),
    )));

    expect(levelOf($this->business, $this->shop->id, $this->bread->id))->toBe('4.000')
        ->and(levelOf($this->business, $second->id, $this->bread->id))->toBe('7.000');
});

it('rebuilds every level from the movements', function () {
    moveBread('10');
    upload(breadSale('1.5'))->assertOk();

    // A level gone wrong (it is only a running total, so it may be rewritten).
    inBusiness($this->business, fn () => DB::update('update stock_levels set quantity = 999'));

    Artisan::call('stock:rebuild-levels');

    expect(levelOf($this->business, $this->shop->id, $this->bread->id))->toBe('8.500');

    inBusiness($this->business, function () {
        $sums = DB::select('select store_id, variant_id, sum(quantity) as total from stock_movements group by store_id, variant_id');

        foreach ($sums as $sum) {
            expect(StockLevel::query()->where('store_id', $sum->store_id)->where('variant_id', $sum->variant_id)->sole()->quantity)
                ->toBe(number_format((float) $sum->total, 3, '.', ''));
        }
    });
});

it('rebuilds a level that had no row and removes one with no movements', function () {
    moveBread('2');
    inBusiness($this->business, function () {
        DB::delete('delete from stock_levels');
        StockLevel::query()->create(['store_id' => $this->shop->id, 'variant_id' => (string) Str::uuid7(), 'quantity' => '5', 'last_moved_at' => now()]);
    });

    Artisan::call('stock:rebuild-levels');

    inBusiness($this->business);
    expect(StockLevel::query()->count())->toBe(1)
        ->and(levelOf($this->business, $this->shop->id, $this->bread->id))->toBe('2.000');
});

describe('tenant isolation', function () {
    beforeEach(function () {
        moveBread('3');
        $this->b = createBusiness('Shop B', 'BYO1');
        inBusiness($this->b);
    });

    it('hides another business\'s levels', function () {
        expect(StockLevel::query()->count())->toBe(0)
            ->and(count(DB::select('select id from stock_levels where business_id = ?', [$this->business->id])))->toBe(0);
    });

    it('refuses to write a level for another business, even with raw SQL', function () {
        DB::transaction(fn () => DB::insert(
            'insert into stock_levels (id, business_id, store_id, variant_id, quantity, last_moved_at, updated_at) values (gen_random_uuid(), ?, ?, gen_random_uuid(), 1, now(), now())',
            [$this->business->id, $this->shop->id],
        ));
    })->throws(QueryException::class, 'row-level security');

    it('rebuilds each business on its own', function () {
        Artisan::call('stock:rebuild-levels');

        expect(levelOf($this->business, $this->shop->id, $this->bread->id))->toBe('3.000');
    });
});

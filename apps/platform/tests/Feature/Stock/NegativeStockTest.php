<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\SystemRole;
use App\Domain\Sales\Models\SaleFlag;
use App\Domain\Stock\NegativeStock;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use App\Features\TillStock;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;

/*
| POS-09, ADR 0027 part 8: what happens when a sale would take an item below
| zero is the owner's choice: allow it, warn the cashier (the default) or
| block the sale. The till enforces it before Charge; the server never
| refuses a completed sale, and in block mode flags one that took stock
| below zero. The till also learns from GET /api/v1/device whether the
| Stock tab is on (the Pennant flag TillStock, with the Inventory module).
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Tendai Moyo']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->sole());
    $this->shop = firstShop($this->business);
    $this->bread = stockItem($this->business, 'Bread', 'BRD', costMinor: 150);
});

function negativeStockOf(Business $business): NegativeStock
{
    return inBusiness($business, fn () => Business::query()->findOrFail($business->id)->negative_stock);
}

describe('the setting in the back office', function () {
    it('warns by default and shows on the business details page', function () {
        expect(negativeStockOf($this->business))->toBe(NegativeStock::Warn);

        $this->actingAs($this->owner)->get(route('business.details.edit'))
            ->assertInertia(fn ($page) => $page
                ->where('business.negative_stock', 'warn')
                ->where('negativeStockOptions', ['allow', 'warn', 'block']));
    });

    it('is saved and audited', function () {
        $this->actingAs($this->owner)->put(route('business.details.negative-stock'), ['negative_stock' => 'block'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('business.details.edit'));

        expect(negativeStockOf($this->business))->toBe(NegativeStock::Block)
            ->and(audited($this->business, 'business.negative_stock')->after)->toEqual(['from' => 'warn', 'to' => 'block']);
    });

    it('describes the change in Activity', function () {
        $this->actingAs($this->owner)->put(route('business.details.negative-stock'), ['negative_stock' => 'block'])->assertSessionHasNoErrors();

        $entries = $this->get(route('business.activity'))->viewData('page')['props']['entries'];

        expect(collect($entries)->pluck('summary'))->toContain('Set selling below zero to: block the sale');
    });

    it('writes nothing when nothing changed', function () {
        $this->actingAs($this->owner)->put(route('business.details.negative-stock'), ['negative_stock' => 'warn'])->assertSessionHasNoErrors();

        expect(inBusiness($this->business, fn () => AuditLogEntry::query()->where('action', 'business.negative_stock')->count()))->toBe(0);
    });

    it('refuses a value it does not know', function () {
        $this->actingAs($this->owner)->put(route('business.details.negative-stock'), ['negative_stock' => 'sometimes'])
            ->assertSessionHasErrors('negative_stock');

        expect(negativeStockOf($this->business))->toBe(NegativeStock::Warn);
    });

    it('is the owner\'s choice only', function () {
        $manager = User::factory()->create();
        addMember($this->business, $manager, SystemRole::Manager);
        app(TenantContext::class)->forget();

        $this->actingAs($manager)->put(route('business.details.negative-stock'), ['negative_stock' => 'allow'])->assertForbidden();

        expect(negativeStockOf($this->business))->toBe(NegativeStock::Warn);
    });
});

describe('a sale that takes stock below zero', function () {
    beforeEach(function () {
        [$this->device, $this->token] = syncDevice($this->business);
        app(TenantContext::class)->forget();
    });

    $sell = fn () => saleItems(line: ['item_id' => test()->bread->id]);

    it('is stored and flagged in block mode, never refused', function () use ($sell) {
        inBusiness($this->business, fn () => Business::query()->whereKey($this->business->id)->update(['negative_stock' => 'block']));
        $items = $sell();

        upload($items)->assertOk()
            ->assertJsonPath('acked', array_column($items, 'id'))
            ->assertJsonPath('flagged', [['id' => $items[0]['id'], 'reason' => 'stock_below_zero']]);

        inBusiness($this->business);
        $flag = SaleFlag::query()->sole();
        expect($flag->details)->toEqual(['items' => [['variant_id' => $this->bread->id, 'level' => '-1.000']]])
            ->and(levelOf($this->business, $this->shop->id, $this->bread->id))->toBe('-1.000');
    });

    it('is not flagged when there was enough stock', function () use ($sell) {
        inBusiness($this->business, fn () => Business::query()->whereKey($this->business->id)->update(['negative_stock' => 'block']));
        upload(tillOpening($this->bread->id, '3'))->assertOk();

        upload($sell())->assertOk()->assertJsonPath('flagged', []);
    });

    it('is not flagged when the owner only asks for a warning, or allows it', function (string $mode) use ($sell) {
        inBusiness($this->business, fn () => Business::query()->whereKey($this->business->id)->update(['negative_stock' => $mode]));

        upload($sell())->assertOk()->assertJsonPath('flagged', []);
    })->with(['warn', 'allow']);
});

/**
 * Opening stock from the till, so a sale has something to sell.
 *
 * @return list<array<string, mixed>>
 */
function tillOpening(string $variantId, string $quantity): array
{
    $id = (string) Str::uuid7();
    $lineId = (string) Str::uuid7();
    $at = '2026-11-27T08:00:00+02:00';

    return [
        ['op' => 'PUT', 'table' => 'stock_adjustments', 'id' => $id, 'idempotency_key' => "stock_adjustments:{$id}", 'device_ts' => $at,
            'data' => ['id' => $id, 'reason' => 'opening', 'note' => null, 'membership_id' => test()->ownerMembership->id]],
        ['op' => 'PUT', 'table' => 'stock_adjustment_lines', 'id' => $lineId, 'idempotency_key' => "stock_adjustment_lines:{$lineId}", 'device_ts' => $at,
            'data' => ['id' => $lineId, 'adjustment_id' => $id, 'position' => 1, 'variant_id' => $variantId, 'quantity' => $quantity]],
    ];
}

describe('what the till is told', function () {
    beforeEach(function () {
        [$this->device, $this->token] = syncDevice($this->business);
        app(TenantContext::class)->forget();
    });

    it('keeps the Stock tab off until the flag is on, and says the business has the Inventory module', function () {
        $show = fn () => $this->withToken($this->token)->getJson('/api/v1/device')->assertOk();

        $show()->assertJsonPath('features.till_stock', false)->assertJsonPath('modules.inventory', true);

        app('auth')->forgetGuards();
        Feature::for($this->business)->activate(TillStock::class);

        $show()->assertJsonPath('features.till_stock', true);
    });
});

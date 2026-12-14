<?php

use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\SystemRole;
use App\Domain\Stock\Actions\RunStockCount;
use App\Domain\Stock\CountKind;
use App\Domain\Stock\Data\CountData;
use App\Domain\Stock\Data\CountEntryData;
use App\Domain\Stock\Models\StockCount;
use App\Domain\Stock\Models\StockCountEntry;
use App\Domain\Stock\Models\StockCountItem;
use App\Domain\Stock\Models\StockCountLine;
use App\Domain\Stock\StockCountReport;
use App\Domain\Stock\StockLedger;
use App\Domain\Stock\StockMove;
use App\Domain\Sync\Models\SyncUploadItem;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use App\Features\TillStockCount;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;

/*
| Stage 5 slice 4b, ADR 0029 part 4b (CNT-02, CNT-03, CNT-04, CNT-05, ADR
| 0006): a till counts stock offline and its entries come in through sync
| upload, idempotent by the till's id, with the device, the person and the
| till's time. Entries add up with everyone else's in the item's round. An
| entry that cannot count (the count is posted or cancelled, the round is
| over, the item cannot be counted here) is stored with a flag and does not
| count; it is never refused. Only a count the business does not have is
| refused: there is nothing to store it against.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14T08:00:00+02:00'));
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Tendai Moyo']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->sole());
    $this->shop = firstShop($this->business);
    $this->bread = stockItem($this->business, 'Bread', 'BRD', costMinor: 150);
    $this->sugar = stockItem($this->business, 'Sugar', 'SUG', costMinor: 200, variant: ['unit' => 'kg']);
    $this->nails = stockItem($this->business, 'Nails', 'NLS');
    [$this->device, $this->token] = syncDevice($this->business);
    [$this->otherDevice, $this->otherToken] = syncDevice($this->business, 'POS2');
    app(TenantContext::class)->forget();
});

/**
 * Sets up and starts a count in the main shop (or another), as the owner.
 *
 * @param  list<string>|null  $variantIds  A partial count of these items; a full count when null.
 */
function tillCount(?array $variantIds = null, ?string $storeId = null): StockCount
{
    return inBusiness(test()->business, function () use ($variantIds, $storeId) {
        $counts = app(RunStockCount::class);
        $count = $counts->create(new CountData(
            id: (string) Str::uuid7(),
            storeId: $storeId ?? test()->shop->id,
            kind: $variantIds === null ? CountKind::Full : CountKind::Partial,
            categoryIds: [],
            supplierIds: [],
            variantIds: $variantIds ?? [],
            size: RunStockCount::DEFAULT_CYCLE,
            blind: true,
            recountOverQuantity: null,
            recountOverValueMinor: null,
            note: null,
        ), test()->ownerMembership);

        return $counts->start($count, test()->ownerMembership);
    });
}

/**
 * One entry as a till uploads it. Defaults: the owner counted 3 loaves in
 * round 1 at 09:30 Harare time.
 *
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function tillEntry(StockCount|string $count, array $data = [], string $at = '2026-12-14T09:30:00+02:00'): array
{
    $id = $data['id'] ?? (string) Str::uuid7();

    return [
        'op' => 'PUT',
        'table' => 'stock_count_entries',
        'id' => $id,
        'data' => array_merge([
            'id' => $id,
            'count_id' => is_string($count) ? $count : $count->id,
            'variant_id' => test()->bread->id,
            'round' => 1,
            'quantity' => '3',
            'membership_id' => test()->ownerMembership->id,
            'occurred_at' => $at,
        ], $data),
        'idempotency_key' => "stock_count_entries:{$id}:PUT:1",
        'device_ts' => $at,
    ];
}

/**
 * What the count has for an item now: the total of its entries that count.
 */
function countedNow(StockCount $count, string $variantId): ?string
{
    return inBusiness(test()->business, function () use ($count, $variantId) {
        foreach (app(StockCountReport::class)->rows($count->fresh() ?? $count, 'USD') as $row) {
            if ($row->item->variant_id === $variantId) {
                return $row->counted === null ? null : (string) $row->counted;
            }
        }

        return null;
    });
}

function entryFlag(string $id): ?string
{
    return inBusiness(test()->business, fn () => StockCountEntry::query()->findOrFail($id)->flag);
}

describe('an entry from a till (CNT-02, CNT-03)', function () {
    it('is stored with the till, the person, the round and the till\'s time, and counts', function () {
        $count = tillCount();
        $item = tillEntry($count);

        upload([$item])->assertOk()->assertExactJson(['acked' => [$item['id']], 'flagged' => []]);

        $entry = inBusiness($this->business, fn () => StockCountEntry::query()->sole());
        expect($entry)
            ->id->toBe($item['id'])
            ->count_id->toBe($count->id)
            ->variant_id->toBe($this->bread->id)
            ->round->toBe(1)
            ->quantity->toBe('3.000')
            ->membership_id->toBe($this->ownerMembership->id)
            ->device_id->toBe($this->device->id)
            ->flag->toBeNull()
            ->occurred_at->toIso8601String()->toBe('2026-12-14T07:30:00+00:00')
            ->and(countedNow($count, $this->bread->id))->toBe('3.000');
    });

    it('saves an entry sent twice once, under the same or a new key', function () {
        $count = tillCount();
        $item = tillEntry($count);

        upload([$item])->assertOk();
        upload([$item])->assertOk()->assertJsonPath('acked', [$item['id']]);
        upload([[...$item, 'idempotency_key' => 'stock_count_entries:'.$item['id'].':PUT:2']])->assertOk()->assertJsonPath('acked', [$item['id']]);

        expect(inBusiness($this->business, fn () => StockCountEntry::query()->count()))->toBe(1)
            ->and(countedNow($count, $this->bread->id))->toBe('3.000');
    });

    it('takes many entries in one upload, in order', function () {
        $count = tillCount();
        $items = [tillEntry($count, ['quantity' => '1']), tillEntry($count, ['quantity' => '1']), tillEntry($count, ['quantity' => '5'])];

        upload($items)->assertOk()->assertJsonPath('acked', array_column($items, 'id'))->assertJsonPath('flagged', []);

        expect(countedNow($count, $this->bread->id))->toBe('7.000');
    });

    it('adds up with another till and the back office within the round', function () {
        $count = tillCount();

        upload([tillEntry($count, ['quantity' => '4'])])->assertOk();
        upload([tillEntry($count, ['quantity' => '2'])], $this->otherToken)->assertOk();
        inBusiness($this->business, fn () => app(RunStockCount::class)->record($count, new CountEntryData((string) Str::uuid7(), $this->bread->id, '1'), $this->ownerMembership));

        expect(countedNow($count, $this->bread->id))->toBe('7.000')
            ->and(inBusiness($this->business, fn () => StockCountEntry::query()->whereNotNull('device_id')->distinct()->count('device_id')))->toBe(2);
    });

    it('takes back an earlier entry with a negative one ("your count" changed)', function () {
        $count = tillCount();

        upload([tillEntry($count, ['quantity' => '5']), tillEntry($count, ['quantity' => '-2'])])->assertOk()->assertJsonPath('flagged', []);

        expect(countedNow($count, $this->bread->id))->toBe('3.000');
    });

    it('takes zero as a count ("none here")', function () {
        $count = tillCount();

        upload([tillEntry($count, ['quantity' => '0'])])->assertOk()->assertJsonPath('flagged', []);

        expect(countedNow($count, $this->bread->id))->toBe('0.000');
    });

    it('adds an item counted outside the scope to the count', function () {
        $count = tillCount([$this->bread->id]);

        upload([tillEntry($count, ['variant_id' => $this->nails->id])])->assertOk()->assertJsonPath('flagged', []);

        $item = inBusiness($this->business, fn () => StockCountItem::query()->where('variant_id', $this->nails->id)->sole());
        expect($item->count_id)->toBe($count->id)
            ->and($item->added_during_count)->toBeTrue()
            ->and(countedNow($count, $this->nails->id))->toBe('3.000');
    });

    it('counts an entry that arrives while the count is in review, made offline while counting', function () {
        $count = tillCount();
        inBusiness($this->business, fn () => app(RunStockCount::class)->finish($count, $this->ownerMembership));

        upload([tillEntry($count, at: '2026-12-14T07:50:00+02:00')])->assertOk()->assertJsonPath('flagged', []);

        expect(countedNow($count, $this->bread->id))->toBe('3.000');
    });

    it('takes a fraction of an item sold by weight', function () {
        $count = tillCount();

        upload([tillEntry($count, ['variant_id' => $this->sugar->id, 'quantity' => '2.25'])])->assertOk()->assertJsonPath('flagged', []);

        expect(countedNow($count, $this->sugar->id))->toBe('2.250');
    });

    it('stores a person the business does not know as nobody, and still counts the entry', function () {
        $count = tillCount();
        $item = tillEntry($count, ['membership_id' => (string) Str::uuid7()]);

        upload([$item])->assertOk()->assertJsonPath('flagged', []);

        expect(inBusiness($this->business, fn () => StockCountEntry::query()->sole()->membership_id))->toBeNull()
            ->and(countedNow($count, $this->bread->id))->toBe('3.000');
    });

    it('counts an entry from a person whose role no longer counts stock (ADR 0006: checked, never refused)', function () {
        $count = tillCount();
        $cashier = addMember($this->business, User::factory()->create(['name' => 'Rudo']), SystemRole::Cashier);
        app(TenantContext::class)->forget();

        upload([tillEntry($count, ['membership_id' => $cashier->id])])->assertOk()->assertJsonPath('flagged', []);

        expect(countedNow($count, $this->bread->id))->toBe('3.000');
    });
});

describe('when it was counted (CNT-05)', function () {
    it('dates the item by the till\'s time, so a sale after counting is not expected', function () {
        $count = tillCount([$this->bread->id]);
        countMoveAt($this->bread->id, '10', '2026-12-13T12:00:00+02:00', 'received');
        countMoveAt($this->bread->id, '-1', '2026-12-14T10:00:00+02:00');

        // Counted offline at 09:30; uploaded at 11:00, after the sale at 10:00.
        $this->travelTo(CarbonImmutable::parse('2026-12-14T11:00:00+02:00'));
        upload([tillEntry($count, ['quantity' => '9'], '2026-12-14T09:30:00+02:00')])->assertOk();

        inBusiness($this->business, function () use ($count) {
            $counts = app(RunStockCount::class);
            $counts->finish($count, $this->ownerMembership);
            $counts->post($count, $this->ownerMembership, 'USD');
        });

        $line = inBusiness($this->business, fn () => StockCountLine::query()->sole());
        expect($line->counted_at->toIso8601String())->toBe('2026-12-14T07:30:00+00:00')
            ->and($line->expected)->toBe('10.000')
            ->and($line->counted)->toBe('9.000')
            ->and($line->variance)->toBe('-1.000')
            ->and(levelOf($this->business, $this->shop->id, $this->bread->id))->toBe('8.000');
    });
});

describe('what cannot count is flagged, never refused (ADR 0006)', function () {
    it('flags an entry for a posted count "late", and it does not count', function () {
        $count = tillCount();
        inBusiness($this->business, function () use ($count) {
            $counts = app(RunStockCount::class);
            $counts->record($count, new CountEntryData((string) Str::uuid7(), $this->bread->id, '2'), $this->ownerMembership);
            $counts->finish($count, $this->ownerMembership);
            $counts->post($count, $this->ownerMembership, 'USD');
        });
        $item = tillEntry($count);

        upload([$item])->assertOk()->assertExactJson(['acked' => [$item['id']], 'flagged' => [['id' => $item['id'], 'reason' => 'late']]]);

        expect(entryFlag($item['id']))->toBe('late')
            ->and(countedNow($count, $this->bread->id))->toBe('2.000')
            ->and(inBusiness($this->business, fn () => StockCountLine::query()->sole()->counted))->toBe('2.000');
    });

    it('flags an entry for a cancelled count "cancelled"', function () {
        $count = tillCount();
        inBusiness($this->business, fn () => app(RunStockCount::class)->cancel($count, $this->ownerMembership));
        $item = tillEntry($count);

        upload([$item])->assertOk()->assertJsonPath('flagged', [['id' => $item['id'], 'reason' => 'cancelled']]);

        expect(entryFlag($item['id']))->toBe('cancelled');
    });

    it('flags an entry for an earlier round "old_round" after a recount', function () {
        $count = tillCount();
        inBusiness($this->business, function () use ($count) {
            $counts = app(RunStockCount::class);
            $counts->record($count, new CountEntryData((string) Str::uuid7(), $this->bread->id, '2'), $this->ownerMembership);
            $counts->finish($count, $this->ownerMembership);
            $counts->recount($count, [$this->bread->id], $this->ownerMembership);
        });
        $old = tillEntry($count, ['round' => 1]);
        $new = tillEntry($count, ['round' => 2, 'quantity' => '4']);

        upload([$old, $new])->assertOk()->assertJsonPath('flagged', [['id' => $old['id'], 'reason' => 'old_round']]);

        expect(entryFlag($old['id']))->toBe('old_round')
            ->and(entryFlag($new['id']))->toBeNull()
            ->and(countedNow($count, $this->bread->id))->toBe('4.000');
    });

    it('flags a round the item has not reached', function () {
        $count = tillCount();
        $item = tillEntry($count, ['round' => 3]);

        upload([$item])->assertOk()->assertJsonPath('flagged', [['id' => $item['id'], 'reason' => 'unknown_round']]);

        expect(countedNow($count, $this->bread->id))->toBeNull();
    });

    it('flags an entry for a count in another shop "other_shop"', function () {
        $avondale = inBusiness($this->business, fn () => Store::query()->create(['name' => 'Avondale', 'code' => 'AVD1']));
        $count = tillCount(storeId: $avondale->id);
        $item = tillEntry($count);

        upload([$item])->assertOk()->assertJsonPath('flagged', [['id' => $item['id'], 'reason' => 'other_shop']]);

        expect(countedNow($count, $this->bread->id))->toBeNull();
    });

    it('flags an item that keeps no stock "not_tracked", and does not add it', function () {
        $service = stockItem($this->business, 'Delivery', 'DLV', variant: ['track_stock' => false]);
        $count = tillCount([$this->bread->id]);
        $item = tillEntry($count, ['variant_id' => $service->id]);

        upload([$item])->assertOk()->assertJsonPath('flagged', [['id' => $item['id'], 'reason' => 'not_tracked']]);

        expect(inBusiness($this->business, fn () => StockCountItem::query()->where('variant_id', $service->id)->exists()))->toBeFalse();
    });

    it('flags an item the business does not have, or has archived, "unknown_item"', function () {
        $theirs = stockItem(createBusiness('Shop B', 'BYO1'), 'Their bread', 'TBR');
        inBusiness($this->business, fn () => $this->nails->forceFill(['archived_at' => now()])->save());
        $count = tillCount([$this->bread->id]);
        $foreign = tillEntry($count, ['variant_id' => $theirs->id]);
        $archived = tillEntry($count, ['variant_id' => $this->nails->id]);

        upload([$foreign, $archived])->assertOk()->assertJsonPath('flagged', [
            ['id' => $foreign['id'], 'reason' => 'unknown_item'],
            ['id' => $archived['id'], 'reason' => 'unknown_item'],
        ]);
    });

    it('counts an item already on the list even if it was archived since', function () {
        $count = tillCount([$this->bread->id]);
        inBusiness($this->business, fn () => $this->bread->forceFill(['archived_at' => now()])->save());

        upload([tillEntry($count)])->assertOk()->assertJsonPath('flagged', []);

        expect(countedNow($count, $this->bread->id))->toBe('3.000');
    });

    it('flags an item another open count in the shop holds "other_count"', function () {
        $count = tillCount([$this->bread->id]);
        tillCount([$this->nails->id]);
        $item = tillEntry($count, ['variant_id' => $this->nails->id]);

        upload([$item])->assertOk()->assertJsonPath('flagged', [['id' => $item['id'], 'reason' => 'other_count']]);

        expect(inBusiness($this->business, fn () => StockCountItem::query()->where('count_id', $count->id)->count()))->toBe(1);
    });

    it('flags a fraction of an item sold each "invalid_quantity"', function () {
        $count = tillCount();
        $item = tillEntry($count, ['quantity' => '1.5']);

        upload([$item])->assertOk()->assertJsonPath('flagged', [['id' => $item['id'], 'reason' => 'invalid_quantity']]);

        expect(countedNow($count, $this->bread->id))->toBeNull();
    });

    it('flags an entry that would take the round below zero "below_zero"', function () {
        $count = tillCount();
        $first = tillEntry($count, ['quantity' => '2']);
        $minus = tillEntry($count, ['quantity' => '-3']);

        upload([$first, $minus])->assertOk()->assertJsonPath('flagged', [['id' => $minus['id'], 'reason' => 'below_zero']]);

        expect(countedNow($count, $this->bread->id))->toBe('2.000');
    });

    it('refuses an entry for a count the business does not have, and stores nothing', function () {
        $item = tillEntry((string) Str::uuid7());

        upload([$item])->assertOk()->assertJsonPath('flagged', [['id' => $item['id'], 'reason' => 'unknown_count']]);

        expect(inBusiness($this->business, fn () => StockCountEntry::query()->count()))->toBe(0)
            ->and(SyncUploadItem::query()->withoutGlobalScopes()->where('row_id', $item['id'])->sole()->status)->toBe(SyncUploadItem::REFUSED);
    });

    it('refuses an entry for another business\'s count', function () {
        $other = createBusiness('Shop B', 'BYO1');
        $theirs = inBusiness($other, fn () => StockCount::query()->forceCreate([
            'number' => 1, 'store_id' => firstShop($other)->id, 'kind' => 'full', 'scope' => [], 'status' => 'counting',
        ]));
        $item = tillEntry($theirs->id);

        upload([$item])->assertOk()->assertJsonPath('flagged', [['id' => $item['id'], 'reason' => 'unknown_count']]);

        expect(inBusiness($other, fn () => StockCountEntry::query()->count()))->toBe(0);
    });

    it('refuses an entry whose quantity is not a decimal string', function () {
        $count = tillCount();
        $item = tillEntry($count, ['quantity' => 2.5]);

        upload([$item])->assertOk()->assertJsonPath('flagged', [['id' => $item['id'], 'reason' => 'invalid']]);
    });

    it('refuses a change to an entry: entries are append-only', function () {
        $count = tillCount();
        $item = tillEntry($count);
        upload([$item])->assertOk();

        upload([[...$item, 'op' => 'PATCH', 'idempotency_key' => 'patch-1']])->assertOk()
            ->assertJsonPath('flagged', [['id' => $item['id'], 'reason' => 'append_only']]);
    });

    it('cannot be written for another business, even with raw SQL', function () {
        $count = tillCount();
        $b = createBusiness('Shop B', 'BYO1');
        inBusiness($b);

        DB::transaction(fn () => DB::insert(
            'insert into stock_count_entries (id, business_id, count_id, variant_id, round, quantity, occurred_at) values (gen_random_uuid(), ?, ?, ?, 1, 1, now())',
            [$this->business->id, $count->id, $this->bread->id],
        ));
    })->throws(QueryException::class, 'row-level security');
});

describe('in the back office', function () {
    it('says how many till entries did not count, and why, on the count page', function () {
        $count = tillCount();
        upload([tillEntry($count, ['quantity' => '2'])])->assertOk();
        inBusiness($this->business, function () use ($count) {
            $counts = app(RunStockCount::class);
            $counts->finish($count, $this->ownerMembership);
            $counts->post($count, $this->ownerMembership, 'USD');
        });
        upload([tillEntry($count), tillEntry($count, ['quantity' => '1'])])->assertOk();
        upload([tillEntry($count, ['quantity' => '1.5'])], $this->otherToken)->assertOk();
        app(TenantContext::class)->forget();

        $this->actingAs($this->owner)->get(route('business.stock.counts.show', $count->id))
            ->assertInertia(fn ($page) => $page
                ->where('notCounted', [['reason' => 'late', 'entries' => 3]])
                ->where('items.0.counted', '2'));
    });

    it('lists nothing when every entry counted', function () {
        $count = tillCount();
        upload([tillEntry($count)])->assertOk();
        app(TenantContext::class)->forget();

        $this->actingAs($this->owner)->get(route('business.stock.counts.show', $count->id))
            ->assertInertia(fn ($page) => $page->where('notCounted', []));
    });
});

describe('on the device', function () {
    it('keeps counting on the till off until the flag is on, and needs the Inventory module', function () {
        $show = fn () => $this->withToken($this->token)->getJson('/api/v1/device')->assertOk();

        $show()->assertJsonPath('features.till_stock_count', false);

        app('auth')->forgetGuards();
        Feature::for($this->business)->activate(TillStockCount::class);

        $show()->assertJsonPath('features.till_stock_count', true);
    });
});

/**
 * Moves stock in the main shop at a time, as a sale or delivery would.
 */
function countMoveAt(string $variantId, string $quantity, string $at, string $type = 'sale'): void
{
    inBusiness(test()->business, fn () => app(StockLedger::class)->move(new StockMove(
        storeId: test()->shop->id,
        variantId: $variantId,
        quantity: $quantity,
        reason: $type,
        sourceType: $type,
        sourceId: (string) Str::uuid7(),
        sourceLineId: (string) Str::uuid7(),
        occurredAt: CarbonImmutable::parse($at),
    )));
}

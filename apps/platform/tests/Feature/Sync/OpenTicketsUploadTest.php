<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\SystemRole;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleFlag;
use App\Domain\Sync\Models\SyncUploadItem;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Tickets\Models\OpenTicket;
use App\Domain\Tickets\Models\OpenTicketVersion;
use App\Features\TillOpenTickets;
use App\Features\TillTicketMerge;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;

/*
| Stage 5 slice 6a, ADR 0030 (TKT-01, TKT-02, TKT-03, ADR 0006): an open
| ticket is a saved cart with no money taken. The till uploads the ticket
| once and then an append-only version for each save, each time a till
| opens it, and once when it is paid or deleted. The server keeps every
| version, works out whether the ticket is open, paid or deleted, flags what
| does not add up and never refuses a version for what it says. A sale that
| pays a ticket another till already closed stands, flagged.
*/

const TICKET_AT = '2026-12-14T10:00:00+02:00';

/**
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function ticketItem(string $table, array $data, string $at = TICKET_AT, string $op = 'PUT'): array
{
    return [
        'op' => $op,
        'table' => $table,
        'id' => $data['id'],
        'data' => $data,
        'idempotency_key' => "{$table}:{$data['id']}:{$op}",
        'device_ts' => $at,
    ];
}

/**
 * Two loaves at USD 4.75, as the till's cart keeps them.
 *
 * @return array<string, mixed>
 */
function ticketCart(int $price = 475, string $quantity = '2'): array
{
    return [
        'lines' => [[
            'key' => test()->bread.':',
            'variantId' => test()->bread,
            'packId' => null,
            'name' => 'Bread',
            'unit' => 'each',
            'unitPrice' => ['currency' => 'USD', 'minor' => $price],
            'quantity' => $quantity,
            'taxCategory' => ['code' => 'standard', 'rate' => '15.5'],
            'kind' => 'item',
        ]],
        'cartDiscount' => null,
        'level' => 'retail',
        'levelApprovedBy' => null,
    ];
}

/**
 * A new ticket and its first version, as one till transaction.
 *
 * @return list<array<string, mixed>>
 */
function newTicket(array $version = [], ?string $ticketId = null, string $at = TICKET_AT, ?string $membershipId = null, int $number = 7): array
{
    $ticketId ??= test()->ticketId;
    $membershipId ??= test()->ownerMembership->id;

    return [
        ticketItem('open_tickets', [
            'id' => $ticketId,
            'number' => $number,
            'created_by_membership_id' => $membershipId,
        ], $at),
        ticketVersion(array_merge(['ticket_id' => $ticketId, 'membership_id' => $membershipId], $version), $at),
    ];
}

/**
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function ticketVersion(array $data = [], string $at = TICKET_AT): array
{
    return ticketItem('open_ticket_versions', array_merge([
        'id' => (string) Str::uuid7(),
        'ticket_id' => test()->ticketId,
        'kind' => 'save',
        'based_on_id' => null,
        'name' => 'Table 4',
        'currency' => 'USD',
        'cart' => ticketCart(),
        'total_minor' => 950,
        'membership_id' => test()->ownerMembership->id,
    ], $data), $at);
}

/**
 * @return list<string>
 */
function ticketFlags(string $versionId): array
{
    $flag = OpenTicketVersion::query()->findOrFail($versionId)->flag;

    return $flag === null ? [] : [$flag];
}

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Shop A', 'HRE1', $this->owner);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->sole());
    [$this->device, $this->token] = syncDevice($this->business);
    [$this->device2, $this->token2] = syncDevice($this->business, 'POS2');
    app(TenantContext::class)->forget();

    $this->ticketId = (string) Str::uuid7();
    $this->bread = (string) Str::uuid7();
});

describe('saving a ticket (TKT-01)', function () {
    it('stores the ticket and its first version with the till, shop and time', function () {
        $items = newTicket();

        upload($items)->assertOk()->assertExactJson(['acked' => array_column($items, 'id'), 'flagged' => []]);

        inBusiness($this->business);
        $ticket = OpenTicket::query()->sole();
        $version = OpenTicketVersion::query()->sole();

        expect($ticket->id)->toBe($this->ticketId)
            ->and($ticket->number)->toBe(7)
            ->and($ticket->store_id)->toBe($this->device->store_id)
            ->and($ticket->device_id)->toBe($this->device->id)
            ->and($ticket->status->value)->toBe('open')
            ->and($ticket->closed_at)->toBeNull()
            ->and($ticket->device_created_at->toIso8601String())->toBe('2026-12-14T08:00:00+00:00')
            ->and($version->kind->value)->toBe('save')
            ->and($version->device_id)->toBe($this->device->id)
            ->and($version->device_name)->toBe('Test phone')
            ->and($version->name)->toBe('Table 4')
            ->and($version->total_minor)->toBe(950)
            ->and($version->cart)->toEqual(ticketCart())
            ->and($version->occurred_at->toIso8601String())->toBe('2026-12-14T08:00:00+00:00');
    });

    it('stores a later save on another till as a new version, and both stay', function () {
        upload(newTicket())->assertOk();
        $first = inBusiness($this->business, fn () => OpenTicketVersion::query()->sole()->id);
        $edit = ticketVersion(['based_on_id' => $first, 'cart' => ticketCart(quantity: '3'), 'total_minor' => 1425], '2026-12-14T10:05:00+02:00');

        upload([$edit], $this->token2)->assertOk()->assertJsonPath('flagged', []);

        inBusiness($this->business);
        expect(OpenTicketVersion::query()->count())->toBe(2)
            ->and(OpenTicketVersion::query()->findOrFail($edit['id'])->device_id)->toBe($this->device2->id)
            ->and(OpenTicket::query()->sole()->status->value)->toBe('open');
    });

    it('records a till opening the ticket, so another till can say so', function () {
        upload(newTicket())->assertOk();
        $open = ticketVersion(['kind' => 'open', 'cart' => null, 'currency' => null, 'total_minor' => null, 'name' => null]);

        upload([$open], $this->token2)->assertOk()->assertJsonPath('flagged', []);

        expect(inBusiness($this->business, fn () => OpenTicketVersion::query()->findOrFail($open['id'])->kind->value))->toBe('open');
    });

    it('saves nothing twice when the same upload is sent again', function () {
        $items = newTicket();
        upload($items)->assertOk();
        upload($items)->assertOk()->assertJsonPath('flagged', []);

        inBusiness($this->business);
        expect(OpenTicket::query()->count())->toBe(1)
            ->and(OpenTicketVersion::query()->count())->toBe(1);
    });
});

describe('what the server refuses', function () {
    it('refuses a change to a ticket or a version: both are written once', function () {
        $items = newTicket();
        upload($items)->assertOk();

        upload([
            [...$items[0], 'op' => 'PATCH', 'idempotency_key' => 'patch-ticket'],
            [...$items[1], 'op' => 'DELETE', 'idempotency_key' => 'delete-version'],
        ])->assertOk()->assertJsonPath('flagged', [
            ['id' => $items[0]['id'], 'reason' => 'append_only'],
            ['id' => $items[1]['id'], 'reason' => 'append_only'],
        ]);
    });

    it('refuses a version for a ticket the business does not have', function () {
        $version = ticketVersion();

        upload([$version])->assertOk()->assertJsonPath('flagged', [['id' => $version['id'], 'reason' => 'unknown_ticket']]);

        expect(inBusiness($this->business, fn () => OpenTicketVersion::query()->count()))->toBe(0)
            ->and(SyncUploadItem::query()->withoutGlobalScopes()->where('row_id', $version['id'])->sole()->status)->toBe(SyncUploadItem::REFUSED);
    });

    it('refuses a version for another business\'s ticket', function () {
        $other = createBusiness('Shop B', 'BYO1');
        [, $otherToken] = syncDevice($other);
        upload(newTicket(), $otherToken)->assertOk();
        $version = ticketVersion();

        upload([$version])->assertOk()->assertJsonPath('flagged', [['id' => $version['id'], 'reason' => 'unknown_ticket']]);
    });

    it('refuses a cart with a price that is not whole minor units (ADR 0002)', function () {
        $cart = ticketCart();
        $cart['lines'][0]['unitPrice']['minor'] = 4.75;
        $items = newTicket(['cart' => $cart]);

        upload($items)->assertOk()->assertJsonPath('flagged', [['id' => $items[1]['id'], 'reason' => 'invalid']]);
    });

    it('refuses a save without its cart, and a total that is not an integer', function () {
        upload(newTicket())->assertOk();
        $noCart = ticketVersion(['cart' => null]);
        $floatTotal = ticketVersion(['total_minor' => 9.5]);

        upload([$noCart, $floatTotal])->assertOk()->assertJsonPath('flagged', [
            ['id' => $noCart['id'], 'reason' => 'invalid'],
            ['id' => $floatTotal['id'], 'reason' => 'invalid'],
        ]);
    });

    it('cannot be written for another business, even with raw SQL', function () {
        upload(newTicket())->assertOk();
        $b = createBusiness('Shop B', 'BYO1');
        inBusiness($b);

        DB::transaction(fn () => DB::insert(
            "insert into open_ticket_versions (id, business_id, ticket_id, kind, occurred_at) values (gen_random_uuid(), ?, ?, 'open', now())",
            [$this->business->id, $this->ticketId],
        ));
    })->throws(QueryException::class, 'row-level security');

    it('keeps versions append-only in the database (ADR 0004)', function () {
        upload(newTicket())->assertOk();
        inBusiness($this->business);

        DB::transaction(fn () => DB::update("update open_ticket_versions set name = 'Changed'"));
    })->throws(QueryException::class);
});

describe('paying a ticket', function () {
    it('closes the ticket with the sale that paid it', function () {
        upload(newTicket())->assertOk();
        $saleId = (string) Str::uuid7();
        $paid = ticketVersion(['kind' => 'paid', 'sale_id' => $saleId, 'cart' => null, 'currency' => null, 'total_minor' => null, 'name' => null], '2026-12-14T10:20:00+02:00');

        upload([...saleItems(saleId: $saleId), $paid])->assertOk()->assertJsonPath('flagged', []);

        inBusiness($this->business);
        $ticket = OpenTicket::query()->sole();
        expect($ticket->status->value)->toBe('paid')
            ->and($ticket->closed_at?->toIso8601String())->toBe('2026-12-14T08:20:00+00:00')
            ->and(OpenTicketVersion::query()->findOrFail($paid['id'])->sale_id)->toBe($saleId);
    });

    it('keeps a second sale of the same ticket, flagged on the sale and the version (ADR 0006)', function () {
        upload(newTicket())->assertOk();
        $first = (string) Str::uuid7();
        $second = (string) Str::uuid7();
        $paid = fn (string $saleId) => ticketVersion(['kind' => 'paid', 'sale_id' => $saleId, 'cart' => null, 'currency' => null, 'total_minor' => null, 'name' => null]);
        upload([...saleItems(saleId: $first), $paid($first)])->assertOk();
        $again = $paid($second);

        upload([...saleItems(['receipt_number' => 'HRE1-POS2-000001'], saleId: $second), $again], $this->token2)
            ->assertOk()
            ->assertJsonFragment(['id' => $again['id'], 'reason' => 'ticket_closed']);

        inBusiness($this->business);
        expect(Sale::query()->count())->toBe(2)
            ->and(SaleFlag::query()->where('sale_id', $second)->pluck('reason')->map->value->all())->toBe(['ticket_closed'])
            ->and(ticketFlags($again['id']))->toBe(['ticket_closed'])
            ->and(OpenTicket::query()->sole()->status->value)->toBe('paid');
    });
});

describe('edits that arrive late or from two tills', function () {
    it('flags a save that arrives after the ticket was paid, and keeps it', function () {
        upload(newTicket())->assertOk();
        $saleId = (string) Str::uuid7();
        upload([...saleItems(saleId: $saleId), ticketVersion(['kind' => 'paid', 'sale_id' => $saleId, 'cart' => null, 'currency' => null, 'total_minor' => null, 'name' => null])])->assertOk();
        $late = ticketVersion([], '2026-12-13T09:00:00+02:00');

        upload([$late], $this->token2)->assertOk()->assertJsonPath('flagged', [['id' => $late['id'], 'reason' => 'ticket_closed']]);

        inBusiness($this->business);
        expect(ticketFlags($late['id']))->toBe(['ticket_closed'])
            ->and(OpenTicket::query()->sole()->status->value)->toBe('paid');
    });

    it('flags the second of two saves made from the same version on two tills', function () {
        upload(newTicket())->assertOk();
        $base = inBusiness($this->business, fn () => OpenTicketVersion::query()->sole()->id);
        $mine = ticketVersion(['based_on_id' => $base, 'cart' => ticketCart(quantity: '3'), 'total_minor' => 1425]);
        $theirs = ticketVersion(['based_on_id' => $base, 'cart' => ticketCart(quantity: '1'), 'total_minor' => 475]);

        upload([$mine])->assertOk()->assertJsonPath('flagged', []);
        upload([$theirs], $this->token2)->assertOk()->assertJsonPath('flagged', [['id' => $theirs['id'], 'reason' => 'ticket_two_tills']]);

        inBusiness($this->business);
        expect(OpenTicketVersion::query()->count())->toBe(3);
    });
});

describe('deleting a ticket (LPV-01, LPV-03)', function () {
    it('lets the cashier who saved it delete it alone within ten minutes', function () {
        $cashier = inBusiness($this->business, fn () => addMember($this->business, User::factory()->create(), SystemRole::Cashier));
        upload(newTicket(membershipId: $cashier->id))->assertOk();
        $delete = ticketVersion(['kind' => 'deleted', 'membership_id' => $cashier->id, 'cart' => null, 'currency' => null, 'total_minor' => null, 'name' => null], '2026-12-14T10:09:00+02:00');

        upload([$delete])->assertOk()->assertJsonPath('flagged', []);

        inBusiness($this->business);
        expect(OpenTicket::query()->sole()->status->value)->toBe('deleted');
    });

    it('flags a cashier deleting a ticket later without a manager\'s approval, and still deletes it', function () {
        $cashier = inBusiness($this->business, fn () => addMember($this->business, User::factory()->create(), SystemRole::Cashier));
        upload(newTicket(membershipId: $cashier->id))->assertOk();
        $delete = ticketVersion(['kind' => 'deleted', 'membership_id' => $cashier->id, 'reason' => 'Customer left', 'cart' => null, 'currency' => null, 'total_minor' => null, 'name' => null], '2026-12-14T10:30:00+02:00');

        upload([$delete])->assertOk()->assertJsonPath('flagged', [['id' => $delete['id'], 'reason' => 'ticket_approval_missing']]);

        inBusiness($this->business);
        expect(OpenTicket::query()->sole()->status->value)->toBe('deleted')
            ->and(ticketFlags($delete['id']))->toBe(['ticket_approval_missing']);
    });

    it('takes a manager\'s approval, or a person who may void, for anyone else\'s ticket', function () {
        $cashier = inBusiness($this->business, fn () => addMember($this->business, User::factory()->create(), SystemRole::Cashier));
        upload(newTicket())->assertOk();
        $delete = ticketVersion([
            'kind' => 'deleted', 'membership_id' => $cashier->id, 'approved_by_membership_id' => $this->ownerMembership->id,
            'reason' => 'Customer left', 'cart' => null, 'currency' => null, 'total_minor' => null, 'name' => null,
        ]);

        upload([$delete])->assertOk()->assertJsonPath('flagged', []);
    });

    it('lets a person who may void delete any ticket alone, with a reason', function () {
        $cashier = inBusiness($this->business, fn () => addMember($this->business, User::factory()->create(), SystemRole::Cashier));
        upload(newTicket(membershipId: $cashier->id))->assertOk();
        $delete = ticketVersion(['kind' => 'deleted', 'reason' => 'Duplicate', 'cart' => null, 'currency' => null, 'total_minor' => null, 'name' => null], '2026-12-14T12:00:00+02:00');

        upload([$delete])->assertOk()->assertJsonPath('flagged', []);
    });

    it('writes the deletion to the audit log once, with what was on the ticket', function () {
        $manager = inBusiness($this->business, fn () => addMember($this->business, User::factory()->create(), SystemRole::Manager));
        inBusiness($this->business, fn () => $manager->forceFill(['display_name' => 'Tendai Moyo'])->save());
        upload(newTicket())->assertOk();
        $delete = ticketVersion([
            'kind' => 'deleted', 'approved_by_membership_id' => $manager->id, 'reason' => 'Customer left',
            'cart' => null, 'currency' => null, 'total_minor' => null, 'name' => null,
        ]);

        upload([$delete])->assertOk();
        upload([$delete])->assertOk();

        $entry = audited($this->business, 'ticket.deleted');

        expect($entry->subject_id)->toBe($this->ticketId)
            ->and($entry->device_id)->toBe($this->device->id)
            ->and($entry->after)->toMatchArray([
                'number' => 7,
                'name' => 'Table 4',
                'total' => 'USD 9.50',
                'lines' => 1,
                'reason' => 'Customer left',
                'approver' => 'Tendai Moyo',
            ])
            ->and(inBusiness($this->business, fn () => AuditLogEntry::query()->where('action', 'ticket.deleted')->count()))->toBe(1);
    });

    it('flags deleting a ticket that was already paid, and does not audit a deletion', function () {
        upload(newTicket())->assertOk();
        $saleId = (string) Str::uuid7();
        upload([...saleItems(saleId: $saleId), ticketVersion(['kind' => 'paid', 'sale_id' => $saleId, 'cart' => null, 'currency' => null, 'total_minor' => null, 'name' => null])])->assertOk();
        $delete = ticketVersion(['kind' => 'deleted', 'reason' => 'Gone', 'cart' => null, 'currency' => null, 'total_minor' => null, 'name' => null]);

        upload([$delete], $this->token2)->assertOk()->assertJsonPath('flagged', [['id' => $delete['id'], 'reason' => 'ticket_closed']]);

        expect(inBusiness($this->business, fn () => AuditLogEntry::query()->where('action', 'ticket.deleted')->count()))->toBe(0)
            ->and(inBusiness($this->business, fn () => OpenTicket::query()->sole()->status->value))->toBe('paid');
    });
});

/*
| Stage 5 slice 6b, ADR 0030 part 6b (TKT-02): merging and splitting. A merge
| closes each source with a "merged" version naming the ticket that keeps
| its lines; that ticket gets an ordinary save. A split's new ticket starts
| with a "split" version naming the ticket it came from, which gets an
| ordinary save of what is left. Neither needs an approval; both are
| audited. Nothing is refused for what it says, only flagged.
*/

/**
 * A source merged into another ticket: closes the source.
 *
 * @return array<string, mixed>
 */
function mergedVersion(string $sourceId, string $intoId, ?string $basedOn, string $at = TICKET_AT): array
{
    return ticketVersion([
        'ticket_id' => $sourceId, 'kind' => 'merged', 'related_ticket_id' => $intoId, 'based_on_id' => $basedOn,
        'cart' => null, 'currency' => null, 'total_minor' => null, 'name' => null,
    ], $at);
}

/** The newest version of a ticket the server holds. */
function latestVersionId(string $ticketId): string
{
    return inBusiness(test()->business, fn () => OpenTicketVersion::query()
        ->where('ticket_id', $ticketId)->orderByDesc('occurred_at')->orderByDesc('id')->firstOrFail()->id);
}

describe('merging tickets (TKT-02)', function () {
    beforeEach(function () {
        $this->sourceId = (string) Str::uuid7();
        upload([
            ...newTicket(['name' => 'Table 4']),
            ...newTicket(['ticket_id' => $this->sourceId, 'name' => 'Table 5', 'cart' => ticketCart(quantity: '1'), 'total_minor' => 475], ticketId: $this->sourceId, number: 8),
        ])->assertOk();
    });

    it('closes the source as merged into the ticket that keeps its lines, which saves the lot', function () {
        $merged = mergedVersion($this->sourceId, $this->ticketId, latestVersionId($this->sourceId), '2026-12-14T10:10:00+02:00');
        $save = ticketVersion(['based_on_id' => latestVersionId($this->ticketId), 'cart' => ticketCart(quantity: '3'), 'total_minor' => 1425], '2026-12-14T10:10:00+02:00');

        upload([$merged, $save])->assertOk()->assertJsonPath('flagged', []);

        inBusiness($this->business);
        $source = OpenTicket::query()->findOrFail($this->sourceId);
        $version = OpenTicketVersion::query()->findOrFail($merged['id']);
        expect($source->status->value)->toBe('merged')
            ->and($source->closed_at?->toIso8601String())->toBe('2026-12-14T08:10:00+00:00')
            ->and($version->kind->value)->toBe('merged')
            ->and($version->related_ticket_id)->toBe($this->ticketId)
            ->and(OpenTicket::query()->findOrFail($this->ticketId)->status->value)->toBe('open')
            ->and(OpenTicketVersion::query()->findOrFail($save['id'])->cart)->toEqual(ticketCart(quantity: '3'));
    });

    it('needs no approval from a cashier, and audits the merge once with both tickets', function () {
        $cashier = inBusiness($this->business, fn () => addMember($this->business, User::factory()->create(), SystemRole::Cashier));
        inBusiness($this->business, fn () => $cashier->forceFill(['display_name' => 'Rudo Banda'])->save());
        $merged = mergedVersion($this->sourceId, $this->ticketId, latestVersionId($this->sourceId), '2026-12-14T12:00:00+02:00');
        $merged['data']['membership_id'] = $cashier->id;

        upload([$merged])->assertOk()->assertJsonPath('flagged', []);
        upload([$merged])->assertOk();

        $entry = audited($this->business, 'ticket.merged');
        expect($entry->subject_id)->toBe($this->sourceId)
            ->and($entry->after)->toMatchArray([
                'number' => 8,
                'name' => 'Table 5',
                'total' => 'USD 4.75',
                'lines' => 1,
                'into_number' => 7,
                'into_name' => 'Table 4',
                'cashier' => 'Rudo Banda',
                'flag' => null,
            ]);
    });

    it('flags merging a ticket another till already paid, keeps it paid and does not audit a merge (ADR 0006)', function () {
        $saleId = (string) Str::uuid7();
        upload([...saleItems(saleId: $saleId), ticketVersion(['ticket_id' => $this->sourceId, 'kind' => 'paid', 'sale_id' => $saleId, 'cart' => null, 'currency' => null, 'total_minor' => null, 'name' => null])], $this->token2)->assertOk();
        $merged = mergedVersion($this->sourceId, $this->ticketId, latestVersionId($this->sourceId));

        upload([$merged])->assertOk()->assertJsonPath('flagged', [['id' => $merged['id'], 'reason' => 'ticket_closed']]);

        inBusiness($this->business);
        expect(OpenTicket::query()->findOrFail($this->sourceId)->status->value)->toBe('paid')
            ->and(AuditLogEntry::query()->where('action', 'ticket.merged')->count())->toBe(0);
    });

    it('flags the second of two tills merging the same ticket', function () {
        $thirdId = (string) Str::uuid7();
        upload(newTicket(['ticket_id' => $thirdId, 'name' => 'Table 6'], ticketId: $thirdId, number: 9))->assertOk();
        $base = latestVersionId($this->sourceId);
        $first = mergedVersion($this->sourceId, $this->ticketId, $base);
        $second = mergedVersion($this->sourceId, $thirdId, $base);

        upload([$first])->assertOk()->assertJsonPath('flagged', []);
        upload([$second], $this->token2)->assertOk()->assertJsonPath('flagged', [['id' => $second['id'], 'reason' => 'ticket_closed']]);

        expect(inBusiness($this->business, fn () => OpenTicketVersion::query()->findOrFail($second['id'])->related_ticket_id))->toBe($thirdId);
    });

    it('flags a merge made from an older copy of the source, and still merges and audits it', function () {
        $base = latestVersionId($this->sourceId);
        upload([ticketVersion(['ticket_id' => $this->sourceId, 'based_on_id' => $base, 'name' => 'Table 5', 'total_minor' => 950], '2026-12-14T10:05:00+02:00')], $this->token2)->assertOk();
        $merged = mergedVersion($this->sourceId, $this->ticketId, $base, '2026-12-14T10:10:00+02:00');

        upload([$merged])->assertOk()->assertJsonPath('flagged', [['id' => $merged['id'], 'reason' => 'ticket_merge_stale']]);

        inBusiness($this->business);
        expect(OpenTicket::query()->findOrFail($this->sourceId)->status->value)->toBe('merged')
            ->and(audited($this->business, 'ticket.merged')->after)->toMatchArray(['flag' => 'ticket_merge_stale', 'total' => 'USD 9.50']);
    });

    it('flags a merge into a ticket that was already paid, and still closes the source', function () {
        $saleId = (string) Str::uuid7();
        upload([...saleItems(saleId: $saleId), ticketVersion(['kind' => 'paid', 'sale_id' => $saleId, 'cart' => null, 'currency' => null, 'total_minor' => null, 'name' => null])], $this->token2)->assertOk();
        $merged = mergedVersion($this->sourceId, $this->ticketId, latestVersionId($this->sourceId));

        upload([$merged])->assertOk()->assertJsonPath('flagged', [['id' => $merged['id'], 'reason' => 'ticket_closed']]);

        expect(inBusiness($this->business, fn () => OpenTicket::query()->findOrFail($this->sourceId)->status->value))->toBe('merged');
    });

    it('flags a save that arrives after the ticket was merged', function () {
        $base = latestVersionId($this->sourceId);
        upload([mergedVersion($this->sourceId, $this->ticketId, $base)])->assertOk();
        $late = ticketVersion(['ticket_id' => $this->sourceId, 'based_on_id' => $base]);

        upload([$late], $this->token2)->assertOk()->assertJsonPath('flagged', [['id' => $late['id'], 'reason' => 'ticket_closed']]);
    });

    it('refuses a merge without the ticket it went into or the version it was made from', function () {
        $noInto = mergedVersion($this->sourceId, $this->ticketId, latestVersionId($this->sourceId));
        $noInto['data']['related_ticket_id'] = null;
        $noBase = mergedVersion($this->sourceId, $this->ticketId, null);

        upload([$noInto, $noBase])->assertOk()->assertJsonPath('flagged', [
            ['id' => $noInto['id'], 'reason' => 'invalid'],
            ['id' => $noBase['id'], 'reason' => 'invalid'],
        ]);
    });

    it('refuses a merge into a ticket the business does not have, or another business\'s', function () {
        $other = createBusiness('Shop B', 'BYO1');
        [, $otherToken] = syncDevice($other);
        $theirs = (string) Str::uuid7();
        upload(newTicket(['ticket_id' => $theirs], ticketId: $theirs), $otherToken)->assertOk();
        $base = latestVersionId($this->sourceId);
        $unknown = mergedVersion($this->sourceId, (string) Str::uuid7(), $base);
        $crossTenant = mergedVersion($this->sourceId, $theirs, $base);

        upload([$unknown, $crossTenant])->assertOk()->assertJsonPath('flagged', [
            ['id' => $unknown['id'], 'reason' => 'unknown_ticket'],
            ['id' => $crossTenant['id'], 'reason' => 'unknown_ticket'],
        ]);

        expect(inBusiness($this->business, fn () => OpenTicket::query()->findOrFail($this->sourceId)->status->value))->toBe('open');
    });
});

describe('splitting a ticket (TKT-02)', function () {
    /**
     * A new ticket split from test()->ticketId, with its first version.
     *
     * @return list<array<string, mixed>>
     */
    function splitItems(string $newId, ?string $basedOn, string $at = TICKET_AT): array
    {
        return [
            ticketItem('open_tickets', ['id' => $newId, 'number' => 9, 'created_by_membership_id' => test()->ownerMembership->id], $at),
            ticketVersion([
                'ticket_id' => $newId, 'kind' => 'split', 'related_ticket_id' => test()->ticketId, 'based_on_id' => $basedOn,
                'name' => null, 'cart' => ticketCart(quantity: '1'), 'total_minor' => 475,
            ], $at),
        ];
    }

    it('starts a new ticket from the moved lines, linked to the ticket that keeps the rest', function () {
        upload(newTicket(['cart' => ticketCart(quantity: '3'), 'total_minor' => 1425]))->assertOk();
        $base = latestVersionId($this->ticketId);
        $newId = (string) Str::uuid7();
        $items = [...splitItems($newId, $base), ticketVersion(['based_on_id' => $base, 'cart' => ticketCart(quantity: '2'), 'total_minor' => 950])];

        upload($items)->assertOk()->assertJsonPath('flagged', []);

        inBusiness($this->business);
        $split = OpenTicketVersion::query()->findOrFail($items[1]['id']);
        expect(OpenTicket::query()->findOrFail($newId)->status->value)->toBe('open')
            ->and($split->kind->value)->toBe('split')
            ->and($split->related_ticket_id)->toBe($this->ticketId)
            ->and($split->cart)->toEqual(ticketCart(quantity: '1'))
            ->and(OpenTicket::query()->findOrFail($this->ticketId)->status->value)->toBe('open');
    });

    it('audits the split once with both tickets', function () {
        upload(newTicket(['cart' => ticketCart(quantity: '3'), 'total_minor' => 1425]))->assertOk();
        $newId = (string) Str::uuid7();
        $items = splitItems($newId, latestVersionId($this->ticketId));

        upload($items)->assertOk();
        upload($items)->assertOk();

        $entry = audited($this->business, 'ticket.split');
        expect($entry->subject_id)->toBe($newId)
            ->and($entry->after)->toMatchArray([
                'number' => 9,
                'name' => null,
                'total' => 'USD 4.75',
                'lines' => 1,
                'from_number' => 7,
                'from_name' => 'Table 4',
                'flag' => null,
            ]);
    });

    it('flags a split from a ticket another till already paid, and keeps the new ticket open', function () {
        upload(newTicket())->assertOk();
        $base = latestVersionId($this->ticketId);
        $saleId = (string) Str::uuid7();
        upload([...saleItems(saleId: $saleId), ticketVersion(['kind' => 'paid', 'sale_id' => $saleId, 'cart' => null, 'currency' => null, 'total_minor' => null, 'name' => null])], $this->token2)->assertOk();
        $newId = (string) Str::uuid7();
        $items = splitItems($newId, $base);

        upload($items)->assertOk()->assertJsonPath('flagged', [['id' => $items[1]['id'], 'reason' => 'ticket_closed']]);

        expect(inBusiness($this->business, fn () => OpenTicket::query()->findOrFail($newId)->status->value))->toBe('open');
    });

    it('refuses a split without its cart or the ticket it came from', function () {
        upload(newTicket())->assertOk();
        $newId = (string) Str::uuid7();
        [$ticketRow, $split] = splitItems($newId, latestVersionId($this->ticketId));
        $noCart = $split;
        $noCart['data']['cart'] = null;
        $noFrom = ticketVersion(['ticket_id' => $newId, 'kind' => 'split', 'related_ticket_id' => null, 'based_on_id' => latestVersionId($this->ticketId)]);

        upload([$ticketRow, $noCart, $noFrom])->assertOk()->assertJsonPath('flagged', [
            ['id' => $noCart['id'], 'reason' => 'invalid'],
            ['id' => $noFrom['id'], 'reason' => 'invalid'],
        ]);
    });
});

describe('closed tickets leave the tills (ADR 0030)', function () {
    it('archives tickets closed more than seven days ago, never an open one', function () {
        $old = (string) Str::uuid7();
        $recent = (string) Str::uuid7();
        $open = (string) Str::uuid7();
        $delete = fn (string $ticketId, string $at) => ticketVersion(['ticket_id' => $ticketId, 'kind' => 'deleted', 'reason' => 'x', 'cart' => null, 'currency' => null, 'total_minor' => null, 'name' => null], $at);

        $this->travelTo('2026-12-20 12:00:00');
        upload([
            ...newTicket(ticketId: $old, at: '2026-12-01T10:00:00+02:00'), $delete($old, '2026-12-01T10:05:00+02:00'),
            ...newTicket(ticketId: $recent, at: '2026-12-18T10:00:00+02:00'), $delete($recent, '2026-12-18T10:05:00+02:00'),
            ...newTicket(ticketId: $open, at: '2026-11-01T10:00:00+02:00'),
        ])->assertOk();

        $this->artisan('tickets:archive')->assertSuccessful();

        inBusiness($this->business);
        expect(OpenTicket::query()->whereNotNull('archived_at')->pluck('id')->all())->toBe([$old]);
    });
});

it('keeps merging and splitting on the till off until its flag is on (ADR 0030 part 6b)', function () {
    $show = fn () => $this->withToken($this->token)->getJson('/api/v1/device')->assertOk();

    $show()->assertJsonPath('features.till_ticket_merge', false);

    app('auth')->forgetGuards();
    Feature::for($this->business)->activate(TillTicketMerge::class);

    $show()->assertJsonPath('features.till_ticket_merge', true);
});

it('keeps open tickets on the till off until the flag is on', function () {
    $show = fn () => $this->withToken($this->token)->getJson('/api/v1/device')->assertOk();

    $show()->assertJsonPath('features.till_open_tickets', false);

    app('auth')->forgetGuards();
    Feature::for($this->business)->activate(TillOpenTickets::class);

    $show()->assertJsonPath('features.till_open_tickets', true);
});

it('keeps the customer a ticket is for, and refuses one that is not an id (ADR 0031, CUS-03)', function () {
    $customerId = (string) Str::uuid7();
    $items = newTicket(['cart' => ticketCart() + ['customerId' => $customerId]]);

    upload($items)->assertOk()->assertJsonPath('flagged', []);

    $bad = ticketVersion(['based_on_id' => $items[1]['id'], 'cart' => ticketCart() + ['customerId' => 'Rudo']]);
    upload([$bad])->assertOk()->assertJsonPath('flagged', [['id' => $bad['id'], 'reason' => 'invalid']]);

    inBusiness($this->business);
    expect(OpenTicketVersion::query()->findOrFail($items[1]['id'])->cart['customerId'] ?? null)->toBe($customerId);
});

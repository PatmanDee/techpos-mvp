<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Catalogue\Models\VariantPack;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Purchasing\Models\GoodsReceipt;
use App\Domain\Purchasing\Models\PurchaseOrder;
use App\Domain\Purchasing\Models\PurchaseOrderLine;
use App\Domain\Purchasing\Models\Supplier;
use App\Domain\Tenancy\Models\Store;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
| SUP-09, ADR 0028 part 10: from the low-stock list, an order list sent to a
| supplier by WhatsApp. The owner picks the supplier and the shop; items the
| supplier has delivered that are low, out or below zero there are offered,
| in the supplier's pack and code, starting at the quantity last received.
| The order is saved (numbered PO-000001, forward-compatible with SUP-05
| purchase orders) and opened in the owner's own WhatsApp through a wa.me
| link: ZimOrbit itself sends nothing. A delivery can then be received
| against the order.
*/

beforeEach(function () {
    $this->travelTo(now()->setTimezone('Africa/Harare')->setDate(2026, 12, 14)->setTime(9, 30));
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Tendai Moyo']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->shop = firstShop($this->business);
    $this->bread = stockItem($this->business, 'Bread', 'BRD', variant: ['low_stock_at' => '50']);
    $this->sugar = stockItem($this->business, 'Sugar', 'SUG', variant: ['unit' => 'kg', 'low_stock_at' => '5']);
    $this->oil = stockItem($this->business, 'Cooking oil', 'OIL');
    $this->crate = inBusiness($this->business, fn () => VariantPack::query()->create(['variant_id' => $this->bread->id, 'name' => 'Crate', 'factor' => '24', 'sold' => false, 'bought' => true, 'position' => 0]));
    $this->supplier = inBusiness($this->business, fn () => Supplier::query()->create(['name' => 'Bulawayo Wholesalers', 'currency' => 'USD', 'whatsapp' => '+263771234567']));
    $this->actingAs($this->owner);
});

/**
 * Receives goods from a supplier into a shop, which teaches ZimOrbit what
 * the supplier sells (SUP-02).
 *
 * @param  list<array<string, mixed>>  $lines
 */
function deliver(array $lines, ?string $supplierId = null, ?string $storeId = null, ?string $orderId = null): TestResponse
{
    return test()->post(route('business.stock.receipts.store'), [
        'id' => (string) Str::uuid7(),
        'store_id' => $storeId ?? test()->shop->id,
        'supplier_id' => $supplierId ?? test()->supplier->id,
        'supplier_invoice' => null,
        'invoice_date' => null,
        'currency' => 'USD',
        'rate' => null,
        'note' => null,
        'purchase_order_id' => $orderId,
        'lines' => $lines,
    ]);
}

/**
 * @return array<string, mixed>
 */
function delivered(string $variantId, string $quantity, ?string $packId = null, ?string $code = null): array
{
    return ['variant_id' => $variantId, 'pack_id' => $packId, 'quantity' => $quantity, 'unit_cost' => '1.00', 'supplier_code' => $code];
}

/**
 * @param  list<array<string, mixed>>  $lines
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function order(array $lines, array $overrides = []): array
{
    return [
        'id' => (string) Str::uuid7(),
        'store_id' => test()->shop->id,
        'supplier_id' => test()->supplier->id,
        'note' => null,
        'lines' => $lines,
        ...$overrides,
    ];
}

/**
 * @return array<string, mixed>
 */
function orderLine(string $variantId, string $quantity, ?string $packId = null): array
{
    return ['variant_id' => $variantId, 'pack_id' => $packId, 'quantity' => $quantity];
}

/**
 * @param  array<string, mixed>  $form
 */
function sendOrder(array $form): TestResponse
{
    return test()->post(route('business.stock.orders.store'), $form);
}

function setStock(string $variantId, string $count, ?string $storeId = null): void
{
    test()->post(route('business.stock.adjustments.store'), [
        'id' => (string) Str::uuid7(),
        'store_id' => $storeId ?? test()->shop->id,
        'reason' => 'correction',
        'note' => null,
        'lines' => [['variant_id' => $variantId, 'mode' => 'set', 'quantity' => $count]],
    ])->assertSessionHasNoErrors();
}

describe('what to order', function () {
    beforeEach(function () {
        // Bread: 2 crates (48), low at 50. Sugar: 10 kg, low at 5. Oil: 5, then none.
        deliver([delivered($this->bread->id, '2', $this->crate->id, 'BW-001'), delivered($this->sugar->id, '10'), delivered($this->oil->id, '5')])->assertSessionHasNoErrors();
        setStock($this->oil->id, '0');
    });

    it('offers what the supplier has delivered that is low, out or below zero in the shop, in their pack and code (SUP-09, SUP-02)', function () {
        $this->get(route('business.stock.orders.create', ['supplier_id' => $this->supplier->id, 'store_id' => $this->shop->id]))->assertInertia(fn (Assert $page) => $page
            ->component('business/stock/orders/create')
            ->where('start', ['supplier_id' => $this->supplier->id, 'store_id' => $this->shop->id])
            ->has('suggestions', 2)
            ->where('suggestions.0.variant_id', $this->bread->id)
            ->where('suggestions.0.name', 'Bread')
            ->where('suggestions.0.status', 'low')
            ->where('suggestions.0.level', '48')
            ->where('suggestions.0.low_at', '50')
            ->where('suggestions.0.pack_id', $this->crate->id)
            ->where('suggestions.0.packs', [['id' => $this->crate->id, 'name' => 'Crate', 'factor' => '24']])
            ->where('suggestions.0.quantity', '2')
            ->where('suggestions.0.supplier_code', 'BW-001')
            ->where('suggestions.0.others', [])
            ->where('suggestions.1.variant_id', $this->oil->id)
            ->where('suggestions.1.status', 'out')
            ->where('suggestions.1.level', '0')
            ->where('suggestions.1.low_at', null)
            ->where('suggestions.1.pack_id', null)
            ->where('suggestions.1.quantity', '5')
            ->where('maxLines', 100)
        );
    });

    it('offers items below zero, and leaves out items not delivered by this supplier', function () {
        setStock($this->sugar->id, '0');
        $this->post(route('business.stock.adjustments.store'), [
            'id' => (string) Str::uuid7(), 'store_id' => $this->shop->id, 'reason' => 'damaged', 'note' => null,
            'lines' => [['variant_id' => $this->sugar->id, 'mode' => 'remove', 'quantity' => '2']],
        ]);
        $salt = stockItem($this->business, 'Salt', 'SLT', variant: ['low_stock_at' => '10']);

        $suggestions = $this->get(route('business.stock.orders.create', ['supplier_id' => $this->supplier->id, 'store_id' => $this->shop->id]))
            ->viewData('page')['props']['suggestions'];

        expect(array_column($suggestions, 'name'))->toBe(['Bread', 'Cooking oil', 'Sugar'])
            ->and($suggestions[2])->toMatchArray(['status' => 'below_zero', 'level' => '-2', 'unit' => 'kg', 'fractions' => true])
            ->and(array_column($suggestions, 'variant_id'))->not->toContain($salt->id);
    });

    it('works out the levels of the chosen shop', function () {
        $avondale = inBusiness($this->business, fn () => Store::query()->create(['name' => 'Avondale', 'code' => 'AVD1']));
        deliver([delivered($this->bread->id, '100')], storeId: $avondale->id);

        $suggestions = $this->get(route('business.stock.orders.create', ['supplier_id' => $this->supplier->id, 'store_id' => $avondale->id]))
            ->viewData('page')['props']['suggestions'];

        // Avondale has 100 bread and has never had sugar or oil: both out.
        expect(array_column($suggestions, 'name'))->toBe(['Cooking oil', 'Sugar']);
    });

    it('names the other suppliers of an item, with when it was last bought from them', function () {
        $harare = inBusiness($this->business, fn () => Supplier::query()->create(['name' => 'Harare Traders']));
        $this->travel(1)->days();
        deliver([delivered($this->bread->id, '1')], supplierId: $harare->id);
        setStock($this->bread->id, '10');

        $this->get(route('business.stock.orders.create', ['supplier_id' => $this->supplier->id, 'store_id' => $this->shop->id]))->assertInertia(fn (Assert $page) => $page
            ->where('suggestions.0.name', 'Bread')
            ->where('suggestions.0.others', [['name' => 'Harare Traders', 'last_at' => '2026-12-15']])
            // Still the pack and quantity last received from this supplier.
            ->where('suggestions.0.pack_id', $this->crate->id)
            ->where('suggestions.0.quantity', '2'));
    });

    it('starts with no shop or supplier chosen unless there is one shop, and offers active suppliers', function () {
        inBusiness($this->business, fn () => Supplier::query()->forceCreate(['name' => 'Gone', 'archived_at' => now()]));
        $quiet = inBusiness($this->business, fn () => Supplier::query()->create(['name' => 'Avondale Farm']));

        $this->get(route('business.stock.orders.create'))->assertInertia(fn (Assert $page) => $page
            ->where('start', ['supplier_id' => null, 'store_id' => $this->shop->id])
            ->where('suggestions', [])
            ->where('suppliers', [
                ['id' => $quiet->id, 'name' => 'Avondale Farm', 'whatsapp' => null],
                ['id' => $this->supplier->id, 'name' => 'Bulawayo Wholesalers', 'whatsapp' => '+263771234567'],
            ])
            ->where('shops.0.name', 'Main shop'));
    });

    it('offers the order from the stock levels list to people who receive stock', function () {
        $this->get(route('business.stock.index'))->assertInertia(fn (Assert $page) => $page->where('canOrder', true));

        $viewer = stockPerson($this->business, [Permission::ManageCatalogue]);
        $this->actingAs($viewer)->get(route('business.stock.index'))->assertInertia(fn (Assert $page) => $page->where('canOrder', false));
    });
});

describe('sending an order', function () {
    it('saves a numbered order with each line in the supplier\'s pack and code, then shows it (SUP-09)', function () {
        deliver([delivered($this->bread->id, '2', $this->crate->id, 'BW-001')]);
        $form = order([orderLine($this->bread->id, '3', $this->crate->id), orderLine($this->sugar->id, '12.5')], ['note' => 'Deliver before Friday']);

        sendOrder($form)->assertRedirect(route('business.stock.orders.show', $form['id']));

        inBusiness($this->business);
        $owner = Membership::query()->where('user_id', $this->owner->id)->sole();

        expect(PurchaseOrder::query()->sole())
            ->id->toBe($form['id'])
            ->number->toBe(1)
            ->label()->toBe('PO-000001')
            ->store_id->toBe($this->shop->id)
            ->supplier_id->toBe($this->supplier->id)
            ->status->toBe('sent')
            ->sent_via->toBe('whatsapp')
            ->sent_to->toBe('+263771234567')
            ->membership_id->toBe($owner->id)
            ->note->toBe('Deliver before Friday')
            ->and(PurchaseOrderLine::query()->orderBy('position')->get()->map->only(['position', 'variant_id', 'pack_id', 'pack_factor', 'quantity', 'base_quantity', 'supplier_code', 'level', 'low_stock_at'])->all())
            ->toBe([
                ['position' => 1, 'variant_id' => $this->bread->id, 'pack_id' => $this->crate->id, 'pack_factor' => '24.000', 'quantity' => '3.000', 'base_quantity' => '72.000', 'supplier_code' => 'BW-001', 'level' => '48.000', 'low_stock_at' => '50.000'],
                ['position' => 2, 'variant_id' => $this->sugar->id, 'pack_id' => null, 'pack_factor' => '1.000', 'quantity' => '12.500', 'base_quantity' => '12.500', 'supplier_code' => null, 'level' => '0.000', 'low_stock_at' => '5.000'],
            ]);
    });

    it('numbers orders in turn and saves nothing twice when the same form is sent again', function () {
        $form = order([orderLine($this->oil->id, '6')]);

        sendOrder($form);
        sendOrder($form)->assertRedirect(route('business.stock.orders.show', $form['id']));
        sendOrder(order([orderLine($this->oil->id, '6')]));

        expect(inBusiness($this->business, fn () => PurchaseOrder::query()->orderBy('number')->pluck('number')->all()))->toBe([1, 2])
            ->and(inBusiness($this->business, fn () => PurchaseOrderLine::query()->count()))->toBe(2);
    });

    it('writes the message for the supplier and a wa.me link to their WhatsApp', function () {
        deliver([delivered($this->bread->id, '2', $this->crate->id, 'BW-001')]);
        $form = order([orderLine($this->bread->id, '3', $this->crate->id), orderLine($this->sugar->id, '12.5'), orderLine($this->oil->id, '6')]);
        sendOrder($form);

        $text = "*Order PO-000001* from Mbare Hardware, Main shop\n"
            ."14 Dec 2026\n"
            ."\n"
            ."1. Bread [BW-001]: 3 × Crate of 24 (72)\n"
            ."2. Sugar: 12.5 kg\n"
            ."3. Cooking oil: 6\n"
            ."\n"
            ."Please confirm what you can deliver and when. Thank you.\n"
            .'Tendai Moyo, Mbare Hardware';

        $this->get(route('business.stock.orders.show', $form['id']))->assertInertia(fn (Assert $page) => $page
            ->component('business/stock/orders/show')
            ->where('message', $text)
            ->where('link', 'https://wa.me/263771234567?text='.rawurlencode($text)));
    });

    it('adds the note to the message', function () {
        $form = order([orderLine($this->oil->id, '6')], ['note' => 'Deliver before Friday']);
        sendOrder($form);

        expect($this->get(route('business.stock.orders.show', $form['id']))->viewData('page')['props']['message'])
            ->toContain("1. Cooking oil: 6\n\nNote: Deliver before Friday\n\nPlease confirm");
    });

    it('lets the owner choose the chat when the supplier has no WhatsApp number', function () {
        $farm = inBusiness($this->business, fn () => Supplier::query()->create(['name' => 'Avondale Farm']));
        $form = order([orderLine($this->oil->id, '6')], ['supplier_id' => $farm->id]);
        sendOrder($form);

        $page = $this->get(route('business.stock.orders.show', $form['id']))->viewData('page')['props'];

        expect(inBusiness($this->business, fn () => PurchaseOrder::query()->sole()->sent_to))->toBeNull()
            ->and($page['link'])->toStartWith('https://wa.me/?text=');
    });

    it('is audited under Suppliers in Activity', function () {
        sendOrder(order([orderLine($this->oil->id, '6'), orderLine($this->sugar->id, '1')]));
        sendOrder(order([orderLine($this->oil->id, '6')]));

        expect(inBusiness($this->business, fn () => AuditLogEntry::query()->where('action', 'supplier.order_sent')->orderBy('created_at')->orderBy('id')->get()->last()?->after))->toEqual([
            'number' => 'PO-000002', 'supplier' => 'Bulawayo Wholesalers', 'shop' => 'Main shop', 'lines' => 1,
        ]);

        $summaries = array_column($this->get(route('business.activity', ['area' => 'suppliers']))->viewData('page')['props']['entries'], 'summary');

        expect($summaries)->toContain('Sent order PO-000001 to Bulawayo Wholesalers for Main shop: 2 items')
            ->and($summaries)->toContain('Sent order PO-000002 to Bulawayo Wholesalers for Main shop: 1 item');
    });
});

describe('what is refused', function () {
    it('refuses an item that is archived, not tracked or another business\'s', function (string $which) {
        $variant = match ($which) {
            'archived' => stockItem($this->business, 'Old', 'OLD', variant: ['archived_at' => now()]),
            'untracked' => stockItem($this->business, 'Delivery', 'DLV', variant: ['track_stock' => false]),
            'theirs' => stockItem(createBusiness('Shop B', 'BYO1'), 'Theirs', 'THR'),
        };

        sendOrder(order([orderLine($variant->id, '1')]))->assertSessionHasErrors('lines.0.variant_id');
    })->with(['archived', 'untracked', 'theirs']);

    it('refuses a pack the item is not bought in', function () {
        $sold = inBusiness($this->business, fn () => VariantPack::query()->create(['variant_id' => $this->bread->id, 'name' => 'Six', 'factor' => '6', 'sold' => true, 'bought' => false, 'position' => 1]));

        sendOrder(order([orderLine($this->bread->id, '1', $sold->id)]))->assertSessionHasErrors('lines.0.pack_id');
        sendOrder(order([orderLine($this->oil->id, '1', $this->crate->id)]))->assertSessionHasErrors('lines.0.pack_id');
    });

    it('needs a quantity that fits: whole packs, whole items, up to 3 decimals by weight', function (string $item, ?string $pack, string $quantity, bool $ok) {
        $form = order([orderLine($this->{$item}->id, $quantity, $pack === null ? null : $this->{$pack}->id)]);

        $ok ? sendOrder($form)->assertSessionHasNoErrors() : sendOrder($form)->assertSessionHasErrors();
    })->with([
        'whole crates' => ['bread', 'crate', '2', true],
        'half a crate' => ['bread', 'crate', '1.5', false],
        'half a loaf' => ['bread', null, '0.5', false],
        'kg of sugar' => ['sugar', null, '2.125', true],
        'nothing' => ['oil', null, '0', false],
        'four decimals' => ['sugar', null, '1.0001', false],
    ]);

    it('refuses an archived shop, an archived supplier and another business\'s supplier', function (string $field, Closure $value) {
        sendOrder(order([orderLine($this->oil->id, '1')], [$field => $value()]))->assertSessionHasErrors($field);
    })->with([
        'archived shop' => ['store_id', fn () => inBusiness(test()->business, fn () => Store::query()->forceCreate(['name' => 'Closed', 'code' => 'CLS1', 'archived_at' => now()]))->id],
        'archived supplier' => ['supplier_id', fn () => inBusiness(test()->business, fn () => Supplier::query()->forceCreate(['name' => 'Gone', 'archived_at' => now()]))->id],
        'another business\'s supplier' => ['supplier_id', fn () => inBusiness(createBusiness('Shop B', 'BYO1'), fn () => Supplier::query()->create(['name' => 'Theirs']))->id],
        'no supplier' => ['supplier_id', fn () => null],
    ]);

    it('refuses the same item in the same pack twice, no lines, and more than 100 lines', function (Closure $lines) {
        sendOrder(order($lines()))->assertSessionHasErrors('lines');
    })->with([
        'twice' => [fn () => [orderLine(test()->oil->id, '1'), orderLine(test()->oil->id, '2')]],
        'none' => [fn () => []],
        'too many' => [fn () => array_fill(0, 101, orderLine(test()->oil->id, '1'))],
    ]);

    it('takes the same item in single units and in packs', function () {
        sendOrder(order([orderLine($this->bread->id, '1', $this->crate->id), orderLine($this->bread->id, '6')]))->assertSessionHasNoErrors();
    });

    it('saves nothing when a line is refused', function () {
        sendOrder(order([orderLine($this->oil->id, '1'), orderLine($this->bread->id, '0.5')]));

        expect(inBusiness($this->business, fn () => PurchaseOrder::query()->count()))->toBe(0);
    });
});

describe('who may order (EMP-05)', function () {
    it('lets someone given Receive stock order', function () {
        $clerk = stockPerson($this->business, [Permission::ReceiveStock]);

        $this->actingAs($clerk)->get(route('business.stock.orders.create'))->assertOk();
        $this->actingAs($clerk)->post(route('business.stock.orders.store'), order([orderLine($this->oil->id, '1')]))->assertRedirect();
    });

    it('lets someone who manages products see orders but not order', function () {
        sendOrder($form = order([orderLine($this->oil->id, '1')]));
        $person = stockPerson($this->business, [Permission::ManageCatalogue]);

        $this->actingAs($person)->get(route('business.stock.orders.index'))->assertOk();
        $this->actingAs($person)->get(route('business.stock.orders.show', $form['id']))->assertOk();
        $this->actingAs($person)->get(route('business.stock.orders.create'))->assertForbidden();
        $this->actingAs($person)->post(route('business.stock.orders.store'), order([orderLine($this->oil->id, '1')]))->assertForbidden();
    });

    it('keeps out someone with no stock or product permission', function () {
        $person = stockPerson($this->business, [Permission::ManageEmployees]);

        $this->actingAs($person)->get(route('business.stock.orders.index'))->assertForbidden();
    });

    it('needs the Inventory module', function () {
        $plan = plan('shop');
        $plan->forceFill(['modules' => ['core', 'selling']])->save();
        setLicence($this->business, ['plan_id' => $plan->id]);

        $this->get(route('business.stock.orders.index'))->assertForbidden();
        sendOrder(order([orderLine($this->oil->id, '1')]))->assertForbidden();
    });

    it('is read-only while the licence is suspended', function () {
        setLicence($this->business, ['suspended_at' => now()]);

        sendOrder(order([orderLine($this->oil->id, '1')]));

        expect(inBusiness($this->business, fn () => PurchaseOrder::query()->count()))->toBe(0);
    });
});

describe('the orders pages', function () {
    it('lists orders newest first, filtered by shop and supplier', function () {
        $avondale = inBusiness($this->business, fn () => Store::query()->create(['name' => 'Avondale', 'code' => 'AVD1']));
        $farm = inBusiness($this->business, fn () => Supplier::query()->create(['name' => 'Avondale Farm']));
        sendOrder(order([orderLine($this->oil->id, '1')]));
        $this->travel(1)->minutes();
        sendOrder(order([orderLine($this->oil->id, '1'), orderLine($this->sugar->id, '1')], ['store_id' => $avondale->id, 'supplier_id' => $farm->id]));

        $this->get(route('business.stock.orders.index'))->assertInertia(fn (Assert $page) => $page
            ->component('business/stock/orders/index')
            ->where('orders.0.number', 'PO-000002')
            ->where('orders.0.shop', 'Avondale')
            ->where('orders.0.supplier', 'Avondale Farm')
            ->where('orders.0.lines', 2)
            ->where('orders.0.received', [])
            ->where('orders.1.number', 'PO-000001')
            ->where('orders.1.by', 'Tendai Moyo')
            ->where('pagination.total', 2)
            ->where('canOrder', true));

        $this->get(route('business.stock.orders.index', ['store_id' => $avondale->id]))->assertInertia(fn (Assert $page) => $page->has('orders', 1));
        $this->get(route('business.stock.orders.index', ['supplier_id' => $this->supplier->id]))->assertInertia(fn (Assert $page) => $page
            ->has('orders', 1)->where('orders.0.number', 'PO-000001'));
    });

    it('shows one order\'s lines', function () {
        deliver([delivered($this->bread->id, '2', $this->crate->id, 'BW-001')]);
        $form = order([orderLine($this->bread->id, '3', $this->crate->id), orderLine($this->sugar->id, '12.5')]);
        sendOrder($form);

        $this->get(route('business.stock.orders.show', $form['id']))->assertInertia(fn (Assert $page) => $page
            ->where('order.number', 'PO-000001')
            ->where('order.supplier', ['id' => $this->supplier->id, 'name' => 'Bulawayo Wholesalers'])
            ->where('order.shop', 'Main shop')
            ->where('order.sent_to', '+263771234567')
            ->where('order.by', 'Tendai Moyo')
            ->where('order.lines.0.name', 'Bread')
            ->where('order.lines.0.pack', 'Crate')
            ->where('order.lines.0.factor', '24')
            ->where('order.lines.0.quantity', '3')
            ->where('order.lines.0.units', '72')
            ->where('order.lines.0.supplier_code', 'BW-001')
            ->where('order.lines.0.level', '48')
            ->where('order.lines.0.low_at', '50')
            ->where('order.lines.1.unit', 'kg')
            ->where('order.lines.1.pack', null)
            ->where('order.receipts', [])
            ->where('canReceive', true));
    });

    it('does not show another business\'s order', function () {
        sendOrder($form = order([orderLine($this->oil->id, '1')]));
        $other = User::factory()->withTwoFactor()->create();
        createBusiness('Shop B', 'BYO1', $other);

        $this->actingAs($other)->get(route('business.stock.orders.show', $form['id']))->assertNotFound();
    });
});

describe('receiving an order', function () {
    beforeEach(function () {
        deliver([delivered($this->bread->id, '2', $this->crate->id, 'BW-001')]);
        $this->order = order([orderLine($this->bread->id, '3', $this->crate->id), orderLine($this->sugar->id, '12.5')]);
        sendOrder($this->order);
    });

    it('starts Receive stock from the order: its shop, supplier and lines', function () {
        $this->get(route('business.stock.receipts.create', ['order_id' => $this->order['id']]))->assertInertia(fn (Assert $page) => $page
            ->where('start.supplier_id', $this->supplier->id)
            ->where('start.order.id', $this->order['id'])
            ->where('start.order.number', 'PO-000001')
            ->where('start.order.store_id', $this->shop->id)
            ->where('start.order.date', '2026-12-14')
            ->has('start.order.lines', 2)
            ->where('start.order.lines.0.item.variant_id', $this->bread->id)
            ->where('start.order.lines.0.item.packs', [['id' => $this->crate->id, 'name' => 'Crate', 'factor' => '24']])
            ->where('start.order.lines.0.item.level', '48')
            ->where('start.order.lines.0.pack_id', $this->crate->id)
            ->where('start.order.lines.0.quantity', '3')
            ->where('start.order.lines.0.supplier_code', 'BW-001')
            ->where('start.order.lines.1.item.fractions', true)
            ->where('start.order.lines.1.quantity', '12.5'));
    });

    it('records which order a delivery came from, on both pages', function () {
        deliver([delivered($this->bread->id, '3', $this->crate->id, 'BW-001')], orderId: $this->order['id'])->assertSessionHasNoErrors();
        $receipt = inBusiness($this->business, fn () => GoodsReceipt::query()->latest('number')->first());

        expect($receipt->purchase_order_id)->toBe($this->order['id']);

        $this->get(route('business.stock.receipts.show', $receipt->id))->assertInertia(fn (Assert $page) => $page
            ->where('receipt.order', ['id' => $this->order['id'], 'number' => 'PO-000001', 'date' => '2026-12-14']));
        $this->get(route('business.stock.orders.show', $this->order['id']))->assertInertia(fn (Assert $page) => $page
            ->where('order.receipts', [['id' => $receipt->id, 'number' => 'GRV-000002']]));
        $this->get(route('business.stock.orders.index'))->assertInertia(fn (Assert $page) => $page
            ->where('orders.0.received', ['GRV-000002']));
    });

    it('refuses an order from another supplier or for another shop, or one it does not know', function (Closure $change) {
        [$supplierId, $storeId, $orderId] = $change();

        deliver([delivered($this->oil->id, '1')], $supplierId, $storeId, $orderId)->assertSessionHasErrors('purchase_order_id');
    })->with([
        'another supplier' => [fn () => [inBusiness(test()->business, fn () => Supplier::query()->create(['name' => 'Harare Traders']))->id, null, test()->order['id']]],
        'another shop' => [fn () => [null, inBusiness(test()->business, fn () => Store::query()->create(['name' => 'Avondale', 'code' => 'AVD1']))->id, test()->order['id']]],
        'unknown' => [fn () => [null, null, (string) Str::uuid7()]],
    ]);
});

it('never changes or deletes an order line', function () {
    sendOrder(order([orderLine($this->oil->id, '1')]));

    inBusiness($this->business, function () {
        expect(fn () => DB::transaction(fn () => DB::update('update purchase_order_lines set business_id = business_id')))->toThrow(QueryException::class, 'append-only')
            ->and(fn () => DB::transaction(fn () => DB::delete('delete from purchase_order_lines')))->toThrow(QueryException::class, 'append-only');
    });
});

describe('tenant isolation', function () {
    beforeEach(function () {
        sendOrder(order([orderLine($this->oil->id, '1')]));
        $this->b = createBusiness('Shop B', 'BYO1');
        inBusiness($this->b);
    });

    it('hides another business\'s orders', function (string $table) {
        expect(count(DB::select("select id from {$table} where business_id = ?", [$this->business->id])))->toBe(0);
    })->with(['purchase_orders', 'purchase_order_lines']);

    it('refuses to write an order for another business, even with raw SQL', function () {
        DB::transaction(fn () => DB::insert(
            "insert into purchase_orders (id, business_id, number, store_id, supplier_id, status, sent_via, sent_at, created_at, updated_at) values (gen_random_uuid(), ?, 99, ?, ?, 'sent', 'whatsapp', now(), now(), now())",
            [$this->business->id, $this->shop->id, $this->supplier->id],
        ));
    })->throws(QueryException::class, 'row-level security');

    it('lists no order or audit entry of another business', function () {
        expect(PurchaseOrder::query()->count())->toBe(0)
            ->and(AuditLogEntry::query()->where('action', 'supplier.order_sent')->count())->toBe(0);
    });
});

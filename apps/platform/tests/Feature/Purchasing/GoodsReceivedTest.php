<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Catalogue\Models\PriceChange;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantBarcode;
use App\Domain\Catalogue\Models\VariantPack;
use App\Domain\Currency\Models\ExchangeRate;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Identity\SystemRole;
use App\Domain\Purchasing\Models\GoodsReceipt;
use App\Domain\Purchasing\Models\GoodsReceiptLine;
use App\Domain\Purchasing\Models\Supplier;
use App\Domain\Purchasing\Models\SupplierItem;
use App\Domain\Stock\Models\StockMovement;
use App\Domain\Tenancy\Models\Store;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
| SUP-03, SUP-04, INV-07, ADR 0028: goods received. Stock bought into one
| shop, from a supplier or not, in single units or bought packs, with costs
| in any enabled currency at a stored rate. Each line moves the ledger and
| sets the item's cost to its weighted average over every shop's stock.
| Receipts are append-only; a mistake is undone by reversing lines.
*/

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Tendai Moyo']);
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->shop = firstShop($this->business);
    $this->bread = stockItem($this->business, 'Bread', 'BRD', costMinor: 150);
    $this->sugar = stockItem($this->business, 'Sugar', 'SUG', variant: ['unit' => 'kg']);
    $this->crate = inBusiness($this->business, fn () => VariantPack::query()->create(['variant_id' => $this->bread->id, 'name' => 'Crate', 'factor' => '24', 'sold' => false, 'bought' => true, 'position' => 0]));
    $this->supplier = inBusiness($this->business, fn () => Supplier::query()->create(['name' => 'Bulawayo Wholesalers', 'currency' => 'USD']));
    $this->actingAs($this->owner);
});

/**
 * @param  list<array<string, mixed>>  $lines
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function receipt(array $lines, array $overrides = []): array
{
    return [
        'id' => (string) Str::uuid7(),
        'store_id' => test()->shop->id,
        'supplier_id' => test()->supplier->id,
        'supplier_invoice' => 'INV-4471',
        'invoice_date' => '2026-12-11',
        'currency' => 'USD',
        'rate' => null,
        'note' => null,
        'lines' => $lines,
        ...$overrides,
    ];
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function receiptLine(string $variantId, string $quantity, string $unitCost, ?string $packId = null, array $extra = []): array
{
    return ['variant_id' => $variantId, 'pack_id' => $packId, 'quantity' => $quantity, 'unit_cost' => $unitCost, 'supplier_code' => null, ...$extra];
}

/**
 * @param  array<string, mixed>  $form
 */
function receive(array $form): TestResponse
{
    return test()->post(route('business.stock.receipts.store'), $form);
}

/**
 * Loads stock with an opening adjustment, which keeps the item's cost.
 */
function openingStock(string $storeId, string $variantId, string $count): void
{
    test()->post(route('business.stock.adjustments.store'), [
        'id' => (string) Str::uuid7(),
        'store_id' => $storeId,
        'reason' => 'opening',
        'note' => null,
        'lines' => [['variant_id' => $variantId, 'mode' => 'set', 'quantity' => $count]],
    ])->assertSessionHasNoErrors();
}

function costOf(string $variantId): ?int
{
    return inBusiness(test()->business, fn () => ProductVariant::query()->whereKey($variantId)->sole()->cost_minor);
}

function avondaleShop(): Store
{
    return inBusiness(test()->business, fn () => Store::query()->create(['name' => 'Avondale', 'code' => 'AVD1']));
}

/**
 * @param  list<string>  $lineIds
 */
function reverse(string $receiptId, array $lineIds, ?string $id = null): TestResponse
{
    return test()->post(route('business.stock.receipts.reverse', $receiptId), [
        'id' => $id ?? (string) Str::uuid7(),
        'line_ids' => $lineIds,
        'note' => 'Wrong price on the invoice',
    ]);
}

describe('receiving stock', function () {
    it('adds the stock, records what it cost and averages the item\'s cost (SUP-03, SUP-04)', function () {
        openingStock($this->shop->id, $this->bread->id, '10');
        $form = receipt([receiptLine($this->bread->id, '30', '1.70', extra: ['supplier_code' => 'BW-001'])]);

        receive($form)->assertRedirect(route('business.stock.receipts.show', $form['id']));

        inBusiness($this->business);
        $owner = Membership::query()->where('user_id', $this->owner->id)->sole();

        // (10 x 1.50 + 51.00) / 40 = 1.65
        expect(GoodsReceipt::query()->sole())
            ->id->toBe($form['id'])
            ->number->toBe(1)
            ->label()->toBe('GRV-000001')
            ->store_id->toBe($this->shop->id)
            ->supplier_id->toBe($this->supplier->id)
            ->supplier_invoice->toBe('INV-4471')
            ->invoice_date->toDateString()->toBe('2026-12-11')
            ->currency->toBe('USD')
            ->rate_to_base->toBe('1.000000')
            ->total_minor->toBe(5100)
            ->total_base_minor->toBe(5100)
            ->membership_id->toBe($owner->id)
            ->reverses_receipt_id->toBeNull()
            ->and(GoodsReceiptLine::query()->sole())
            ->position->toBe(1)
            ->pack_id->toBeNull()
            ->pack_factor->toBe('1.000')
            ->quantity->toBe('30.000')
            ->base_quantity->toBe('30.000')
            ->unit_cost_minor->toBe(170)
            ->total_minor->toBe(5100)
            ->total_base_minor->toBe(5100)
            ->base_unit_cost_minor->toBe(170)
            ->cost_before_minor->toBe(150)
            ->cost_after_minor->toBe(165)
            ->supplier_code->toBe('BW-001')
            ->and(costOf($this->bread->id))->toBe(165)
            ->and(levelOf($this->business, $this->shop->id, $this->bread->id))->toBe('40.000');

        expect(StockMovement::query()->where('source_type', 'goods_receipt')->sole())
            ->reason->toBe('received')
            ->source_id->toBe($form['id'])
            ->quantity->toBe('30.000')
            ->unit_cost_minor->toBe(170)
            ->membership_id->toBe($owner->id);

        expect(PriceChange::query()->where('kind', 'cost')->sole())
            ->variant_id->toBe($this->bread->id)
            ->currency->toBe('USD')
            ->old_minor->toBe(150)
            ->new_minor->toBe(165)
            ->changed_by_user_id->toBe($this->owner->id);
    });

    it('receives bought packs in base units, costing each unit from the line total', function () {
        receive(receipt([receiptLine($this->bread->id, '2', '30.00', $this->crate->id)]))->assertSessionHasNoErrors();

        inBusiness($this->business);
        // Nothing on hand: 60.00 / 48 = 1.25
        expect(GoodsReceiptLine::query()->sole())
            ->pack_id->toBe($this->crate->id)
            ->pack_factor->toBe('24.000')
            ->quantity->toBe('2.000')
            ->base_quantity->toBe('48.000')
            ->unit_cost_minor->toBe(3000)
            ->total_minor->toBe(6000)
            ->base_unit_cost_minor->toBe(125)
            ->cost_after_minor->toBe(125)
            ->and(levelOf($this->business, $this->shop->id, $this->bread->id))->toBe('48.000')
            ->and(costOf($this->bread->id))->toBe(125);
    });

    it('averages over the stock in every shop, because an item has one cost', function () {
        $avondale = avondaleShop();
        openingStock($this->shop->id, $this->bread->id, '10');

        receive(receipt([receiptLine($this->bread->id, '30', '1.70')], ['store_id' => $avondale->id]))->assertSessionHasNoErrors();

        expect(costOf($this->bread->id))->toBe(165)
            ->and(levelOf($this->business, $avondale->id, $this->bread->id))->toBe('30.000')
            ->and(levelOf($this->business, $this->shop->id, $this->bread->id))->toBe('10.000');
    });

    it('takes the received cost when stock is below zero after overselling', function () {
        $this->post(route('business.stock.adjustments.store'), [
            'id' => (string) Str::uuid7(), 'store_id' => $this->shop->id, 'reason' => 'correction', 'note' => null,
            'lines' => [['variant_id' => $this->bread->id, 'mode' => 'remove', 'quantity' => '3']],
        ])->assertSessionHasNoErrors();

        receive(receipt([receiptLine($this->bread->id, '12', '2.00')]))->assertSessionHasNoErrors();

        expect(costOf($this->bread->id))->toBe(200)
            ->and(levelOf($this->business, $this->shop->id, $this->bread->id))->toBe('9.000');
    });

    it('gives an item without a cost the received cost', function () {
        receive(receipt([receiptLine($this->sugar->id, '2.5', '1.20')]))->assertSessionHasNoErrors();

        inBusiness($this->business);
        expect(GoodsReceiptLine::query()->sole())->cost_before_minor->toBeNull()->cost_after_minor->toBe(120)
            ->and(costOf($this->sugar->id))->toBe(120);
    });

    it('takes costs in another currency at the rate given, converted once (CUR-02)', function () {
        receive(receipt([receiptLine($this->sugar->id, '3', '100.00')], ['currency' => 'ZWG', 'rate' => '26.75']))->assertSessionHasNoErrors();

        inBusiness($this->business);
        // ZWG 300.00 / 26.75 = USD 11.21; 11.21 / 3 = 3.74
        expect(GoodsReceipt::query()->sole())
            ->currency->toBe('ZWG')->rate_to_base->toBe('26.750000')->total_minor->toBe(30000)->total_base_minor->toBe(1121)
            ->and(GoodsReceiptLine::query()->sole())
            ->unit_cost_minor->toBe(10000)->total_minor->toBe(30000)->total_base_minor->toBe(1121)->base_unit_cost_minor->toBe(374)->cost_after_minor->toBe(374)
            ->and(costOf($this->sugar->id))->toBe(374);
    });

    it('stores rate 1 for the base currency, whatever is sent', function () {
        receive(receipt([receiptLine($this->bread->id, '1', '1.50')], ['rate' => '9']))->assertSessionHasNoErrors();

        expect(inBusiness($this->business, fn () => GoodsReceipt::query()->sole()->rate_to_base))->toBe('1.000000');
    });

    it('receives without a supplier', function () {
        receive(receipt([receiptLine($this->bread->id, '5', '1.50')], ['supplier_id' => null, 'supplier_invoice' => null, 'invoice_date' => null]))->assertSessionHasNoErrors();

        inBusiness($this->business);
        expect(GoodsReceipt::query()->sole())->supplier_id->toBeNull()->supplier_invoice->toBeNull()
            ->and(SupplierItem::query()->count())->toBe(0);
    });

    it('averages each line in turn when the same item comes as singles and packs', function () {
        receive(receipt([
            receiptLine($this->bread->id, '24', '1.00'),
            receiptLine($this->bread->id, '1', '48.00', $this->crate->id),
        ]))->assertSessionHasNoErrors();

        inBusiness($this->business);
        // 24 at 1.00, then (24 x 1.00 + 48.00) / 48 = 1.50
        expect(GoodsReceiptLine::query()->orderBy('position')->get()->map(fn ($line) => [$line->cost_before_minor, $line->cost_after_minor])->all())
            ->toBe([[150, 100], [100, 150]])
            ->and(levelOf($this->business, $this->shop->id, $this->bread->id))->toBe('48.000');
    });

    it('numbers receipts in order and saves nothing twice when the same form is sent again', function () {
        $form = receipt([receiptLine($this->bread->id, '5', '1.50')]);

        receive($form)->assertRedirect();
        receive($form)->assertRedirect(route('business.stock.receipts.show', $form['id']));
        receive(receipt([receiptLine($this->bread->id, '5', '1.50')]))->assertRedirect();

        inBusiness($this->business);
        expect(GoodsReceipt::query()->orderBy('number')->pluck('number')->all())->toBe([1, 2])
            ->and(StockMovement::query()->where('source_type', 'goods_receipt')->count())->toBe(2)
            ->and(levelOf($this->business, $this->shop->id, $this->bread->id))->toBe('10.000');
    });

    it('remembers what each supplier sells: their code and the pack (SUP-02)', function () {
        receive(receipt([receiptLine($this->bread->id, '1', '30.00', $this->crate->id, ['supplier_code' => 'BW-001'])]))->assertSessionHasNoErrors();
        receive(receipt([receiptLine($this->bread->id, '3', '1.40')]))->assertSessionHasNoErrors();

        inBusiness($this->business);
        expect(SupplierItem::query()->sole())
            ->supplier_id->toBe($this->supplier->id)
            ->variant_id->toBe($this->bread->id)
            ->supplier_code->toBe('BW-001')
            ->pack_id->toBeNull();
    });

    it('is audited without amounts (LPV-03)', function () {
        receive(receipt([receiptLine($this->bread->id, '30', '1.70'), receiptLine($this->sugar->id, '1', '1.00')]))->assertSessionHasNoErrors();

        $entry = audited($this->business, 'stock.received');
        expect($entry->after)->toEqual([
            'number' => 'GRV-000001',
            'shop' => 'Main shop',
            'supplier' => 'Bulawayo Wholesalers',
            'lines' => 2,
            'currency' => 'USD',
            'costs_changed' => 2,
        ]);
    });
});

describe('what is refused', function () {
    it('refuses an item that is archived, not tracked or another business\'s', function (string $which) {
        $variantId = match ($which) {
            'archived' => stockItem($this->business, 'Old', 'OLD', variant: ['archived_at' => now()])->id,
            'untracked' => stockItem($this->business, 'Delivery', 'DEL', variant: ['track_stock' => false])->id,
            'foreign' => stockItem(createBusiness('Shop B', 'BYO1'), 'Bread', 'BRD')->id,
        };

        receive(receipt([receiptLine($variantId, '1', '1.00')]))->assertSessionHasErrors('lines.0.variant_id');
    })->with(['archived', 'untracked', 'foreign']);

    it('refuses a pack that is not bought or belongs to another item', function (string $which) {
        $packId = inBusiness($this->business, fn () => VariantPack::query()->create([
            'variant_id' => $which === 'sold only' ? $this->bread->id : $this->sugar->id,
            'name' => 'Pack', 'factor' => '6', 'sold' => true, 'bought' => $which !== 'sold only', 'position' => 1,
        ])->id);

        receive(receipt([receiptLine($this->bread->id, '1', '1.00', $packId)]))->assertSessionHasErrors('lines.0.pack_id');
    })->with(['sold only', 'another item']);

    it('needs a quantity that fits: whole packs, whole items, up to 3 decimals by weight', function (string $item, ?string $pack, string $quantity, bool $ok) {
        $line = receiptLine($this->{$item}->id, $quantity, '1.00', $pack === null ? null : $this->{$pack}->id);
        $response = receive(receipt([$line]));

        $ok ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('lines.0.quantity');
    })->with([
        'half a loaf' => ['bread', null, '0.5', false],
        'half a crate' => ['bread', 'crate', '1.5', false],
        'no loaves' => ['bread', null, '0', false],
        'weighed sugar' => ['sugar', null, '1.255', true],
        'four decimals' => ['sugar', null, '1.2555', false],
    ]);

    it('needs a cost of zero or more', function (string $cost) {
        receive(receipt([receiptLine($this->bread->id, '1', $cost)]))->assertSessionHasErrors('lines.0.unit_cost');
    })->with(['-1.00', 'free', '1.005', '']);

    it('takes free goods at a cost of zero', function () {
        receive(receipt([receiptLine($this->bread->id, '1', '0')]))->assertSessionHasNoErrors();

        expect(costOf($this->bread->id))->toBe(0);
    });

    it('refuses the same item in the same pack twice, no lines, and more than 200 lines', function (Closure $lines) {
        receive(receipt($lines()))->assertSessionHasErrors('lines');
    })->with([
        'twice' => fn () => [receiptLine(test()->bread->id, '1', '1.00'), receiptLine(test()->bread->id, '2', '1.00')],
        'none' => fn () => [],
        'too many' => fn () => array_fill(0, 201, receiptLine(test()->bread->id, '1', '1.00')),
    ]);

    it('refuses an archived shop, an archived supplier and another business\'s supplier', function (string $field, Closure $value) {
        receive(receipt([receiptLine($this->bread->id, '1', '1.00')], [$field => $value()]))->assertSessionHasErrors($field);
    })->with([
        'archived shop' => ['store_id', fn () => inBusiness(test()->business, fn () => Store::query()->forceCreate(['name' => 'Closed', 'code' => 'CLS1', 'archived_at' => now()]))->id],
        'archived supplier' => ['supplier_id', fn () => inBusiness(test()->business, fn () => Supplier::query()->forceCreate(['name' => 'Gone', 'archived_at' => now()]))->id],
        'another business\'s supplier' => ['supplier_id', fn () => inBusiness(createBusiness('Shop B', 'BYO1'), fn () => Supplier::query()->create(['name' => 'Theirs']))->id],
    ]);

    it('needs a currency the business takes, and a rate above zero for one that is not the base', function (array $overrides, string $field) {
        receive(receipt([receiptLine($this->bread->id, '1', '1.00')], $overrides))->assertSessionHasErrors($field);
    })->with([
        'not taken' => [['currency' => 'BWP', 'rate' => '13.5'], 'currency'],
        'no rate' => [['currency' => 'ZWG', 'rate' => null], 'rate'],
        'zero rate' => [['currency' => 'ZWG', 'rate' => '0'], 'rate'],
        'too precise' => [['currency' => 'ZWG', 'rate' => '26.1234567'], 'rate'],
    ]);

    it('saves nothing when a line is refused', function () {
        receive(receipt([receiptLine($this->bread->id, '1', '1.00'), receiptLine($this->bread->id, '1', '1.00', $this->crate->id, ['quantity' => '0.5'])]));

        inBusiness($this->business);
        expect(GoodsReceipt::query()->count())->toBe(0)->and(StockMovement::query()->count())->toBe(0);
    });
});

describe('the review before saving', function () {
    it('shows each line\'s stock now and after, and the cost now and after to people who see costs', function () {
        openingStock($this->shop->id, $this->bread->id, '10');

        $this->post(route('business.stock.receipts.preview'), receipt([receiptLine($this->bread->id, '1', '40.80', $this->crate->id)]))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('receipt_preview', [
                'lines' => [[
                    'variant_id' => $this->bread->id,
                    'name' => 'Bread',
                    'sku' => 'BRD',
                    'unit' => 'each',
                    'pack' => 'Crate',
                    'quantity' => '1',
                    'units' => '24',
                    'now' => '10',
                    'after' => '34',
                    'total' => '40.80',
                    // (15.00 + 40.80) / 34 = 1.6412
                    'cost_now' => '1.50',
                    'cost_after' => '1.64',
                ]],
                'total' => '40.80',
                'total_in_base' => '40.80',
                'currency' => 'USD',
                'base_currency' => 'USD',
            ]);

        inBusiness($this->business);
        expect(GoodsReceipt::query()->count())->toBe(0);
    });

    it('leaves costs out for people who receive stock but may not see costs', function () {
        $clerk = stockPerson($this->business, [Permission::ReceiveStock]);

        $this->actingAs($clerk)->post(route('business.stock.receipts.preview'), receipt([receiptLine($this->bread->id, '2', '1.70')]))
            ->assertInertiaFlash('receipt_preview.lines.0.total', '3.40')
            ->assertInertiaFlash('receipt_preview.lines.0.cost_now', null)
            ->assertInertiaFlash('receipt_preview.lines.0.cost_after', null)
            ->assertInertiaFlash('receipt_preview.total_in_base', null);
    });
});

describe('reversing lines', function () {
    beforeEach(function () {
        openingStock($this->shop->id, $this->bread->id, '10');
        $this->received = receipt([receiptLine($this->bread->id, '30', '1.70'), receiptLine($this->sugar->id, '2', '3.00')]);
        receive($this->received)->assertSessionHasNoErrors();
        $this->lines = inBusiness($this->business, fn () => GoodsReceiptLine::query()->orderBy('position')->pluck('id')->all());
    });

    it('writes a reversing receipt that takes the stock out and the cost back (ADR 0004)', function () {
        $id = (string) Str::uuid7();

        reverse($this->received['id'], [$this->lines[0]], $id)->assertRedirect(route('business.stock.receipts.show', $id));

        inBusiness($this->business);
        // (40 x 1.65 - 51.00) / 10 = 1.50
        expect(GoodsReceipt::query()->whereKey($id)->sole())
            ->number->toBe(2)
            ->reverses_receipt_id->toBe($this->received['id'])
            ->store_id->toBe($this->shop->id)
            ->supplier_id->toBe($this->supplier->id)
            ->currency->toBe('USD')
            ->rate_to_base->toBe('1.000000')
            ->total_minor->toBe(-5100)
            ->total_base_minor->toBe(-5100)
            ->note->toBe('Wrong price on the invoice')
            ->and(GoodsReceiptLine::query()->where('receipt_id', $id)->sole())
            ->reverses_line_id->toBe($this->lines[0])
            ->quantity->toBe('-30.000')
            ->base_quantity->toBe('-30.000')
            ->unit_cost_minor->toBe(170)
            ->total_minor->toBe(-5100)
            ->total_base_minor->toBe(-5100)
            ->base_unit_cost_minor->toBe(170)
            ->cost_before_minor->toBe(165)
            ->cost_after_minor->toBe(150)
            ->and(costOf($this->bread->id))->toBe(150)
            ->and(levelOf($this->business, $this->shop->id, $this->bread->id))->toBe('10.000')
            ->and(levelOf($this->business, $this->shop->id, $this->sugar->id))->toBe('2.000');

        expect(StockMovement::query()->where('source_id', $id)->sole())
            ->reason->toBe('receipt_reversed')->source_type->toBe('goods_receipt')->quantity->toBe('-30.000')->unit_cost_minor->toBe(170);

        expect(audited($this->business, 'stock.receipt_reversed')->after)->toEqual([
            'number' => 'GRV-000002',
            'reverses' => 'GRV-000001',
            'shop' => 'Main shop',
            'lines' => 1,
        ]);
    });

    it('reverses a line in another currency at its stored rate and amounts', function () {
        $zwg = receipt([receiptLine($this->sugar->id, '3', '100.00')], ['currency' => 'ZWG', 'rate' => '26.75']);
        receive($zwg)->assertSessionHasNoErrors();
        $line = inBusiness($this->business, fn () => GoodsReceiptLine::query()->where('receipt_id', $zwg['id'])->sole());
        $id = (string) Str::uuid7();

        reverse($zwg['id'], [$line->id], $id)->assertSessionHasNoErrors();

        inBusiness($this->business);
        expect(GoodsReceipt::query()->whereKey($id)->sole())->currency->toBe('ZWG')->rate_to_base->toBe('26.750000')->total_minor->toBe(-30000)->total_base_minor->toBe(-1121);
    });

    it('never reverses a line twice, or a reversal', function () {
        $first = (string) Str::uuid7();
        reverse($this->received['id'], [$this->lines[0]], $first)->assertSessionHasNoErrors();
        reverse($this->received['id'], [$this->lines[0]])->assertSessionHasErrors('line_ids');

        $reversingLine = inBusiness($this->business, fn () => GoodsReceiptLine::query()->where('receipt_id', $first)->sole()->id);
        reverse($first, [$reversingLine])->assertSessionHasErrors('line_ids');

        inBusiness($this->business);
        expect(GoodsReceipt::query()->count())->toBe(2)
            ->and(levelOf($this->business, $this->shop->id, $this->bread->id))->toBe('10.000');
    });

    it('refuses a line from another receipt', function () {
        $other = receipt([receiptLine($this->bread->id, '1', '1.00')]);
        receive($other);
        $otherLine = inBusiness($this->business, fn () => GoodsReceiptLine::query()->where('receipt_id', $other['id'])->sole()->id);

        reverse($this->received['id'], [$otherLine])->assertSessionHasErrors('line_ids');
    });

    it('saves nothing twice when the same reversal is sent again', function () {
        $id = (string) Str::uuid7();
        reverse($this->received['id'], [$this->lines[1]], $id)->assertSessionHasNoErrors();
        reverse($this->received['id'], [$this->lines[1]], $id)->assertRedirect(route('business.stock.receipts.show', $id));

        inBusiness($this->business);
        expect(GoodsReceipt::query()->count())->toBe(2);
    });

    it('may take stock below zero, which the review warns about', function () {
        $this->post(route('business.stock.adjustments.store'), [
            'id' => (string) Str::uuid7(), 'store_id' => $this->shop->id, 'reason' => 'damaged', 'note' => null,
            'lines' => [['variant_id' => $this->bread->id, 'mode' => 'remove', 'quantity' => '35']],
        ])->assertSessionHasNoErrors();

        reverse($this->received['id'], [$this->lines[0]])->assertSessionHasNoErrors();

        // 5 left, 30 reversed: nothing would be left, so the cost stays.
        expect(levelOf($this->business, $this->shop->id, $this->bread->id))->toBe('-25.000')
            ->and(costOf($this->bread->id))->toBe(165);
    });

    it('needs Receive stock and Adjust stock', function () {
        $receiver = stockPerson($this->business, [Permission::ReceiveStock], 'Rudo Banda');
        $adjuster = stockPerson($this->business, [Permission::ReceiveStock, Permission::AdjustStock], 'Farai Ncube');

        $this->actingAs($receiver);
        reverse($this->received['id'], [$this->lines[0]])->assertForbidden();

        $this->actingAs($adjuster);
        reverse($this->received['id'], [$this->lines[0]])->assertSessionHasNoErrors();
    });
});

describe('who may receive stock (EMP-05)', function () {
    it('lets a manager and someone given Receive stock receive', function () {
        $manager = User::factory()->create();
        addMember($this->business, $manager, SystemRole::Manager);
        $clerk = stockPerson($this->business, [Permission::ReceiveStock]);

        $this->actingAs($manager)->get(route('business.stock.receipts.create'))->assertOk();
        $this->actingAs($clerk)->get(route('business.stock.receipts.create'))->assertOk();
        $this->actingAs($clerk)->post(route('business.stock.receipts.store'), receipt([receiptLine($this->bread->id, '1', '1.00')]))->assertRedirect();

        expect(levelOf($this->business, $this->shop->id, $this->bread->id))->toBe('1.000');
    });

    it('lets someone who manages products see goods received but not receive', function () {
        $person = stockPerson($this->business, [Permission::ManageCatalogue]);

        $this->actingAs($person)->get(route('business.stock.receipts.index'))->assertOk();
        $this->actingAs($person)->get(route('business.stock.receipts.create'))->assertForbidden();
        $this->actingAs($person)->post(route('business.stock.receipts.store'), receipt([receiptLine($this->bread->id, '1', '1.00')]))->assertForbidden();
        $this->actingAs($person)->post(route('business.stock.receipts.preview'), receipt([receiptLine($this->bread->id, '1', '1.00')]))->assertForbidden();
    });

    it('keeps out someone with no stock or product permission', function () {
        $person = stockPerson($this->business, [Permission::ManageEmployees]);

        $this->actingAs($person)->get(route('business.stock.receipts.index'))->assertForbidden();
    });

    it('needs the Inventory module', function () {
        $plan = plan('shop');
        $plan->forceFill(['modules' => ['core', 'selling']])->save();
        setLicence($this->business, ['plan_id' => $plan->id]);

        $this->get(route('business.stock.receipts.index'))->assertForbidden();
        receive(receipt([receiptLine($this->bread->id, '1', '1.00')]))->assertForbidden();
    });

    it('is read-only while the licence is suspended', function () {
        setLicence($this->business, ['suspended_at' => now()]);

        receive(receipt([receiptLine($this->bread->id, '1', '1.00')]));

        expect(levelOf($this->business, $this->shop->id, $this->bread->id))->toBeNull();
    });
});

describe('the goods received pages', function () {
    it('lists receipts newest first, filtered by shop and supplier, with totals for people who see costs', function () {
        $avondale = avondaleShop();
        receive(receipt([receiptLine($this->bread->id, '2', '1.50')]));
        $this->travel(1)->minutes();
        receive(receipt([receiptLine($this->bread->id, '3', '100.00')], ['store_id' => $avondale->id, 'supplier_id' => null, 'currency' => 'ZWG', 'rate' => '26.75']));

        $this->get(route('business.stock.receipts.index'))->assertInertia(fn (Assert $page) => $page
            ->component('business/stock/receipts/index')
            ->where('receipts.0.number', 'GRV-000002')
            ->where('receipts.0.shop', 'Avondale')
            ->where('receipts.0.supplier', null)
            ->where('receipts.0.currency', 'ZWG')
            ->where('receipts.0.total', '300.00')
            ->where('receipts.0.lines', 1)
            ->where('receipts.1.number', 'GRV-000001')
            ->where('receipts.1.supplier', 'Bulawayo Wholesalers')
            ->where('receipts.1.by', 'Tendai Moyo')
            ->where('pagination.total', 2)
            ->where('canReceive', true)
        );

        $this->get(route('business.stock.receipts.index', ['store_id' => $avondale->id]))->assertInertia(fn (Assert $page) => $page->has('receipts', 1));
        $this->get(route('business.stock.receipts.index', ['supplier_id' => $this->supplier->id]))->assertInertia(fn (Assert $page) => $page
            ->has('receipts', 1)->where('receipts.0.number', 'GRV-000001'));

        $viewer = stockPerson($this->business, [Permission::ManageCatalogue]);
        $this->actingAs($viewer)->get(route('business.stock.receipts.index'))->assertInertia(fn (Assert $page) => $page
            ->where('receipts.0.total', null)->where('canReceive', false));
    });

    it('shows one receipt\'s lines, with what was reversed and by which receipt', function () {
        $form = receipt([receiptLine($this->bread->id, '1', '30.00', $this->crate->id, ['supplier_code' => 'BW-001']), receiptLine($this->sugar->id, '2', '1.10')]);
        receive($form);
        $line = inBusiness($this->business, fn () => GoodsReceiptLine::query()->where('receipt_id', $form['id'])->where('position', 1)->sole()->id);
        $reversal = (string) Str::uuid7();
        $this->post(route('business.stock.receipts.reverse', $form['id']), ['id' => $reversal, 'line_ids' => [$line], 'note' => null])->assertSessionHasNoErrors();

        $this->get(route('business.stock.receipts.show', $form['id']))->assertInertia(fn (Assert $page) => $page
            ->component('business/stock/receipts/show')
            ->where('receipt.number', 'GRV-000001')
            ->where('receipt.supplier', 'Bulawayo Wholesalers')
            ->where('receipt.supplier_invoice', 'INV-4471')
            ->where('receipt.invoice_date', '2026-12-11')
            ->where('receipt.reverses', null)
            ->where('receipt.reversed_by', ['GRV-000002'])
            ->where('receipt.lines.0.name', 'Bread')
            ->where('receipt.lines.0.pack', 'Crate')
            ->where('receipt.lines.0.quantity', '1')
            ->where('receipt.lines.0.units', '24')
            ->where('receipt.lines.0.unit_cost', '30.00')
            ->where('receipt.lines.0.total', '30.00')
            ->where('receipt.lines.0.cost_after', '1.25')
            ->where('receipt.lines.0.supplier_code', 'BW-001')
            ->where('receipt.lines.0.reversed', true)
            ->where('receipt.lines.1.reversed', false)
            ->where('receipt.total', '32.20')
            ->where('canReverse', true)
        );

        $this->get(route('business.stock.receipts.show', $reversal))->assertInertia(fn (Assert $page) => $page
            ->where('receipt.reverses', ['id' => $form['id'], 'number' => 'GRV-000001'])
            ->where('receipt.lines.0.quantity', '-1')
            ->where('receipt.total', '-30.00')
            ->where('canReverse', false));
    });

    it('hides costs on a receipt from people who may not see them', function () {
        $form = receipt([receiptLine($this->bread->id, '1', '1.00')]);
        receive($form);
        $clerk = stockPerson($this->business, [Permission::ReceiveStock]);

        $this->actingAs($clerk)->get(route('business.stock.receipts.show', $form['id']))->assertInertia(fn (Assert $page) => $page
            ->where('receipt.lines.0.unit_cost', null)
            ->where('receipt.lines.0.cost_after', null)
            ->where('receipt.total', null)
            ->where('canReverse', false));
    });

    it('does not show another business\'s receipt', function () {
        $form = receipt([receiptLine($this->bread->id, '1', '1.00')]);
        receive($form);
        $other = User::factory()->withTwoFactor()->create();
        createBusiness('Shop B', 'BYO1', $other);

        $this->actingAs($other)->get(route('business.stock.receipts.show', $form['id']))->assertNotFound();
    });

    it('offers the open shops, active suppliers, currencies and each shop\'s rates on the form', function () {
        inBusiness($this->business, function () {
            Supplier::query()->forceCreate(['name' => 'Gone', 'archived_at' => now()]);
            ExchangeRate::query()->create(['currency' => 'ZWG', 'rate' => '26.75', 'effective_at' => now()->subDay(), 'store_id' => null]);
        });

        $this->get(route('business.stock.receipts.create', ['supplier_id' => $this->supplier->id]))->assertInertia(fn (Assert $page) => $page
            ->component('business/stock/receipts/create')
            ->where('shops.0.name', 'Main shop')
            ->where('suppliers', [['id' => $this->supplier->id, 'name' => 'Bulawayo Wholesalers', 'currency' => 'USD']])
            ->where('currencies', ['USD', 'ZWG', 'ZAR'])
            ->where('baseCurrency', 'USD')
            ->where("rates.{$this->shop->id}.ZWG", '26.75')
            ->where('start.supplier_id', $this->supplier->id)
            ->where('maxLines', 200)
            ->where('canSeeCosts', true)
        );
    });

    it('finds items to receive by name, SKU, barcode or a pack\'s barcode, with their bought packs', function () {
        inBusiness($this->business, fn () => VariantBarcode::query()->create(['variant_id' => $this->bread->id, 'pack_id' => $this->crate->id, 'barcode' => '16001234567893']));

        $found = $this->getJson(route('business.stock.receipts.lookup', ['q' => 'bread', 'store_id' => $this->shop->id, 'supplier_id' => $this->supplier->id]))->assertOk()->json('items');

        expect($found)->toHaveCount(1)
            ->and($found[0])->toMatchArray(['variant_id' => $this->bread->id, 'name' => 'Bread', 'unit' => 'each', 'fractions' => false, 'level' => '0', 'pack_id' => null, 'supplier_code' => null])
            ->and($found[0]['packs'])->toBe([['id' => $this->crate->id, 'name' => 'Crate', 'factor' => '24']]);

        expect($this->getJson(route('business.stock.receipts.lookup', ['q' => '16001234567893', 'store_id' => $this->shop->id]))->json('items.0.pack_id'))->toBe($this->crate->id);
    });

    it('starts a known item in the pack and code it was last bought in from the supplier', function () {
        receive(receipt([receiptLine($this->bread->id, '1', '30.00', $this->crate->id, ['supplier_code' => 'BW-001'])]));

        $found = $this->getJson(route('business.stock.receipts.lookup', ['q' => 'BW-001', 'store_id' => $this->shop->id, 'supplier_id' => $this->supplier->id]))->json('items');

        expect($found[0])->toMatchArray(['variant_id' => $this->bread->id, 'pack_id' => $this->crate->id, 'supplier_code' => 'BW-001', 'level' => '24']);
    });

    it('lists receipts among an item\'s movements', function () {
        receive(receipt([receiptLine($this->bread->id, '2', '1.50')]));

        $this->get(route('business.stock.show', ['variant' => $this->bread->id, 'type' => 'goods_receipt']))->assertInertia(fn (Assert $page) => $page
            ->has('movements', 1)
            ->where('movements.0.type', 'goods_receipt')
            ->where('movements.0.reason', 'received')
            ->where('movements.0.goods_receipt', 'GRV-000001')
            ->where('movements.0.goods_receipt_id', inBusiness($this->business, fn () => GoodsReceipt::query()->sole()->id)));
    });

    it('says what happened in Activity, without amounts', function () {
        $form = receipt([receiptLine($this->bread->id, '2', '1.50')]);
        receive($form);
        receive(receipt([receiptLine($this->bread->id, '2', '1.50'), receiptLine($this->sugar->id, '1', '1.00')], ['supplier_id' => null]));
        $line = inBusiness($this->business, fn () => GoodsReceiptLine::query()->where('receipt_id', $form['id'])->sole()->id);
        $this->post(route('business.stock.receipts.reverse', $form['id']), ['id' => (string) Str::uuid7(), 'line_ids' => [$line], 'note' => null]);

        $summaries = array_column($this->get(route('business.activity', ['area' => 'stock']))->viewData('page')['props']['entries'], 'summary');

        expect($summaries)->toContain('Received 1 item from Bulawayo Wholesalers into Main shop (GRV-000001)')
            ->and($summaries)->toContain('Received 2 items into Main shop (GRV-000002)')
            ->and($summaries)->toContain('Reversed 1 line of GRV-000001 in Main shop (GRV-000003)');
    });
});

it('never changes or deletes a receipt', function (string $table) {
    receive(receipt([receiptLine($this->bread->id, '1', '1.00')]));

    inBusiness($this->business, function () use ($table) {
        expect(fn () => DB::transaction(fn () => DB::update("update {$table} set business_id = business_id")))->toThrow(QueryException::class, 'append-only')
            ->and(fn () => DB::transaction(fn () => DB::delete("delete from {$table}")))->toThrow(QueryException::class, 'append-only');
    });
})->with(['goods_receipts', 'goods_receipt_lines']);

describe('tenant isolation', function () {
    beforeEach(function () {
        receive(receipt([receiptLine($this->bread->id, '1', '1.00')]));
        $this->b = createBusiness('Shop B', 'BYO1');
        inBusiness($this->b);
    });

    it('hides another business\'s receipts and suppliers', function (string $table) {
        expect(count(DB::select("select id from {$table} where business_id = ?", [$this->business->id])))->toBe(0);
    })->with(['goods_receipts', 'goods_receipt_lines', 'suppliers', 'supplier_items']);

    it('refuses to write a receipt for another business, even with raw SQL', function () {
        DB::transaction(fn () => DB::insert(
            "insert into goods_receipts (id, business_id, number, store_id, currency, rate_to_base, total_minor, total_base_minor, occurred_at) values (gen_random_uuid(), ?, 99, ?, 'USD', 1, 0, 0, now())",
            [$this->business->id, $this->shop->id],
        ));
    })->throws(QueryException::class, 'row-level security');

    it('refuses to write a supplier for another business, even with raw SQL', function () {
        DB::transaction(fn () => DB::insert(
            "insert into suppliers (id, business_id, name) values (gen_random_uuid(), ?, 'Sneaky')",
            [$this->business->id],
        ));
    })->throws(QueryException::class, 'row-level security');

    it('lists no audit entry of another business', function () {
        expect(AuditLogEntry::query()->where('action', 'stock.received')->count())->toBe(0);
    });
});

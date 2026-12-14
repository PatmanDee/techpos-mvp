<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Cash\Models\CashMovement;
use App\Domain\Identity\Models\Membership;
use App\Domain\Sales\Models\RefundPayout;
use App\Domain\Sales\Models\ReversalFlag;
use App\Domain\Sales\Models\SaleFlag;
use App\Domain\Sales\Models\SaleTender;
use App\Domain\Stock\Models\StockMovement;
use App\Domain\Tenancy\TenantContext;
use App\Features\TillExchange;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;

/*
| Stage 5 slice 5, ADR 0026 part 9 (RET-04, RET-03, RET-05, ADR 0002,
| ADR 0006): an exchange is a refund of the returned goods plus a new sale,
| linked by an exchange credit: a refund payout of kind exchange naming the
| new sale, and a sale tender of kind exchange naming the refund, for the
| same amount in the same currency. Each half keeps its own invariant. The
| server checks the link once both halves are stored, flags what does not
| match and never refuses either half.
*/

const EXCHANGE_AT = '2026-11-28T10:00:00+02:00';

/**
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function exchangeItem(string $table, array $data): array
{
    return [
        'op' => 'PUT',
        'table' => $table,
        'id' => $data['id'],
        'data' => $data,
        'idempotency_key' => "{$table}:{$data['id']}",
        'device_ts' => EXCHANGE_AT,
    ];
}

/**
 * The original sale: two loaves at USD 4.75, paid USD 10 cash, change ZWG 20.
 *
 * @return list<array<string, mixed>>
 */
function originalSaleItems(): array
{
    return saleItems(
        line: ['id' => test()->saleLineId, 'item_id' => test()->bread, 'quantity' => '2', 'unit_price_minor' => 475],
        saleId: test()->saleId,
    );
}

/**
 * The refund half: one loaf back (USD 4.75, VAT 0.64), the credit on the new
 * sale and anything left paid back in cash.
 *
 * @param  list<array<string, mixed>>  $payouts
 * @return list<array<string, mixed>>
 */
function exchangeRefundItems(array $payouts, array $refund = []): array
{
    $refundId = $refund['id'] ?? test()->refundId;

    return [
        exchangeItem('refunds', array_merge([
            'id' => $refundId,
            'sale_id' => test()->saleId,
            'receipt_number' => 'HRE1-POS1-000002',
            'cashier_membership_id' => test()->ownerMembership->id,
            'approved_by_membership_id' => null,
            'currency' => 'USD',
            'base_currency' => 'USD',
            'rate' => '1',
            'total_minor' => 475,
            'tax_minor' => 64,
            'rounding_minor' => 0,
            'reason' => 'Wrong size',
        ], $refund)),
        exchangeItem('refund_lines', [
            'id' => (string) Str::uuid7(),
            'refund_id' => $refundId,
            'position' => 1,
            'sale_line_id' => test()->saleLineId,
            'item_id' => test()->bread,
            'name' => 'Bread',
            'quantity' => '1',
            'total_minor' => 475,
            'tax_minor' => 64,
            'restock' => true,
        ]),
        ...array_map(fn (array $payout, int $i) => exchangeItem('refund_payouts', array_merge([
            'id' => (string) Str::uuid7(),
            'refund_id' => $refundId,
            'position' => $i + 1,
            'kind' => 'exchange',
            'method' => null,
            'currency' => 'USD',
            'rate' => '1',
            'exchange_sale_id' => test()->newSaleId,
        ], $payout)), $payouts, array_keys($payouts)),
    ];
}

/**
 * The sale half: one item at $price (VAT-inclusive 15.5%), paid by the
 * credit and, for the rest, the tenders given.
 *
 * @param  list<array<string, mixed>>  $tenders
 * @return list<array<string, mixed>>
 */
function exchangeSaleItems(int $price, int $tax, array $tenders, array $sale = []): array
{
    $saleId = $sale['id'] ?? test()->newSaleId;

    return [
        exchangeItem('sales', array_merge([
            'id' => $saleId,
            'receipt_number' => 'HRE1-POS1-000003',
            'cashier_membership_id' => test()->ownerMembership->id,
            'currency' => 'USD',
            'base_currency' => 'USD',
            'rate' => '1',
            'prices_include_tax' => true,
            'subtotal_minor' => $price,
            'discount_minor' => 0,
            'cart_discount_minor' => 0,
            'tax_minor' => $tax,
            'total_minor' => $price,
            'rounding_minor' => 0,
        ], $sale)),
        exchangeItem('sale_lines', [
            'id' => (string) Str::uuid7(),
            'sale_id' => $saleId,
            'position' => 1,
            'item_id' => test()->milk,
            'name' => 'Milk',
            'unit_price_minor' => $price,
            'quantity' => '1',
            'tax_category' => 'standard',
            'tax_rate' => '15.5',
            'discount_minor' => 0,
            'cart_discount_minor' => 0,
            'amount_minor' => $price,
            'tax_minor' => $tax,
            'total_minor' => $price,
        ]),
        ...array_map(fn (array $tender, int $i) => exchangeItem('sale_tenders', array_merge([
            'id' => (string) Str::uuid7(),
            'sale_id' => $saleId,
            'position' => $i + 1,
            'kind' => 'exchange',
            'method' => 'exchange',
            'currency' => 'USD',
            'rate' => '1',
            'fee_minor' => null,
            'refund_id' => test()->refundId,
        ], $tender)), $tenders, array_keys($tenders)),
    ];
}

/**
 * Milk at USD 6.00 (VAT 0.81): the loaf's USD 4.75 credit and USD 1.25 cash.
 *
 * @return list<array<string, mixed>>
 */
function dearerExchange(): array
{
    return [
        ...exchangeRefundItems([['amount_minor' => 475, 'in_sale_currency_minor' => 475]]),
        ...exchangeSaleItems(600, 81, [
            ['amount_minor' => 475, 'in_sale_currency_minor' => 475],
            ['kind' => 'cash', 'method' => 'cash', 'amount_minor' => 125, 'in_sale_currency_minor' => 125, 'refund_id' => null],
        ]),
    ];
}

/**
 * Milk at USD 3.00 (VAT 0.40): USD 3.00 of the credit, and USD 1.75 back in cash.
 *
 * @return list<array<string, mixed>>
 */
function cheaperExchange(): array
{
    return [
        ...exchangeRefundItems([
            ['amount_minor' => 300, 'in_sale_currency_minor' => 300],
            ['kind' => 'cash', 'amount_minor' => 175, 'in_sale_currency_minor' => 175, 'exchange_sale_id' => null],
        ]),
        ...exchangeSaleItems(300, 40, [['amount_minor' => 300, 'in_sale_currency_minor' => 300]]),
    ];
}

/**
 * @return list<string>
 */
function saleFlagsOf(string $saleId): array
{
    return SaleFlag::query()->where('sale_id', $saleId)->get()
        ->map(fn (SaleFlag $flag): string => $flag->reason->value)->sort()->values()->all();
}

/**
 * @return list<string>
 */
function refundFlagsOf(string $refundId): array
{
    return ReversalFlag::query()->where('subject_id', $refundId)->get()
        ->map(fn (ReversalFlag $flag): string => $flag->reason->value)->sort()->values()->all();
}

/**
 * @return array<string, string>
 */
function movedStock(string $sourceId): array
{
    return StockMovement::query()->where('source_id', $sourceId)->get()
        ->mapWithKeys(fn (StockMovement $m): array => [$m->variant_id => $m->quantity])->all();
}

/**
 * @return array<string, int>
 */
function movedCash(string $sourceId): array
{
    return CashMovement::query()->where('source_id', $sourceId)->get()
        ->mapWithKeys(fn (CashMovement $m): array => [$m->currency => $m->amount_minor])->all();
}

beforeEach(function () {
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Shop A', 'HRE1', $this->owner);
    $this->ownerMembership = inBusiness($this->business, fn () => Membership::query()->sole());
    [$this->device, $this->token] = syncDevice($this->business);
    app(TenantContext::class)->forget();

    $this->saleId = (string) Str::uuid7();
    $this->saleLineId = (string) Str::uuid7();
    $this->refundId = (string) Str::uuid7();
    $this->newSaleId = (string) Str::uuid7();
    $this->bread = (string) Str::uuid7();
    $this->milk = (string) Str::uuid7();

    upload(originalSaleItems())->assertOk()->assertJsonPath('flagged', []);
});

describe('an exchange for dearer goods (RET-04)', function () {
    it('stores both halves with their link and flags nothing', function () {
        $items = dearerExchange();

        upload($items)->assertOk()->assertExactJson(['acked' => array_column($items, 'id'), 'flagged' => []]);

        inBusiness($this->business);
        expect(RefundPayout::query()->where('kind', 'exchange')->sole()->exchange_sale_id)->toBe($this->newSaleId)
            ->and(SaleTender::query()->where('kind', 'exchange')->sole()->refund_id)->toBe($this->refundId)
            ->and(saleFlagsOf($this->newSaleId))->toBe([])
            ->and(refundFlagsOf($this->refundId))->toBe([]);
    });

    it('moves stock both ways and only the cash paid into the drawer, once (RET-05)', function () {
        upload(dearerExchange())->assertOk();
        upload(dearerExchange())->assertOk();

        inBusiness($this->business);
        expect(movedStock($this->refundId))->toBe([$this->bread => '1.000'])
            ->and(movedStock($this->newSaleId))->toBe([$this->milk => '-1.000'])
            ->and(movedCash($this->refundId))->toBe([])
            ->and(movedCash($this->newSaleId))->toBe(['USD' => 125]);
    });

    it('writes the exchange to the audit log once', function () {
        upload(dearerExchange())->assertOk();
        upload(dearerExchange())->assertOk();

        $entry = audited($this->business, 'exchange.made');

        expect($entry->subject_id)->toBe($this->refundId)
            ->and($entry->after)->toMatchArray([
                'receipt' => 'HRE1-POS1-000002',
                'sale_receipt' => 'HRE1-POS1-000003',
                'returned' => 'USD 4.75',
                'credit' => 'USD 4.75',
                'new_total' => 'USD 6.00',
            ])
            ->and(inBusiness($this->business, fn () => AuditLogEntry::query()->where('action', 'exchange.made')->count()))->toBe(1);
    });
});

describe('an exchange for cheaper goods (RET-04, RET-03)', function () {
    it('pays the rest back from the refund and balances both halves', function () {
        $items = cheaperExchange();

        upload($items)->assertOk()->assertExactJson(['acked' => array_column($items, 'id'), 'flagged' => []]);

        inBusiness($this->business);
        expect(movedCash($this->refundId))->toBe(['USD' => -175])
            ->and(movedCash($this->newSaleId))->toBe([])
            ->and(movedStock($this->newSaleId))->toBe([$this->milk => '-1.000']);
    });
});

describe('the two halves apart (ADR 0006)', function () {
    it('flags a refund whose new sale has not arrived, and matches it when the sale comes', function () {
        $items = dearerExchange();

        upload(array_slice($items, 0, 3))->assertOk()
            ->assertJsonFragment(['id' => $this->refundId, 'reason' => 'exchange_unmatched']);
        upload(array_slice($items, 3))->assertOk();

        inBusiness($this->business);
        expect(refundFlagsOf($this->refundId))->toBe(['exchange_matched', 'exchange_unmatched'])
            ->and(saleFlagsOf($this->newSaleId))->toBe([]);
    });

    it('flags a sale whose refund has not arrived, and matches it when the refund comes', function () {
        $items = dearerExchange();

        upload(array_slice($items, 3))->assertOk()
            ->assertJsonFragment(['id' => $this->newSaleId, 'reason' => 'exchange_unmatched']);
        upload(array_slice($items, 0, 3))->assertOk();

        inBusiness($this->business);
        expect(saleFlagsOf($this->newSaleId))->toBe(['exchange_matched', 'exchange_unmatched'])
            ->and(refundFlagsOf($this->refundId))->toBe([])
            ->and(audited($this->business, 'exchange.made')->subject_id)->toBe($this->refundId);
    });

    it('adds a mismatch found when the other half arrives', function () {
        upload(exchangeRefundItems([['amount_minor' => 475, 'in_sale_currency_minor' => 475]]))->assertOk();
        upload(exchangeSaleItems(600, 81, [
            ['amount_minor' => 400, 'in_sale_currency_minor' => 400],
            ['kind' => 'cash', 'method' => 'cash', 'amount_minor' => 200, 'in_sale_currency_minor' => 200, 'refund_id' => null],
        ]))->assertOk();

        inBusiness($this->business);
        expect(refundFlagsOf($this->refundId))->toBe(['exchange_matched', 'exchange_mismatch', 'exchange_unmatched'])
            ->and(saleFlagsOf($this->newSaleId))->toBe(['exchange_mismatch']);
    });
});

describe('a link that does not match', function () {
    it('keeps both halves and flags each', function (array $payout, array $tender) {
        $items = [
            ...exchangeRefundItems([array_merge(['amount_minor' => 475, 'in_sale_currency_minor' => 475], $payout)]),
            ...exchangeSaleItems(600, 81, [
                array_merge(['amount_minor' => 475, 'in_sale_currency_minor' => 475], $tender),
                ['kind' => 'cash', 'method' => 'cash', 'amount_minor' => 125, 'in_sale_currency_minor' => 125, 'refund_id' => null],
            ]),
        ];

        upload($items)->assertOk()->assertJsonPath('acked', array_column($items, 'id'));

        inBusiness($this->business);
        expect(refundFlagsOf($this->refundId))->toContain('exchange_mismatch')
            ->and(saleFlagsOf($this->newSaleId))->toContain('exchange_mismatch');
    })->with([
        'amounts differ' => [['amount_minor' => 470, 'in_sale_currency_minor' => 470], []],
        'the payout names no sale' => [['exchange_sale_id' => null], []],
        'the tender names no refund' => [[], ['refund_id' => null]],
        'the payout names another sale' => [['exchange_sale_id' => (string) Str::uuid7()], []],
    ]);

    it('flags a second sale that spends the same credit', function () {
        upload(cheaperExchange())->assertOk();
        $second = (string) Str::uuid7();

        upload(exchangeSaleItems(300, 40, [['amount_minor' => 300, 'in_sale_currency_minor' => 300]], ['id' => $second, 'receipt_number' => 'HRE1-POS1-000004']))
            ->assertOk()
            ->assertJsonFragment(['id' => $second, 'reason' => 'exchange_reused']);

        inBusiness($this->business);
        expect(saleFlagsOf($this->newSaleId))->toBe([]);
    });

    it('refuses an exchange credit given as change', function () {
        $items = saleItems(sale: ['receipt_number' => 'HRE1-POS1-000005'], change: ['kind' => 'exchange', 'currency' => 'USD', 'amount_minor' => 50, 'rate' => '1']);

        upload($items)->assertOk()->assertJsonFragment(['id' => $items[3]['id'], 'reason' => 'invalid']);
    });
});

it('flags a void of a sale paid with an exchange credit (RET-06)', function () {
    upload(dearerExchange())->assertOk();
    $voidId = (string) Str::uuid7();

    upload([exchangeItem('sale_voids', [
        'id' => $voidId,
        'sale_id' => $this->newSaleId,
        'cashier_membership_id' => $this->ownerMembership->id,
        'approved_by_membership_id' => $this->ownerMembership->id,
        'reason' => 'Wrong',
    ])])->assertOk()->assertJsonFragment(['id' => $voidId, 'reason' => 'void_of_exchange']);
});

it('never matches a credit with another business\'s refund (ADR 0003)', function () {
    upload(cheaperExchange())->assertOk();

    $other = createBusiness('Shop B', 'BYO1');
    $this->ownerMembership = inBusiness($other, fn () => Membership::query()->sole());
    [, $otherToken] = syncDevice($other);
    $otherSale = (string) Str::uuid7();

    upload(exchangeSaleItems(300, 40, [['amount_minor' => 300, 'in_sale_currency_minor' => 300]], ['id' => $otherSale, 'receipt_number' => 'BYO1-POS1-000001']), $otherToken)
        ->assertOk()
        ->assertJsonFragment(['id' => $otherSale, 'reason' => 'exchange_unmatched']);

    inBusiness($other);
    expect(saleFlagsOf($otherSale))->toBe(['exchange_unmatched'])
        ->and(RefundPayout::query()->count())->toBe(0);
});

it('keeps exchanges on the till off until the flag is on', function () {
    $show = fn () => $this->withToken($this->token)->getJson('/api/v1/device')->assertOk();

    $show()->assertJsonPath('features.till_exchange', false);

    app('auth')->forgetGuards();
    Feature::for($this->business)->activate(TillExchange::class);

    $show()->assertJsonPath('features.till_exchange', true);
});

<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Credit\Models\AccountBalance;
use App\Domain\Customers\Models\Customer;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\SystemRole;
use App\Domain\Messaging\Contracts\SendsBusinessMessages;
use App\Domain\Messaging\Fakes\FakeBusinessMessageSender;
use App\Domain\Messaging\Models\BusinessMessage;
use App\Domain\Profit\ProfitFilters;
use App\Domain\Profit\ProfitReport;
use App\Domain\Sales\Models\Refund;
use App\Domain\Sales\Models\ReversalFlag;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleFlag;
use App\Domain\Sales\Models\SaleVoid;
use App\Domain\Shifts\Models\Shift;
use App\Domain\Shifts\Models\ShiftFlag;
use App\Domain\Shifts\Models\ShiftResult;
use App\Domain\Stock\Models\StockAdjustmentFlag;
use App\Domain\Stock\Models\StockLevel;
use App\Domain\Stock\Models\StockMovement;
use App\Domain\Sync\Models\SyncUploadItem;
use App\Domain\Wallet\Models\WalletBalance;
use App\Features\TillCredit;
use App\Features\TillExpenses;
use App\Features\TillShifts;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Laravel\Pennant\Feature;

require_once __DIR__.'/../../Support/sync.php';

// The demo data command (SETUP.md). The expected figures come from
// scripts/demo-expected.py, which reads the same data file and shares no
// code with the app: never edit them to match it.

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 13:00', 'Africa/Harare'));
    $this->business = createBusiness('Demo Mart', 'DEMO1', plan: 'shop');
    addMember($this->business, User::factory()->create(), SystemRole::Cashier);
    addDevice($this->business, 'POS1');
    $this->expected = json_decode(file_get_contents(base_path('tests/Fixtures/demo-expected.json')), true);
});

/**
 * Rows the command writes, by table, for "adds nothing" checks.
 *
 * @return array<string, int>
 */
function demoRows(): array
{
    $rows = [];

    foreach ([Product::class, Customer::class, Sale::class, StockMovement::class, SyncUploadItem::class, AuditLogEntry::class] as $model) {
        $rows[$model] = $model::query()->count();
    }

    return $rows;
}

/**
 * A sale made on another till, not by the command.
 */
function sellByHand(): void
{
    [, test()->token] = syncDevice(test()->business, 'POS2');
    test()->ownerMembership = inBusiness(test()->business, fn () => Membership::query()->oldest()->firstOrFail());
    upload(saleItems(['receipt_number' => 'DEMO1-POS2-000001']))->assertOk();
}

it('fills the business with figures that match the ones worked out separately, and one flag left on purpose', function () {
    $this->artisan('demo:fill', ['business' => $this->business->id])->assertSuccessful();

    inBusiness($this->business, function () {
        $store = Shift::query()->firstOrFail()->store_id;

        foreach (['shop' => $store, 'all' => null] as $which => $storeId) {
            $profit = app(ProfitReport::class)->of(ProfitFilters::days('2026-12-02', '2026-12-15', $storeId))->profit;
            $minor = fn ($money): int => $money->getMinorAmount()->toInt();

            expect([
                'sales' => $minor($profit->sales),
                'refunds' => $minor($profit->refunds),
                'left_out' => $minor($profit->leftOut),
                'cost_of_goods' => $minor($profit->costOfGoods),
                'fees' => $minor($profit->fees),
                'expenses' => $minor($profit->expenses),
                'stock_losses' => $minor($profit->stockLosses),
                'profit' => $minor($profit->profit),
                'covered_percent' => $profit->coveredPercent,
            ])->toBe($this->expected['profit'][$which]);
        }

        $variants = ProductVariant::query()->get()->keyBy('sku');
        $levels = StockLevel::query()->pluck('quantity', 'variant_id');
        expect($variants->map->cost_minor->sortKeys()->all())->toBe(collect($this->expected['unit_costs'])->sortKeys()->all());

        foreach ($this->expected['stock'] as $sku => $quantity) {
            expect((string) BigDecimal::of($levels[$variants[$sku]->id])->strippedOfTrailingZeros())
                ->toBe((string) BigDecimal::of($quantity)->strippedOfTrailingZeros(), $sku);
        }

        $customers = Customer::query()->orderBy('phone')->pluck('id')->all();

        foreach (['accounts' => AccountBalance::class, 'wallets' => WalletBalance::class] as $book => $model) {
            $balances = $model::query()->pluck('balance_minor', 'customer_id');
            expect(array_map(fn (string $id): int => $balances[$id] ?? 0, $customers))->toBe(array_values($this->expected[$book]));
        }

        $shifts = Shift::query()->orderBy('device_created_at')->get();
        expect($shifts)->toHaveCount(14);

        foreach ($shifts as $i => $shift) {
            $results = ShiftResult::query()->where('shift_id', $shift->id)->orderBy('currency')->get();
            expect($results->pluck('expected_minor', 'currency')->all())->toBe($this->expected['shifts'][$i]['expected'])
                ->and($results->pluck('variance_minor', 'currency')->all())->toBe($this->expected['shifts'][$i]['difference']);
        }

        expect(Sale::query()->count())->toBe($this->expected['counts']['sales made'])
            ->and(Refund::query()->count())->toBe($this->expected['counts']['refunds'])
            ->and(SaleVoid::query()->count())->toBe($this->expected['counts']['voids'])
            ->and(Sale::query()->where('device_created_at', '>=', '2026-12-15 22:00')->count())->toBe(0);
    });

    inBusiness($this->business, function () {
        expect(SyncUploadItem::query()->where('status', '!=', SyncUploadItem::APPLIED)->count())->toBe(0)
            ->and(SaleFlag::query()->get(['reason', 'details'])->toArray())->toBe([])
            ->and(ReversalFlag::query()->get(['reason', 'details'])->toArray())->toBe([])
            ->and(StockAdjustmentFlag::query()->count())->toBe(0)
            ->and(ShiftFlag::query()->get()->map(fn (ShiftFlag $flag): string => $flag->reason->value)->all())->toBe(['cash_not_allowed'])
            ->and(BusinessMessage::query()->count())->toBe(0)
            ->and(StockMovement::query()->where('occurred_at', '>=', '2026-12-15 22:00')->count())->toBe(0)
            ->and(Feature::for($this->business)->active(TillShifts::class))->toBeTrue()
            ->and(Feature::for($this->business)->active(TillCredit::class))->toBeTrue()
            ->and(Feature::for($this->business)->active(TillExpenses::class))->toBeTrue();
    });

    // The clock is put back.
    expect(CarbonImmutable::now('Africa/Harare')->format('Y-m-d H:i'))->toBe('2026-12-16 13:00');
});

it('adds nothing the second time, touches no other business, and stops once there are other sales', function () {
    $other = createBusiness('Mbare Hardware', 'MBR1');
    addDevice($other, 'POS1');
    $elsewhere = inBusiness($other, demoRows(...));

    $this->artisan('demo:fill', ['business' => $this->business->id])->assertSuccessful();
    $filled = inBusiness($this->business, demoRows(...));

    $this->travel(1)->days();
    $this->artisan('demo:fill', ['business' => $this->business->id])
        ->expectsOutputToContain('already')->assertSuccessful();

    expect(inBusiness($this->business, demoRows(...)))->toBe($filled)
        ->and(inBusiness($other, demoRows(...)))->toBe($elsewhere)
        ->and(inBusiness($other, fn () => Feature::for($other)->active(TillShifts::class)))->toBeFalse();

    sellByHand();
    $before = inBusiness($this->business, demoRows(...));
    $this->artisan('demo:fill', ['business' => $this->business->id])
        ->expectsOutputToContain('did not make')->assertFailed();

    expect(inBusiness($this->business, demoRows(...)))->toBe($before);
});

it('refuses outside local and testing', function () {
    $before = inBusiness($this->business, demoRows(...));
    $this->app->detectEnvironment(fn (): string => 'production');

    $this->artisan('demo:fill', ['business' => $this->business->id])->assertFailed();

    expect(inBusiness($this->business, demoRows(...)))->toBe($before);
});

it('refuses a business with sales the command did not make', function () {
    sellByHand();
    $before = inBusiness($this->business, demoRows(...));

    $this->artisan('demo:fill', ['business' => $this->business->id])
        ->expectsOutputToContain('did not make')->assertFailed();

    expect(inBusiness($this->business, demoRows(...)))->toBe($before);
});

it('refuses when messages could really be sent', function () {
    $this->app->bind(SendsBusinessMessages::class, FakeBusinessMessageSender::class);

    $this->artisan('demo:fill', ['business' => $this->business->id])->assertFailed();

    expect(inBusiness($this->business, fn () => Customer::query()->count()))->toBe(0);
});

it('refuses without the till or an unknown business', function () {
    $this->artisan('demo:fill', ['business' => $this->business->id, '--till' => 'POS9'])->assertFailed();
    $this->artisan('demo:fill', ['business' => '01a27dba-0000-72e1-a5df-06a8dd575b68'])->assertFailed();
    $this->artisan('demo:fill', ['business' => 'not-an-id'])->assertFailed();
});

it('leaves nothing behind when it fails part way', function () {
    $before = inBusiness($this->business, demoRows(...));
    SaleVoid::creating(fn () => throw new RuntimeException('Stopped half way'));

    expect(fn () => $this->artisan('demo:fill', ['business' => $this->business->id])->run())->toThrow(RuntimeException::class, 'Stopped half way');

    expect(inBusiness($this->business, demoRows(...)))->toBe($before)
        ->and(CarbonImmutable::now('Africa/Harare')->format('Y-m-d H:i'))->toBe('2026-12-16 13:00');
});

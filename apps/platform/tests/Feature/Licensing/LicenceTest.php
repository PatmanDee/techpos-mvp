<?php

use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\LicenceStatus;
use App\Domain\Licensing\Limit;
use App\Domain\Licensing\Models\Licence;
use App\Domain\Licensing\Models\ModuleDefinition;
use App\Domain\Licensing\Models\Plan;
use App\Domain\Licensing\Module;
use App\Domain\Tenancy\Actions\CreateBusiness;
use App\Domain\Tenancy\BusinessType;
use App\Domain\Tenancy\Data\NewBusiness;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| ADR 0016: plans and modules are global tables; each business's licence
| is a tenant table (business_id, scope, row-level security) whose history
| is append-only. The status follows the dates: trial or active, then grace
| after the end date, then suspended after the grace days.
*/

describe('plans and modules (global)', function () {
    it('seeds the four plans with their modules, limits and USD price per shop', function () {
        expect(Plan::query()->orderBy('position')->pluck('key')->all())
            ->toBe(['free', 'stock_only', 'shop', 'business']);

        $shop = plan('shop');
        expect($shop->modules())->toBe([Module::Core, Module::Selling, Module::Inventory, Module::Insights, Module::Payments])
            ->and($shop->limit(Limit::Shops))->toBe(1)
            ->and($shop->limit(Limit::Devices))->toBe(3)
            ->and($shop->limit(Limit::Staff))->toBe(10)
            ->and((string) $shop->price())->toBe('USD 10.00');

        // ADR 0035: expenses and profit come with Shop and Business only.
        expect(plan('business')->modules())->toContain(Module::Insights)
            ->and(plan('free')->modules())->not->toContain(Module::Insights)
            ->and(plan('stock_only')->modules())->toBe([Module::Core, Module::Inventory])
            ->and((string) plan('free')->price())->toBe('USD 0.00')
            ->and(plan('business')->limit(Limit::Shops))->toBe(3);
    });

    it('seeds every module, with prices on the add-ons only', function () {
        $modules = ModuleDefinition::query()->get()->keyBy('key');

        expect($modules->keys()->sort()->values()->all())->toBe(['core', 'fiscal', 'insights', 'inventory', 'messaging', 'payments', 'selling'])
            ->and((string) $modules['fiscal']->price())->toBe('USD 10.00')
            ->and($modules['fiscal']->price_unit)->toBe('device')
            ->and((string) $modules['messaging']->price())->toBe('USD 0.00')
            ->and($modules['selling']->price())->toBeNull();
    });

    it('reads plans and modules without a business, because they belong to none', function () {
        app(TenantContext::class)->forget();

        expect(Plan::query()->count())->toBe(4)
            ->and(ModuleDefinition::query()->count())->toBe(7);
    });

    it('always includes Core in a plan', function () {
        $plan = plan('stock_only');
        $plan->forceFill(['modules' => ['inventory']])->save();

        expect($plan->fresh()->modules())->toBe([Module::Core, Module::Inventory]);
    });
});

describe('licences (tenant, append-only)', function () {
    it('gives a new business a 30-day trial on the Shop plan with 7 days of grace', function () {
        $this->travelTo(new DateTimeImmutable('2026-12-01 10:00', new DateTimeZone('Africa/Harare')));

        $business = app(CreateBusiness::class)->handle(User::factory()->create(), new NewBusiness(
            name: 'Chipo Pharmacy', businessType: BusinessType::Pharmacy, storeName: 'Mutare', storeCode: 'MUT1',
        ));
        app(TenantContext::class)->forget();

        $licence = inBusiness($business, fn () => Licence::query()->sole());

        expect($licence)
            ->plan_id->toBe(plan('shop')->id)
            ->starts_on->toDateString()->toBe('2026-12-01')
            ->ends_on->toDateString()->toBe('2026-12-31')
            ->grace_days->toBe(7)
            ->is_trial->toBeTrue()
            ->suspended_at->toBeNull()
            ->version->toBe(1)
            ->add_ons->toBe([])
            ->plan_price_minor->toBe(1000)
            ->currency->toBe('USD');

        expect(app(Entitlements::class)->state($business->id)->status)->toBe(LicenceStatus::Trial);
    });

    it('never updates or deletes a licence row', function () {
        $business = createBusiness();

        inBusiness($business, function () {
            $licence = Licence::query()->sole();

            expect(fn () => $licence->forceFill(['grace_days' => 30])->save())->toThrow(LogicException::class)
                ->and(fn () => $licence->delete())->toThrow(LogicException::class)
                ->and(fn () => DB::transaction(fn () => DB::update('update business_licences set grace_days = 30')))->toThrow(QueryException::class, 'append-only')
                ->and(fn () => DB::transaction(fn () => DB::delete('delete from business_licences')))->toThrow(QueryException::class, 'append-only');
        });
    });

    it('keeps every change as a new version and reads the latest one', function () {
        $business = createBusiness();

        setLicence($business, ['ends_on' => '2027-03-31', 'is_trial' => false]);
        setLicence($business, ['grace_days' => 14]);

        inBusiness($business, function () {
            expect(Licence::query()->orderBy('version')->pluck('version')->all())->toBe([1, 2, 3])
                ->and(Licence::current()?->grace_days)->toBe(14)
                ->and(Licence::current()?->ends_on?->toDateString())->toBe('2027-03-31');
        });
    });

    it('hides another business\'s licence and refuses to write one for it', function () {
        $a = createBusiness('Shop A', 'HRE1');
        $b = createBusiness('Shop B', 'BYO1');
        $bLicence = inBusiness($b, fn () => Licence::query()->sole());

        inBusiness($a);

        expect(Licence::query()->pluck('business_id')->all())->toBe([$a->id])
            ->and(Licence::query()->find($bLicence->id))->toBeNull()
            ->and(DB::select('select id from business_licences where business_id = ?', [$b->id]))->toBe([]);

        expect(fn () => DB::transaction(fn () => DB::insert(
            'insert into business_licences (id, business_id, version, plan_id, add_ons, starts_on, grace_days, is_trial, plan_price_minor, add_on_prices, currency, change_type, created_at)
             values (gen_random_uuid(), ?, 9, ?, \'[]\', current_date, 7, false, 0, \'{}\', \'USD\', \'renewed\', now())',
            [$b->id, plan('free')->id],
        )))->toThrow(QueryException::class, 'row-level security');

        app(TenantContext::class)->forget();
        expect(DB::select('select id from business_licences'))->toBe([]);
    });
});

describe('status from the dates', function () {
    beforeEach(function () {
        $this->business = createBusiness();
        setLicence($this->business, ['starts_on' => '2026-12-01', 'ends_on' => '2026-12-31', 'grace_days' => 7, 'is_trial' => false]);
    });

    it('works out the status, days left and grace days left on each day', function (string $today, LicenceStatus $status, int $daysLeft, ?int $graceLeft) {
        $this->travelTo(new DateTimeImmutable("{$today} 12:00", new DateTimeZone('Africa/Harare')));

        $state = app(Entitlements::class)->state($this->business->id);

        expect($state->status)->toBe($status)
            ->and($state->daysLeft)->toBe($daysLeft)
            ->and($state->graceDaysLeft)->toBe($graceLeft);
    })->with([
        'first day' => ['2026-12-01', LicenceStatus::Active, 30, null],
        'last day' => ['2026-12-31', LicenceStatus::Active, 0, null],
        'first day of grace' => ['2027-01-01', LicenceStatus::Grace, -1, 6],
        'last day of grace' => ['2027-01-07', LicenceStatus::Grace, -7, 0],
        'after grace' => ['2027-01-08', LicenceStatus::Suspended, -8, null],
    ]);

    it('uses Harare time, not the server\'s, to decide the day', function () {
        // 22:30 UTC on 31 December is already 1 January in Harare.
        $this->travelTo(new DateTimeImmutable('2026-12-31 22:30', new DateTimeZone('UTC')));

        expect(app(Entitlements::class)->state($this->business->id)->status)->toBe(LicenceStatus::Grace);
    });

    it('knows when a suspension started, for sales made after it', function () {
        $this->travelTo(new DateTimeImmutable('2027-01-20 09:00', new DateTimeZone('Africa/Harare')));

        $since = app(Entitlements::class)->state($this->business->id)->suspendedSince;

        expect($since?->toIso8601String())->toBe('2027-01-08T00:00:00+02:00');
    });

    it('suspends at once when the operator suspends, whatever the dates', function () {
        $this->travelTo(new DateTimeImmutable('2026-12-10 09:00', new DateTimeZone('Africa/Harare')));
        setLicence($this->business, ['suspended_at' => now()]);

        $state = app(Entitlements::class)->state($this->business->id);

        expect($state->status)->toBe(LicenceStatus::Suspended)
            ->and($state->suspendedSince?->toIso8601String())->toBe('2026-12-10T09:00:00+02:00');
    });

    it('never ends a licence without an end date', function () {
        setLicence($this->business, ['ends_on' => null]);
        $this->travelTo(new DateTimeImmutable('2035-01-01 09:00', new DateTimeZone('Africa/Harare')));

        $state = app(Entitlements::class)->state($this->business->id);

        expect($state->status)->toBe(LicenceStatus::Active)
            ->and($state->daysLeft)->toBeNull();
    });
});

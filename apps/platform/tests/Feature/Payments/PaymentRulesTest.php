<?php

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Payments\Actions\ScheduleImttRate;
use App\Domain\Payments\Models\PaymentMethod;
use App\Domain\Payments\Models\PaymentMethodPrice;
use App\Domain\Payments\PaymentRules;
use App\Domain\Tenancy\Models\BusinessCurrency;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
| CUR-09, PAY-12, ADR 0019: rules per payment method, dated like exchange
| rates. A method price (surcharge or discount) is set per sale currency; a
| fee rule (what the BUSINESS pays: the provider's percentage and fixed
| amount, and IMTT when the business bears it) per tender currency, for
| electronic methods only. A rule starts now or at a later Harare time and
| is never edited: the newest in force wins, and of two for the same time
| the one saved last. The till shows the method price before tender; the
| fee is worked out and stored on each electronic tender (Stage 5).
*/

beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-12-07 09:00', new DateTimeZone('Africa/Harare')));
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->business = createBusiness('Mbare Hardware', 'MBR1', $this->owner);
    $this->actingAs($this->owner);
});

function payMethod(string $key): PaymentMethod
{
    return inBusiness(test()->business, fn () => PaymentMethod::query()->where('key', $key)->sole());
}

function setMethodPrice(string $key, array $input): TestResponse
{
    return test()->post(route('business.payment-methods.prices.store', payMethod($key)), [
        'type' => 'surcharge',
        'percent' => '',
        'fixed' => '',
        'effective_at' => null,
        ...$input,
    ]);
}

function setFeeRule(string $key, array $input): TestResponse
{
    return test()->post(route('business.payment-methods.fees.store', payMethod($key)), [
        'percent' => '',
        'fixed' => '',
        'business_bears_imtt' => false,
        'effective_at' => null,
        ...$input,
    ]);
}

function paymentRules(): PaymentRules
{
    return app(PaymentRules::class);
}

function harareTime(string $at): CarbonImmutable
{
    return CarbonImmutable::parse($at, 'Africa/Harare');
}

describe('method prices (CUR-09)', function () {
    it('sets a surcharge for one sale currency, in force at once, and audits it', function () {
        setMethodPrice('ecocash', ['currency' => 'USD', 'percent' => '3'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('business.payment-methods.show', payMethod('ecocash')));

        // Spec A.2: a USD 2.00 item paid by EcoCash costs USD 2.06.
        expect((string) inBusiness($this->business, fn () => paymentRules()->adjustmentFor(payMethod('ecocash'), Money::of('2.00', 'USD'))))->toBe('USD 0.06')
            ->and((string) inBusiness($this->business, fn () => paymentRules()->adjustmentFor(payMethod('ecocash'), Money::of('100.00', 'ZWG'))))->toBe('ZWG 0.00')
            ->and(inBusiness($this->business, fn () => AuditLogEntry::query()->where('action', 'payment_method_price.set')->sole()->after))->toEqual([
                'method' => 'ecocash',
                'currency' => 'USD',
                'type' => 'surcharge',
                'percent' => '3',
                'fixed' => '0.00',
                'effective_at' => '2026-12-07T07:00:00+00:00',
                'scheduled' => false,
            ]);
    });

    it('gives a cash discount with a fixed amount, never more than the portion', function () {
        setMethodPrice('cash', ['currency' => 'USD', 'type' => 'discount', 'percent' => '2', 'fixed' => '0.10'])->assertSessionHasNoErrors();

        expect((string) inBusiness($this->business, fn () => paymentRules()->adjustmentFor(payMethod('cash'), Money::of('10.00', 'USD'))))->toBe('USD -0.30')
            ->and((string) inBusiness($this->business, fn () => paymentRules()->adjustmentFor(payMethod('cash'), Money::of('0.05', 'USD'))))->toBe('USD -0.05');
    });

    it('shows the price in force on the method page and the list', function () {
        setMethodPrice('ecocash', ['currency' => 'ZWG', 'percent' => '2.5', 'fixed' => '1']);

        $this->get(route('business.payment-methods.show', payMethod('ecocash')))
            ->assertInertia(fn (Assert $page) => $page
                ->where('prices', [[
                    'currency' => 'ZWG', 'type' => 'surcharge', 'percent' => '2.5', 'fixed' => '1.00', 'since' => '2026-12-07T07:00:00+00:00',
                ]])
                ->where('history.0', [
                    'rule' => 'price', 'currency' => 'ZWG', 'type' => 'surcharge', 'percent' => '2.5', 'fixed' => '1.00',
                    'business_bears_imtt' => null, 'effective_at' => '2026-12-07T07:00:00+00:00',
                    'saved_at' => '2026-12-07T07:00:00+00:00', 'by' => $this->owner->name,
                ]));

        $this->get(route('business.payment-methods.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('methods.3.prices', [['currency' => 'ZWG', 'type' => 'surcharge', 'percent' => '2.5', 'fixed' => '1.00']]));
    });

    it('takes only a currency the business sells in', function (string $currency) {
        setMethodPrice('ecocash', ['currency' => $currency, 'percent' => '3'])->assertSessionHasErrors('currency');
    })->with(['ZAR', 'EUR', '']);

    it('refuses a percentage outside 0 to 100 or a fixed amount the currency cannot hold', function (array $input, string $field) {
        setMethodPrice('ecocash', ['currency' => 'USD', ...$input])->assertSessionHasErrors($field);

        expect(inBusiness($this->business, fn () => PaymentMethodPrice::query()->count()))->toBe(0);
    })->with([
        [['percent' => '101'], 'percent'],
        [['percent' => '-1'], 'percent'],
        [['percent' => '1.23456'], 'percent'],
        [['percent' => 3.5], 'percent'],
        [['fixed' => '0.001'], 'fixed'],
        [['fixed' => '-1'], 'fixed'],
        [['fixed' => 'abc'], 'fixed'],
        [['type' => 'tip'], 'type'],
    ]);

    it('clears a surcharge with a rule of nothing, keeping the old one', function () {
        setMethodPrice('ecocash', ['currency' => 'USD', 'percent' => '3']);
        $this->travel(1)->minutes();
        setMethodPrice('ecocash', ['currency' => 'USD'])->assertSessionHasNoErrors();

        expect((string) inBusiness($this->business, fn () => paymentRules()->adjustmentFor(payMethod('ecocash'), Money::of('2.00', 'USD'))))->toBe('USD 0.00')
            ->and(inBusiness($this->business, fn () => PaymentMethodPrice::query()->count()))->toBe(2);
    });

    it('schedules a price for a later Harare time, and the later save for the same time wins', function () {
        setMethodPrice('card', ['currency' => 'USD', 'percent' => '2']);
        setMethodPrice('card', ['currency' => 'USD', 'percent' => '4', 'effective_at' => '2026-12-08T08:00'])->assertSessionHasNoErrors();
        setMethodPrice('card', ['currency' => 'USD', 'percent' => '3', 'effective_at' => '2026-12-08T08:00'])->assertSessionHasNoErrors();

        $this->get(route('business.payment-methods.show', payMethod('card')))
            ->assertInertia(fn (Assert $page) => $page
                ->where('prices.0.percent', '2')
                ->where('scheduled', [[
                    'rule' => 'price', 'currency' => 'USD', 'type' => 'surcharge', 'percent' => '3', 'fixed' => '0.00',
                    'business_bears_imtt' => null, 'at' => '2026-12-08T06:00:00+00:00',
                ]]));

        $card = payMethod('card');

        expect((string) inBusiness($this->business, fn () => paymentRules()->adjustmentFor($card, Money::of('100.00', 'USD'), harareTime('2026-12-08 07:59'))))->toBe('USD 2.00')
            ->and((string) inBusiness($this->business, fn () => paymentRules()->adjustmentFor($card, Money::of('100.00', 'USD'), harareTime('2026-12-08 08:00'))))->toBe('USD 3.00');
    });

    it('refuses a start in the past or more than 90 days ahead', function (string $at) {
        setMethodPrice('card', ['currency' => 'USD', 'percent' => '2', 'effective_at' => $at])->assertSessionHasErrors('effective_at');
    })->with(['2026-12-07T08:59', '2027-03-08T09:01', 'tomorrow']);
});

describe('fee rules (PAY-12)', function () {
    it('stores a provider fee per tender currency and works it out on a tender (spec A.2)', function () {
        setFeeRule('ecocash', ['currency' => 'USD', 'percent' => '2'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('business.payment-methods.show', payMethod('ecocash')));

        $fees = inBusiness($this->business, fn () => paymentRules()->feesFor(payMethod('ecocash'), Money::of('50.00', 'USD')));

        expect((string) $fees->provider)->toBe('USD 1.00')
            ->and((string) $fees->imtt)->toBe('USD 0.00')
            ->and((string) $fees->total)->toBe('USD 1.00')
            ->and(inBusiness($this->business, fn () => AuditLogEntry::query()->where('action', 'payment_fee.set')->sole()->after))->toEqual([
                'method' => 'ecocash',
                'currency' => 'USD',
                'percent' => '2',
                'fixed' => '0.00',
                'business_bears_imtt' => false,
                'effective_at' => '2026-12-07T07:00:00+00:00',
                'scheduled' => false,
            ]);
    });

    it('adds IMTT at the national rate when the business bears it, each part rounded on its own', function () {
        setFeeRule('ecocash', ['currency' => 'ZWG', 'percent' => '0.5', 'fixed' => '0.10', 'business_bears_imtt' => true])->assertSessionHasNoErrors();

        $fees = inBusiness($this->business, fn () => paymentRules()->feesFor(payMethod('ecocash'), Money::of('333.33', 'ZWG')));

        expect((string) $fees->imtt)->toBe('ZWG 5.00')
            ->and((string) $fees->provider)->toBe('ZWG 1.77')
            ->and((string) $fees->total)->toBe('ZWG 6.77');

        $this->get(route('business.payment-methods.show', payMethod('ecocash')))
            ->assertInertia(fn (Assert $page) => $page
                ->where('fees', [[
                    'currency' => 'ZWG', 'percent' => '0.5', 'fixed' => '0.10', 'business_bears_imtt' => true, 'since' => '2026-12-07T07:00:00+00:00',
                ]]));
    });

    it('charges no fee without a rule, and none on a currency the rule is not for', function () {
        setFeeRule('card', ['currency' => 'USD', 'percent' => '1']);

        expect((string) inBusiness($this->business, fn () => paymentRules()->feesFor(payMethod('card'), Money::of('100.00', 'ZWG'))->total))->toBe('ZWG 0.00')
            ->and((string) inBusiness($this->business, fn () => paymentRules()->feesFor(payMethod('bank_transfer'), Money::of('100.00', 'USD'))->total))->toBe('USD 0.00');
    });

    it('is only for electronic methods: cash, account and store credit carry no fee', function (string $key) {
        setFeeRule($key, ['currency' => 'USD', 'percent' => '1'])->assertSessionHasErrors('method');

        expect((string) inBusiness($this->business, fn () => paymentRules()->feesFor(payMethod($key), Money::of('10.00', 'USD'))->total))->toBe('USD 0.00');
    })->with(['cash', 'account', 'store_credit']);

    it('takes only a currency the method takes', function () {
        setFeeRule('ecocash', ['currency' => 'ZAR', 'percent' => '1'])->assertSessionHasErrors('currency');
    });

    it('stops using a rule once the method no longer takes the currency', function () {
        setFeeRule('ecocash', ['currency' => 'ZWG', 'percent' => '1']);
        $this->put(route('business.payment-methods.update', payMethod('ecocash')), ['enabled' => true, 'currencies' => ['USD'], 'needs_reference' => true]);

        $this->get(route('business.payment-methods.show', payMethod('ecocash')))
            ->assertInertia(fn (Assert $page) => $page->where('fees', []));
    });

    it('uses the IMTT rate in force on the tender\'s Harare day', function () {
        setFeeRule('ecocash', ['currency' => 'USD', 'business_bears_imtt' => true]);
        $operator = operator();
        $operator->save();
        app(ScheduleImttRate::class)->handle($operator, 'USD', BigDecimal::of('1'), harareTime('2026-12-09'));

        $ecocash = payMethod('ecocash');

        expect((string) inBusiness($this->business, fn () => paymentRules()->feesFor($ecocash, Money::of('50.00', 'USD'), harareTime('2026-12-08 23:59'))->imtt))->toBe('USD 1.00')
            ->and((string) inBusiness($this->business, fn () => paymentRules()->feesFor($ecocash, Money::of('50.00', 'USD'), harareTime('2026-12-09 00:00'))->imtt))->toBe('USD 0.50');
    });
});

it('counts the payment step as done once any payment setting is saved (ONB-09)', function () {
    $checklist = fn () => $this->get(route('dashboard'))->assertOk();

    $checklist()->assertInertia(fn (Assert $page) => $page->where('checklist.payments', false));

    setMethodPrice('cash', ['currency' => 'USD', 'type' => 'discount', 'percent' => '2']);

    $checklist()->assertInertia(fn (Assert $page) => $page->where('checklist.payments', true));
});

it('leaves the payment step out for a business that does not sell', function () {
    setLicence($this->business, ['plan_id' => plan('stock_only')->id]);

    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('checklist.payments', null));
});

it('ignores a business\'s unused currencies', function () {
    inBusiness($this->business, fn () => BusinessCurrency::query()->where('currency', 'ZWG')->update(['archived_at' => now()]));

    $this->get(route('business.payment-methods.show', payMethod('ecocash')))
        ->assertInertia(fn (Assert $page) => $page
            ->where('currencies', ['USD', 'ZAR'])
            ->where('saleCurrencies', ['USD']));
});

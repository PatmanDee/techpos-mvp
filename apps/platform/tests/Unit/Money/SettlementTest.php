<?php

use App\Domain\Money\Cart\CartCalculator;
use App\Domain\Money\Cart\CartLine;
use App\Domain\Money\Cart\TaxCategory;
use App\Domain\Money\ExchangeRates;
use App\Domain\Money\MoneyRuleViolation;
use App\Domain\Money\Payments\FeeRule;
use App\Domain\Money\Payments\MethodPrice;
use App\Domain\Money\Payments\MethodPriceRule;
use App\Domain\Money\RoundingDirection;
use App\Domain\Money\Settlement\CashDenominations;
use App\Domain\Money\Settlement\CompletedSettlement;
use App\Domain\Money\Settlement\PayoutKind;
use App\Domain\Money\Settlement\Settlement;
use App\Domain\Money\Settlement\TenderKind;

/*
| CUR-06 to CUR-08, POS-08, PAY-07/08/10/12, WAL-02, ADR 0002.
| Shop rates (examples set by the shop): 1 USD = 40 ZWG, 1 USD = 20 ZAR.
| Smallest cash denominations: USD 1.00 (no coins), ZWG 1.00, ZAR 1.00.
*/

function shopRates(): ExchangeRates
{
    return ExchangeRates::of('USD', ['ZWG' => '40', 'ZAR' => '20']);
}

function settlement(string $due, string $currency = 'USD', ?CashDenominations $cash = null, RoundingDirection $change = RoundingDirection::Up, ?ExchangeRates $rates = null): Settlement
{
    return new Settlement(
        money($due, $currency),
        $rates ?? shopRates(),
        $cash ?? CashDenominations::of(['USD' => '1.00', 'ZWG' => '1.00', 'ZAR' => '1.00']),
        $change,
    );
}

function expectDrawer(CompletedSettlement $done, array $expected): void
{
    expect(array_map(fn ($m) => (string) $m, $done->drawerEffects()))->toBe($expected);
}

function expectBalanced(CompletedSettlement $done): void
{
    expect($done->isBalanced())->toBeTrue();
}

it('(a) gives USD 0.50 change as ZWG 20.00 and balances to zero', function () {
    $sale = settlement('9.50');
    $sale->pay(TenderKind::Cash, 'cash', money('10.00', 'USD'));

    expectMoney($sale->changeDue(), '0.50', 'USD');
    expectMoney($sale->suggestChange('ZWG'), '20.00', 'ZWG');

    $sale->giveChange(PayoutKind::Cash, money('20.00', 'ZWG'));
    $done = $sale->complete();

    expectMoney($done->rounding, '0.00', 'USD');
    expectDrawer($done, ['USD' => 'USD 10.00', 'ZWG' => 'ZWG -20.00']);
    expectBalanced($done);
});

it('(b) gives the same USD 0.50 change as R10.00', function () {
    $sale = settlement('9.50');
    $sale->pay(TenderKind::Cash, 'cash', money('10.00', 'USD'));

    expectMoney($sale->suggestChange('ZAR'), '10.00', 'ZAR');

    $sale->giveChange(PayoutKind::Cash, money('10.00', 'ZAR'));
    $done = $sale->complete();

    expectMoney($done->rounding, '0.00', 'USD');
    expectDrawer($done, ['USD' => 'USD 10.00', 'ZAR' => 'ZAR -10.00']);
    expectBalanced($done);
});

it('(c) balances USD 12.00 paid as USD 10 cash + R40 cash exactly', function () {
    $sale = settlement('12.00');
    $sale->pay(TenderKind::Cash, 'cash', money('10.00', 'USD'));

    expectMoney($sale->remaining(), '2.00', 'USD');

    $tender = $sale->pay(TenderKind::Cash, 'cash', money('40.00', 'ZAR'));

    expectMoney($tender->inSaleCurrency, '2.00', 'USD');
    expect((string) $tender->rate)->toBe('20');
    expectMoney($sale->remaining(), '0.00', 'USD');
    expectMoney($sale->changeDue(), '0.00', 'USD');

    $done = $sale->complete();

    expectMoney($done->rounding, '0.00', 'USD');
    expectDrawer($done, ['USD' => 'USD 10.00', 'ZAR' => 'ZAR 40.00']);
    expectBalanced($done);
});

it('(d) splits USD 0.50 change as ZWG 10 cash + USD 0.25 to the wallet', function () {
    $sale = settlement('12.00');
    $sale->pay(TenderKind::Cash, 'cash', money('10.00', 'USD'));
    $sale->pay(TenderKind::Cash, 'cash', money('50.00', 'ZAR'));

    expectMoney($sale->changeDue(), '0.50', 'USD');

    $sale->giveChange(PayoutKind::Cash, money('10.00', 'ZWG'));
    expectMoney($sale->changeOutstanding(), '0.25', 'USD');

    $sale->giveChange(PayoutKind::Wallet, money('0.25', 'USD'));
    expectMoney($sale->changeOutstanding(), '0.00', 'USD');

    $done = $sale->complete();

    expectMoney($done->rounding, '0.00', 'USD');
    expectDrawer($done, ['USD' => 'USD 10.00', 'ZAR' => 'ZAR 50.00', 'ZWG' => 'ZWG -10.00']);
    expect(array_map(fn ($m) => (string) $m, $done->walletCredits()))->toBe(['USD 0.25']);
    expectBalanced($done);
});

it('(e) stores a rounding line when the denomination forces the change up, and keeps drawers right', function () {
    // Cart USD 9.70, paid USD 10, change USD 0.30 = ZWG 12.00; smallest ZWG cash is 5.00.
    $sale = settlement('9.70', cash: CashDenominations::of(['USD' => '1.00', 'ZWG' => '5.00']));
    $sale->pay(TenderKind::Cash, 'cash', money('10.00', 'USD'));

    // Rounded up in the customer's favour: ZWG 15.00 (= USD 0.375 -> 0.38)
    expectMoney($sale->suggestChange('ZWG'), '15.00', 'ZWG');

    $sale->giveChange(PayoutKind::Cash, money('15.00', 'ZWG'));
    $done = $sale->complete();

    expectMoney($done->rounding, '-0.08', 'USD');
    expectDrawer($done, ['USD' => 'USD 10.00', 'ZWG' => 'ZWG -15.00']);
    expectBalanced($done);
});

it('(e) rounds change down when the business chooses, keeping the difference as a rounding line', function () {
    $sale = settlement('9.70', cash: CashDenominations::of(['USD' => '1.00', 'ZWG' => '5.00']), change: RoundingDirection::Down);
    $sale->pay(TenderKind::Cash, 'cash', money('10.00', 'USD'));

    expectMoney($sale->suggestChange('ZWG'), '10.00', 'ZWG');

    $sale->giveChange(PayoutKind::Cash, money('10.00', 'ZWG'));
    $done = $sale->complete();

    expectMoney($done->rounding, '0.05', 'USD');
    expectDrawer($done, ['USD' => 'USD 10.00', 'ZWG' => 'ZWG -10.00']);
    expectBalanced($done);
});

it('(e) cannot complete while change rounded in the customer\'s favour is still owed', function () {
    $sale = settlement('9.70', cash: CashDenominations::of(['USD' => '1.00', 'ZWG' => '5.00']));
    $sale->pay(TenderKind::Cash, 'cash', money('10.00', 'USD'));
    $sale->giveChange(PayoutKind::Cash, money('10.00', 'ZWG'));

    $sale->complete();
})->throws(MoneyRuleViolation::class);

it('(g) spec A.2: USD 10.00 paid USD 5 cash + ZWG 130 EcoCash at 26', function () {
    $sale = settlement('10.00', rates: ExchangeRates::of('USD', ['ZWG' => '26']));
    $sale->pay(TenderKind::Cash, 'cash', money('5.00', 'USD'));
    $sale->pay(TenderKind::Electronic, 'ecocash', money('130.00', 'ZWG'));

    $done = $sale->complete();

    expectMoney($done->rounding, '0.00', 'USD');
    expect(array_map(fn ($t) => [$t->method, (string) $t->amount, (string) $t->rate], $done->tenders))->toBe([
        ['cash', 'USD 5.00', '1'],
        ['ecocash', 'ZWG 130.00', '26'],
    ]);
    // Only cash affects the drawer; EcoCash ZWG goes to the ZWG mobile money total.
    expectDrawer($done, ['USD' => 'USD 5.00']);
    expectBalanced($done);
});

it('(h) spec A.2: a 3% EcoCash surcharge makes USD 2.00 into USD 2.06, stored as its own line', function () {
    $rule = MethodPriceRule::surcharge('3');
    $sale = settlement('2.00');

    $surcharge = MethodPrice::adjustmentFor($sale->remaining(), $rule);
    expectMoney($surcharge, '0.06', 'USD');

    $sale->pay(TenderKind::Electronic, 'ecocash', money('2.06', 'USD'), surcharge: $surcharge);
    $done = $sale->complete();

    expectMoney($done->total, '2.06', 'USD');
    expect($done->surcharges)->toHaveCount(1)
        ->and($done->surcharges[0]->method)->toBe('ecocash');
    expectMoney($done->surcharges[0]->amount, '0.06', 'USD');
    expectBalanced($done);

    // The receipt includes the surcharge as a tax-inclusive line at the standard rate.
    $receipt = CartCalculator::calculate('USD', [
        CartLine::of('item', money('2.00', 'USD'), '1', TaxCategory::of('standard', '15.5')),
        CartLine::of('surcharge', $surcharge, '1', TaxCategory::of('standard', '15.5'), priceIncludesTax: true),
    ], pricesIncludeTax: true);
    expectMoney($receipt->total, '2.06', 'USD');
});

it('(i) spec A.2: stores a 2% fee of USD 1.00 on a USD 50.00 EcoCash tender', function () {
    $sale = settlement('50.00');
    $tender = $sale->pay(TenderKind::Electronic, 'ecocash', money('50.00', 'USD'), fee: FeeRule::of('2'));

    expectMoney($tender->fee, '1.00', 'USD');
    expect($sale->complete()->tenders[0]->fee?->isEqualTo(money('1.00', 'USD')))->toBeTrue();
});

it('prices a sale in ZWG and accepts USD cash against it', function () {
    $sale = settlement('400.00', 'ZWG');
    $tender = $sale->pay(TenderKind::Cash, 'cash', money('10.00', 'USD'));

    expectMoney($tender->inSaleCurrency, '400.00', 'ZWG');
    expectBalanced($sale->complete());
});

it('completes a fully discounted sale with no tenders', function () {
    $done = settlement('0.00')->complete();

    expect($done->tenders)->toBe([]);
    expectBalanced($done);
});

it('enforces tender rules', function (Closure $steps) {
    $steps(settlement('10.00'));
})->with([
    'electronic tender above the balance' => fn (Settlement $s) => $s->pay(TenderKind::Electronic, 'ecocash', money('10.01', 'USD')),
    'wallet redemption above the balance' => fn (Settlement $s) => $s->pay(TenderKind::Wallet, 'wallet', money('11.00', 'USD')),
    'account sale above the balance' => fn (Settlement $s) => $s->pay(TenderKind::Account, 'credit-book', money('11.00', 'USD')),
    'tender after the sale is paid' => function (Settlement $s) {
        $s->pay(TenderKind::Cash, 'cash', money('10.00', 'USD'));
        $s->pay(TenderKind::Cash, 'cash', money('1.00', 'USD'));
    },
    'zero tender' => fn (Settlement $s) => $s->pay(TenderKind::Cash, 'cash', money('0.00', 'USD')),
    'currency not enabled' => fn (Settlement $s) => $s->pay(TenderKind::Cash, 'cash', money('10.00', 'BWP')),
    'surcharge in another currency' => fn (Settlement $s) => $s->pay(TenderKind::Electronic, 'ecocash', money('10.00', 'USD'), surcharge: money('1.00', 'ZWG')),
    'fee on a cash tender' => fn (Settlement $s) => $s->pay(TenderKind::Cash, 'cash', money('10.00', 'USD'), fee: FeeRule::of('2')),
    'complete before paid' => function (Settlement $s) {
        $s->pay(TenderKind::Cash, 'cash', money('5.00', 'USD'));
        $s->complete();
    },
])->throws(MoneyRuleViolation::class);

it('enforces change rules', function (Closure $steps) {
    $sale = settlement('9.50', cash: CashDenominations::of(['USD' => '1.00', 'ZWG' => '5.00']));
    $sale->pay(TenderKind::Cash, 'cash', money('10.00', 'USD'));

    $steps($sale);
})->with([
    'change in a currency with no cash configured' => fn (Settlement $s) => $s->giveChange(PayoutKind::Cash, money('10.00', 'ZAR')),
    'cash change not a multiple of the denomination' => fn (Settlement $s) => $s->giveChange(PayoutKind::Cash, money('12.00', 'ZWG')),
    'more change than owed' => fn (Settlement $s) => $s->giveChange(PayoutKind::Cash, money('25.00', 'ZWG')),
    'wallet credit above the change owed' => fn (Settlement $s) => $s->giveChange(PayoutKind::Wallet, money('0.51', 'USD')),
    'electronic change' => fn (Settlement $s) => $s->giveChange(PayoutKind::Electronic, money('0.50', 'USD'), 'ecocash'),
    'change after it is settled' => function (Settlement $s) {
        $s->giveChange(PayoutKind::Wallet, money('0.50', 'USD'));
        $s->giveChange(PayoutKind::Wallet, money('0.01', 'USD'));
    },
])->throws(MoneyRuleViolation::class);

it('gives no change before the sale is fully paid', function () {
    $sale = settlement('10.00');
    $sale->pay(TenderKind::Cash, 'cash', money('5.00', 'USD'));

    expectMoney($sale->changeDue(), '0.00', 'USD');
    $sale->giveChange(PayoutKind::Cash, money('1.00', 'USD'));
})->throws(MoneyRuleViolation::class);

it('adds two cash tenders in one currency to the drawer together', function () {
    $sale = settlement('9.00');
    $sale->pay(TenderKind::Cash, 'cash', money('5.00', 'USD'));
    $sale->pay(TenderKind::Cash, 'cash', money('4.00', 'USD'));

    expectDrawer($sale->complete(), ['USD' => 'USD 9.00']);
});

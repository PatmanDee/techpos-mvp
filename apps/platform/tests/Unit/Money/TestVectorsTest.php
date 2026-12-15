<?php

use App\Domain\Money\Allocation;
use App\Domain\Money\Cart\CartCalculator;
use App\Domain\Money\Cart\CartLine;
use App\Domain\Money\Cart\Discount;
use App\Domain\Money\Cart\TaxCategory;
use App\Domain\Money\CashUp;
use App\Domain\Money\CreditBook;
use App\Domain\Money\CustomerSpend;
use App\Domain\Money\Exchange;
use App\Domain\Money\ExchangeRates;
use App\Domain\Money\Margin;
use App\Domain\Money\MoneyRuleViolation;
use App\Domain\Money\Payments\FeeRule;
use App\Domain\Money\Payments\MethodPrice;
use App\Domain\Money\Payments\MethodPriceRule;
use App\Domain\Money\Payments\PaymentFee;
use App\Domain\Money\PriceAdjustment;
use App\Domain\Money\PriceStep;
use App\Domain\Money\Pricing;
use App\Domain\Money\PricingMode;
use App\Domain\Money\PurchaseCost;
use App\Domain\Money\QuickCash;
use App\Domain\Money\Refund\Refund;
use App\Domain\Money\Refund\RefundableLine;
use App\Domain\Money\Refund\RefundRefused;
use App\Domain\Money\RoundingDirection;
use App\Domain\Money\Settlement\CashDenominations;
use App\Domain\Money\Settlement\Payout;
use App\Domain\Money\Settlement\PayoutKind;
use App\Domain\Money\Settlement\Settlement;
use App\Domain\Money\Settlement\TenderKind;
use App\Domain\Money\SimpleProfit;
use App\Domain\Money\StockValue;
use App\Domain\Money\SubscriptionCharge;
use App\Domain\Money\Tax;
use App\Domain\Money\Wallet;
use App\Domain\Money\WeightedAverageCost;
use Brick\Money\Money;

/*
| Runs the shared JSON vectors in /test-vectors (ADR 0008). @pos/core runs
| the same files; both implementations must agree on every case.
*/

/**
 * @return array<string, array{0: array<string, mixed>}>
 */
function vectors(string $file): array
{
    $path = dirname(__DIR__, 5).'/test-vectors/'.$file;
    $cases = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

    $named = [];
    foreach ($cases as $case) {
        $named[$case['name']] = [$case];
    }

    return $named;
}

/**
 * @param  array{currency: string, minor: int}  $json
 */
function vectorMoney(array $json): Money
{
    expect($json['minor'])->toBeInt();

    return Money::ofMinor($json['minor'], $json['currency']);
}

function minor(Money $money): int
{
    return $money->getMinorAmount()->toInt();
}

it('converts currencies', function (array $case) {
    $rates = ExchangeRates::of($case['base'], $case['rates']);
    $result = $rates->convert(vectorMoney($case['amount']), $case['to']);

    expect((string) $result)->toBe((string) vectorMoney($case['expected']));
})->with(vectors('conversion.json'));

it('calculates tax', function (array $case) {
    $amount = vectorMoney($case['amount']);
    $tax = $case['mode'] === 'included' ? Tax::includedIn($amount, $case['rate']) : Tax::addedTo($amount, $case['rate']);

    expect((string) $tax)->toBe((string) vectorMoney($case['expected']));
})->with(vectors('tax.json'));

it('allocates by largest remainder', function (array $case) {
    $parts = Allocation::largestRemainder(vectorMoney($case['total']), $case['weights']);

    expect(array_map(minor(...), $parts))->toBe($case['expected']);
})->with(vectors('allocation.json'));

it('calculates cart totals', function (array $case) {
    $discount = fn (?array $d) => match (true) {
        $d === null => null,
        isset($d['percent']) => Discount::percent($d['percent']),
        default => Discount::fixed(Money::ofMinor($d['fixed'], $case['currency'])),
    };

    $lines = array_map(fn (array $l) => CartLine::of(
        $l['id'],
        Money::ofMinor($l['unit_price'], $case['currency']),
        $l['quantity'],
        TaxCategory::of($l['tax']['code'], $l['tax']['rate']),
        $discount($l['discount'] ?? null),
        $l['price_includes_tax'] ?? null,
        $l['adjustment'] ?? false,
    ), $case['lines']);

    $totals = CartCalculator::calculate(
        $case['currency'],
        $lines,
        $case['prices_include_tax'],
        $case['tax_enabled'],
        $discount($case['cart_discount'] ?? null),
    );

    $expected = $case['expected'];

    expect(minor($totals->total))->toBe($expected['total'])
        ->and(minor($totals->taxTotal))->toBe($expected['tax_total'])
        ->and(minor($totals->discountTotal))->toBe($expected['discount_total'])
        ->and(array_map(minor(...), $totals->taxByCategory))->toBe($expected['tax_by_category'])
        ->and(array_map(fn ($l) => ['id' => $l->id, 'tax' => minor($l->tax), 'total' => minor($l->total)], $totals->lines))
        ->toBe($expected['lines']);
})->with(vectors('cart.json'));

it('checks a discount against a role limit', function (array $case) {
    expect(Discount::withinLimit(vectorMoney($case['discount']), vectorMoney($case['base']), $case['max_percent']))
        ->toBe($case['expected']);
})->with(vectors('discount-limits.json'));

it('splits a method discount across VAT categories', function (array $case) {
    $totals = array_map(fn (array $l): array => [$l['code'], vectorMoney($l['total'])], $case['lines']);
    $lines = MethodPrice::discountLines(vectorMoney($case['discount']), $totals);

    expect(array_map(fn (array $l): array => ['code' => $l[0], 'amount' => (string) $l[1]], $lines))
        ->toBe(array_map(fn (array $l): array => ['code' => $l['code'], 'amount' => (string) vectorMoney($l['amount'])], $case['expected']));
})->with(vectors('method-discount-lines.json'));

it('settles tender and change', function (array $case) {
    $sale = new Settlement(
        vectorMoney($case['due']),
        ExchangeRates::of($case['base'], $case['rates']),
        CashDenominations::ofMinor($case['cash']),
        RoundingDirection::from($case['change_rounding']),
    );

    foreach ($case['steps'] as $step) {
        match (array_key_first($step)) {
            'pay' => $sale->pay(
                TenderKind::from($step['pay']['kind']),
                $step['pay']['method'],
                vectorMoney($step['pay']['amount']),
                isset($step['pay']['surcharge']) ? vectorMoney($step['pay']['surcharge']) : null,
            ),
            'suggest' => expect(minor($sale->suggestChange($step['suggest']['currency'])))->toBe($step['suggest']['expected']),
            'remaining_in' => expect(minor($sale->remainingIn($step['remaining_in']['currency'], isset($step['remaining_in']['surcharge']) ? vectorMoney($step['remaining_in']['surcharge']) : null)))->toBe($step['remaining_in']['expected']),
            'change' => $sale->giveChange(PayoutKind::from($step['change']['kind']), vectorMoney($step['change']['amount'])),
        };

        if (array_key_first($step) === 'pay') {
            $changeDue = minor($sale->changeDue());
        }
    }

    $done = $sale->complete();
    $expected = $case['expected'];

    expect($done->isBalanced())->toBeTrue()
        ->and(minor($done->total))->toBe($expected['total'])
        ->and($changeDue ?? 0)->toBe($expected['change_due'])
        ->and(minor($done->rounding))->toBe($expected['rounding'])
        ->and(array_map(minor(...), $done->drawerEffects()))->toBe($expected['drawer'])
        ->and(array_map(fn (Money $m) => ['currency' => $m->getCurrency()->getCurrencyCode(), 'minor' => minor($m)], $done->walletCredits()))
        ->toBe($expected['wallet']);
})->with(vectors('settlement.json'));

// ADR 0016: server only; @pos/core does not bill, so it does not read this file.
it('works out a monthly subscription charge', function (array $case) {
    $addOns = array_map(fn (array $addOn) => [vectorMoney($addOn['price']), $addOn['quantity']], $case['add_ons']);

    $charge = SubscriptionCharge::monthly(vectorMoney($case['per_shop']), $case['shops'], $addOns);

    expect((string) $charge)->toBe((string) vectorMoney($case['expected']));
})->with(vectors('subscription.json'));

// ADR 0017: server only; costs never reach the tills, so @pos/core does not read this file.
it('works out the profit and margin on one unit', function (array $case) {
    $margin = Margin::of(
        vectorMoney($case['price']),
        vectorMoney($case['cost']),
        $case['tax_rate'],
        $case['prices_include_tax'],
    );

    expect((string) $margin->net)->toBe((string) vectorMoney($case['expected_net']))
        ->and((string) $margin->profit)->toBe((string) vectorMoney($case['expected_profit']))
        ->and($margin->percent === null ? null : (string) $margin->percent)->toBe($case['expected_percent']);
})->with(vectors('margin.json'));

// CUR-04(b), CUR-05, ADR 0018: a price worked out from the base currency.
it('works out a price from the base currency', function (array $case) {
    $price = Pricing::derive(
        vectorMoney($case['base_price']),
        ExchangeRates::of($case['base'], $case['rates']),
        $case['currency'],
        $case['step'] === null ? null : vectorMoney($case['step']),
        RoundingDirection::from($case['direction']),
    );

    expect((string) $price)->toBe((string) vectorMoney($case['expected']));
})->with(vectors('derived-prices.json'));

// CUR-04, PRD-09, ADR 0018: which price a till uses for a level and currency.
it('looks up the price for a level and currency', function (array $case) {
    $prices = [];

    foreach ($case['prices'] as $level => $byCurrency) {
        foreach ($byCurrency as $currency => $amount) {
            $prices[$level][$currency] = vectorMoney($amount);
        }
    }

    $steps = [];

    foreach ($case['steps'] as $currency => $step) {
        $steps[$currency] = new PriceStep(vectorMoney($step['step']), RoundingDirection::from($step['direction']));
    }

    $found = Pricing::lookup(
        $prices,
        $case['level'],
        $case['currency'],
        'retail',
        PricingMode::from($case['mode']),
        ExchangeRates::of($case['base'], $case['rates']),
        $steps,
    );

    if ($case['expected'] === null) {
        expect($found)->toBeNull();

        return;
    }

    expect($found)->not->toBeNull()
        ->and((string) $found?->price)->toBe((string) vectorMoney($case['expected']['price']))
        ->and($found?->level)->toBe($case['expected']['level'])
        ->and($found?->derived)->toBe($case['expected']['derived']);
})->with(vectors('price-lookup.json'));

it('works out each payment fee on a tender, rounded on its own', function (array $case) {
    $rules = array_map(
        fn (array $rule) => FeeRule::of($rule['percent'], isset($rule['fixed']) ? vectorMoney($rule['fixed']) : null),
        $case['rules'],
    );
    $fees = PaymentFee::breakdown(vectorMoney($case['tender']), $rules);

    expect(array_map(fn (Money $part) => (string) $part, $fees->parts))
        ->toBe(array_map(fn (array $part) => (string) vectorMoney($part), $case['expected']))
        ->and((string) $fees->total)->toBe((string) vectorMoney($case['total']));
})->with(vectors('payment-fees.json'));

it('works out the price for a payment method', function (array $case) {
    $fixed = isset($case['rule']['fixed']) ? vectorMoney($case['rule']['fixed']) : null;
    $rule = $case['rule']['type'] === 'discount'
        ? MethodPriceRule::discount($case['rule']['percent'], $fixed)
        : MethodPriceRule::surcharge($case['rule']['percent'], $fixed);

    expect((string) MethodPrice::adjustmentFor(vectorMoney($case['portion']), $rule))
        ->toBe((string) vectorMoney($case['expected']));
})->with(vectors('method-prices.json'));

it('works out the portion a tender pays with its method price', function (array $case) {
    $fixed = isset($case['rule']['fixed']) ? vectorMoney($case['rule']['fixed']) : null;
    $rule = $case['rule']['type'] === 'discount'
        ? MethodPriceRule::discount($case['rule']['percent'], $fixed)
        : MethodPriceRule::surcharge($case['rule']['percent'], $fixed);

    $result = MethodPrice::portionPaidBy(vectorMoney($case['paid']), vectorMoney($case['remaining']), $rule);

    expect((string) $result->portion)->toBe((string) vectorMoney($case['expected']['portion']))
        ->and((string) $result->adjustment)->toBe((string) vectorMoney($case['expected']['adjustment']));
})->with(vectors('method-portions.json'));

it('suggests quick-cash amounts', function (array $case) {
    expect(array_map(fn (Money $m): string => (string) $m, QuickCash::suggestions(vectorMoney($case['amount']))))
        ->toBe(array_map(fn (array $m): string => (string) vectorMoney($m), $case['expected']));
})->with(vectors('quick-cash.json'));

/**
 * @param  array<string, array<string, array{currency: string, minor: int}>>  $json
 * @return array<string, array<string, Money>>
 */
function vectorPrices(array $json): array
{
    $prices = [];

    foreach ($json as $level => $byCurrency) {
        foreach ($byCurrency as $currency => $amount) {
            $prices[$level][$currency] = vectorMoney($amount);
        }
    }

    return $prices;
}

// PRD-03, ADR 0020: a pack's price for a level and currency.
it('looks up the price of a pack', function (array $case) {
    $steps = [];

    foreach ($case['steps'] as $currency => $step) {
        $steps[$currency] = new PriceStep(vectorMoney($step['step']), RoundingDirection::from($step['direction']));
    }

    $found = Pricing::lookupPack(
        vectorPrices($case['pack_prices']),
        vectorPrices($case['prices']),
        $case['factor'],
        $case['level'],
        $case['currency'],
        'retail',
        PricingMode::from($case['mode']),
        ExchangeRates::of($case['base'], $case['rates']),
        $steps,
    );

    if ($case['expected'] === null) {
        expect($found)->toBeNull();

        return;
    }

    expect($found)->not->toBeNull()
        ->and((string) $found?->price)->toBe((string) vectorMoney($case['expected']['price']))
        ->and($found?->level)->toBe($case['expected']['level'])
        ->and($found?->derived)->toBe($case['expected']['derived']);
})->with(vectors('pack-prices.json'));

// LOC-01, ADR 0021: a shop's own prices replace the business's price for the
// same level and currency, then the usual rule runs (singles and packs).
it('looks up the price in a shop with its own prices', function (array $case) {
    $steps = [];

    foreach ($case['steps'] as $currency => $step) {
        $steps[$currency] = new PriceStep(vectorMoney($step['step']), RoundingDirection::from($step['direction']));
    }

    $prices = Pricing::withShopPrices(vectorPrices($case['prices']), vectorPrices($case['shop_prices']));
    $mode = PricingMode::from($case['mode']);
    $rates = ExchangeRates::of($case['base'], $case['rates']);

    $found = isset($case['pack'])
        ? Pricing::lookupPack(
            Pricing::withShopPrices(vectorPrices($case['pack']['pack_prices']), vectorPrices($case['pack']['shop_pack_prices'])),
            $prices,
            $case['pack']['factor'],
            $case['level'],
            $case['currency'],
            'retail',
            $mode,
            $rates,
            $steps,
        )
        : Pricing::lookup($prices, $case['level'], $case['currency'], 'retail', $mode, $rates, $steps);

    if ($case['expected'] === null) {
        expect($found)->toBeNull();

        return;
    }

    expect($found)->not->toBeNull()
        ->and((string) $found?->price)->toBe((string) vectorMoney($case['expected']['price']))
        ->and($found?->level)->toBe($case['expected']['level'])
        ->and($found?->derived)->toBe($case['expected']['derived']);
})->with(vectors('shop-prices.json'));

// ADR 0025: the one price a till charges, singles and packs, with the shop's
// prices laid over the business's. @pos/core's tillPrice runs the same file.
it('works out the price a till charges', function (array $case) {
    $steps = [];

    foreach ($case['steps'] as $currency => $step) {
        $steps[$currency] = new PriceStep(vectorMoney($step['step']), RoundingDirection::from($step['direction']));
    }

    $found = Pricing::forTill(
        prices: vectorPrices($case['prices']),
        shopPrices: vectorPrices($case['shop_prices']),
        pack: $case['pack'] === null ? null : [
            'prices' => vectorPrices($case['pack']['prices']),
            'shop_prices' => vectorPrices($case['pack']['shop_prices']),
            'factor' => $case['pack']['factor'],
        ],
        level: $case['level'],
        currency: $case['currency'],
        retailLevel: 'retail',
        mode: PricingMode::from($case['mode']),
        rates: ExchangeRates::of($case['base'], $case['rates']),
        steps: $steps,
    );

    if ($case['expected'] === null) {
        expect($found)->toBeNull();

        return;
    }

    expect($found)->not->toBeNull()
        ->and((string) $found?->price)->toBe((string) vectorMoney($case['expected']['price']))
        ->and($found?->level)->toBe($case['expected']['level'])
        ->and($found?->derived)->toBe($case['expected']['derived']);
})->with(vectors('till-prices.json'));

// PRD-14, ADR 0021: a bulk price change by a percentage or an amount, rounded
// to the chosen step. Server only: tills never bulk edit.
it('changes a price by a percentage or an amount', function (array $case) {
    $adjustment = isset($case['percent'])
        ? PriceAdjustment::percent($case['percent'])
        : PriceAdjustment::amount(vectorMoney($case['amount']));
    $step = new PriceStep(vectorMoney($case['step']['step']), RoundingDirection::from($case['step']['direction']));

    $result = $adjustment->applyTo(vectorMoney($case['price']), $step);

    expect($result === null ? null : (string) $result)
        ->toBe($case['expected'] === null ? null : (string) vectorMoney($case['expected']));
})->with(vectors('price-adjustments.json'));

// RET-01, ADR 0026: what a refund of chosen quantities gives back per line.
it('works out a refund of chosen quantities', function (array $case) {
    $lines = array_map(fn (array $line): RefundableLine => RefundableLine::of(
        id: $line['id'],
        adjustment: in_array($line['kind'], ['surcharge', 'method_discount'], true),
        quantity: $line['quantity'],
        total: Money::ofMinor($line['total'], $case['currency']),
        tax: Money::ofMinor($line['tax'], $case['currency']),
    ), $case['lines']);

    if (isset($case['error'])) {
        expect(fn () => Refund::lines($case['currency'], $lines, $case['refunded'], $case['refund']))
            ->toThrow(function (RefundRefused $e) use ($case) {
                expect($e->problem->value)->toBe($case['error']);
            });

        return;
    }

    $result = Refund::lines($case['currency'], $lines, $case['refunded'], $case['refund']);

    expect(array_map(fn ($line): array => [
        'id' => $line->id,
        'quantity' => (string) $line->quantity,
        'total' => minor($line->total),
        'tax' => minor($line->tax),
    ], $result->lines))->toBe($case['expected']['lines'])
        ->and(minor($result->total))->toBe($case['expected']['total'])
        ->and(minor($result->tax))->toBe($case['expected']['tax']);
})->with(vectors('refunds.json'));

// RET-06, EMP-05: a refund against the role's limit, in the base currency.
it('checks a refund against a role limit', function (array $case) {
    $limit = $case['limit_minor'] === null ? null : Money::ofMinor($case['limit_minor'], $case['base']);

    expect(Refund::withinLimit(vectorMoney($case['refund']), $case['rate'], $limit))->toBe($case['expected']);
})->with(vectors('refund-limits.json'));

// RET-02, RET-03: paying a refund back at the sale's stored rates.
it('pays a refund back at the sale\'s stored rates', function (array $case) {
    $payout = new Payout(
        vectorMoney($case['owed']),
        ExchangeRates::of($case['base'], $case['stored'])->withFallback(ExchangeRates::of($case['base'], $case['today'])),
        CashDenominations::ofMinor($case['cash']),
        RoundingDirection::from($case['rounding']),
    );
    $parts = [];

    foreach ($case['steps'] as $step) {
        if (isset($step['suggest'])) {
            expect(minor($payout->suggest($step['suggest']['currency'])))->toBe($step['suggest']['expected']);

            continue;
        }

        $part = $payout->give(PayoutKind::from($step['give']['kind']), vectorMoney($step['give']['amount']), $step['give']['method']);
        $parts[] = [
            'currency' => $part->amount->getCurrency()->getCurrencyCode(),
            'rate' => (string) $part->rate->strippedOfTrailingZeros(),
            'in_sale_currency' => minor($part->inSaleCurrency),
        ];
    }

    $done = $payout->complete();

    expect($parts)->toBe($case['expected']['parts'])
        ->and(minor($done->rounding))->toBe($case['expected']['rounding'])
        ->and(array_map(minor(...), $done->drawerEffects()))->toBe($case['expected']['drawer']);
})->with(vectors('refund-payouts.json'));

// RET-04, ADR 0026 part 9: how an exchange splits between the credit on the
// new sale, what the customer still pays and what is paid back.
it('splits an exchange', function (array $case) {
    if ($case['refused'] ?? false) {
        expect(fn () => Exchange::split(vectorMoney($case['returned']), vectorMoney($case['new_total'])))
            ->toThrow(MoneyRuleViolation::class);

        return;
    }

    $split = Exchange::split(vectorMoney($case['returned']), vectorMoney($case['new_total']));

    expect(minor($split->credit))->toBe($case['expected']['credit'])
        ->and(minor($split->toPay))->toBe($case['expected']['to_pay'])
        ->and(minor($split->toPayBack))->toBe($case['expected']['to_pay_back']);
})->with(vectors('exchanges.json'));

// INV-07, ADR 0027: what stock is worth at its unit cost. Server only: costs
// never reach the tills.
it('values stock at its unit cost', function (array $case) {
    $lines = array_map(fn (array $line): array => [$line['quantity'], vectorMoney($line['unit_cost'])], $case['lines'] ?? []);

    $value = match ($case['rule']) {
        'of' => StockValue::of($case['quantity'], vectorMoney($case['unit_cost'])),
        'total' => StockValue::total($lines, $case['currency']),
        'on_hand' => StockValue::onHand($lines, $case['currency']),
    };

    expect((string) $value)->toBe((string) vectorMoney($case['expected']));
})->with(vectors('stock-values.json'));

// CNT-06, ADR 0029: a stock count's differences at unit cost, split into
// gains, losses and the net (shrinkage when below zero), each the exact sum
// rounded once. Server only: costs never reach the tills.
it('totals a stock count\'s differences', function (array $case) {
    $lines = array_map(fn (array $line): array => [$line['quantity'], vectorMoney($line['unit_cost'])], $case['lines']);
    $totals = StockValue::variances($lines, $case['currency']);

    expect((string) $totals->gains)->toBe((string) vectorMoney($case['expected']['gains']))
        ->and((string) $totals->losses)->toBe((string) vectorMoney($case['expected']['losses']))
        ->and((string) $totals->net)->toBe((string) vectorMoney($case['expected']['net']));
})->with(vectors('stock-variances.json'));

// SUP-03, ADR 0028: a goods-received line's total in its own currency, in
// the base currency, and per base unit. Server only: costs never reach the
// tills.
it('works out what a received line cost', function (array $case) {
    $rates = ExchangeRates::of($case['base'], $case['rates']);
    $total = PurchaseCost::lineTotal($case['quantity'], vectorMoney($case['unit_cost']));
    $inBase = PurchaseCost::inBase($total, $rates);

    expect((string) $total)->toBe((string) vectorMoney($case['expected']['total']))
        ->and((string) $inBase)->toBe((string) vectorMoney($case['expected']['total_in_base']))
        ->and((string) PurchaseCost::perUnit($inBase, $case['units']))->toBe((string) vectorMoney($case['expected']['unit_cost_in_base']));
})->with(vectors('purchase-costs.json'));

// SUP-04, INV-07, ADR 0028: the cost after a receipt or its reversal.
// Server only.
it('works out the weighted average cost', function (array $case) {
    $current = $case['current_cost'] === null ? null : vectorMoney($case['current_cost']);

    $cost = match ($case['rule']) {
        'receipt' => WeightedAverageCost::afterReceipt($case['on_hand'], $current, $case['quantity'], vectorMoney($case['value'])),
        'reversal' => WeightedAverageCost::afterReversal($case['on_hand'], $current, $case['quantity'], vectorMoney($case['value'])),
    };

    expect($cost === null ? null : (string) $cost)->toBe($case['expected'] === null ? null : (string) vectorMoney($case['expected']));
})->with(vectors('weighted-average-cost.json'));

// CUS-03, ADR 0031: what a customer spent. Each sale (and each refund, below
// zero) converted to the base at its own stored rate, summed exactly and
// rounded once; and the net in each currency, by code. The till shows it too.
it('works out what a customer spent', function (array $case) {
    $amounts = array_map(fn (array $entry): array => [vectorMoney($entry['amount']), $entry['rate']], $case['amounts']);

    if ($case['expected_error'] ?? false) {
        expect(fn () => CustomerSpend::of($amounts, $case['base']))->toThrow(MoneyRuleViolation::class);

        return;
    }

    $spend = CustomerSpend::of($amounts, $case['base']);

    expect((string) $spend->inBase)->toBe((string) vectorMoney($case['expected']['in_base']))
        ->and(array_map(fn ($money): string => (string) $money, $spend->perCurrency))
        ->toBe(array_map(fn (array $money): string => (string) vectorMoney($money), $case['expected']['per_currency']));
})->with(vectors('customer-spend.json'));

// WAL-01 to WAL-03, ADR 0032: the store credit wallet. Each currency's
// balance is the sum of its entries, never converted; a till may spend its
// synced balance plus its own entries not yet uploaded, never below zero;
// a refund goes back to the wallet first, up to what the wallet paid.
it('works out store credit', function (array $case) {
    $money = fn (array $m): Money => vectorMoney($m);
    $run = fn () => match ($case['rule']) {
        'balances' => array_map(fn (Money $b): string => (string) $b, Wallet::balances(array_map($money, $case['entries']))),
        'spendable' => (string) Wallet::spendable($money($case['synced']), array_map($money, $case['pending'])),
        'refund_to_wallet' => (string) Wallet::refundToWallet($money($case['owed']), $money($case['wallet_paid']), $money($case['wallet_refunded'])),
    };

    if ($case['expected_error'] ?? false) {
        expect($run)->toThrow(MoneyRuleViolation::class);

        return;
    }

    $expected = $case['rule'] === 'balances'
        ? array_map(fn (array $m): string => (string) vectorMoney($m), $case['expected'])
        : (string) vectorMoney($case['expected']);

    expect($run())->toBe($expected);
})->with(vectors('wallet.json'));

// CRD-01 to CRD-03, CRD-06, ADR 0033: the credit book. One account currency
// per customer; the balance is the sum of its entries (owed above zero); a
// till may charge up to the limit less the synced balance and its own
// waiting entries; aging clears the oldest charges first; a refund goes back
// to the account first, up to what the account paid.
it('works out the credit book', function (array $case) {
    $money = fn (array $m): Money => vectorMoney($m);
    $run = fn () => match ($case['rule']) {
        'balance' => (string) CreditBook::balance($case['currency'], array_map($money, $case['entries'])),
        'available' => (string) CreditBook::available($money($case['limit']), $money($case['synced']), array_map($money, $case['pending'])),
        'exceeds' => CreditBook::exceeds($money($case['balance']), $money($case['limit'])),
        'aging' => array_map(fn (Money $m): string => (string) $m, CreditBook::aging($case['currency'], array_map(
            fn (array $e): array => ['amount' => $money($e['amount']), 'age_days' => $e['age_days'], 'overdue' => $e['overdue']],
            $case['entries'],
        ))),
        'refund_to_account' => (string) CreditBook::refundToAccount($money($case['owed']), $money($case['account_paid']), $money($case['account_refunded'])),
    };

    if ($case['expected_error'] ?? false) {
        expect($run)->toThrow(MoneyRuleViolation::class);

        return;
    }

    $expected = match ($case['rule']) {
        'exceeds' => $case['expected'],
        'aging' => array_map(fn (array $m): string => (string) vectorMoney($m), $case['expected']),
        default => (string) vectorMoney($case['expected']),
    };

    expect($run())->toBe($expected);
})->with(vectors('credit-book.json'));

// SHF-01, SHF-02, SHF-04 to SHF-07, SHF-09, ADR 0034: cash-up. Notes times
// their number per currency; the float plus the drawer's movements; counted
// less expected; a difference strictly beyond the threshold needs approval;
// other methods totalled per method and currency. Never converted.
it('works out a cash-up', function (array $case) {
    $money = fn (array $m): Money => vectorMoney($m);
    $list = fn (array $all): array => array_map(fn (Money $m): string => (string) $m, $all);
    $run = fn () => match ($case['rule']) {
        'counted' => $list(CashUp::counted(array_map(fn (array $l): array => [$money($l['denomination']), $l['quantity']], $case['lines']))),
        'expected' => $list(CashUp::expected(array_map($money, $case['float']), array_map($money, $case['movements']))),
        'variance' => $list(CashUp::variance(array_map($money, $case['counted']), array_map($money, $case['expected_cash']))),
        'over_threshold' => CashUp::overThreshold($money($case['variance']), $money($case['threshold'])),
        'by_method' => array_map(fn (array $t): array => [$t[0], (string) $t[1]], CashUp::byMethod(array_map(fn (array $t): array => [$t['method'], $money($t['amount'])], $case['tenders']))),
    };

    if ($case['expected_error'] ?? false) {
        expect($run)->toThrow(MoneyRuleViolation::class);

        return;
    }

    $expected = match ($case['rule']) {
        'over_threshold' => $case['expected'],
        'by_method' => array_map(fn (array $t): array => [$t['method'], (string) vectorMoney($t['amount'])], $case['expected']),
        default => array_map(fn (array $m): string => (string) vectorMoney($m), $case['expected']),
    };

    expect($run())->toBe($expected);
})->with(vectors('cash-up.json'));

// EXP-03, ADR 0035: simple profit. PHP only, because costs never reach a
// till. Parts a case leaves out are empty.
it('works out simple profit', function (array $case) {
    $rated = fn (string $part): array => array_map(fn (array $row): array => [vectorMoney($row['amount']), $row['rate']], $case[$part] ?? []);
    $stock = fn (string $part): array => array_map(fn (array $row): array => [$row['quantity'], Money::ofMinor($row['cost'], $case['base'])], $case[$part] ?? []);
    $run = fn (): SimpleProfit => SimpleProfit::of(
        base: $case['base'],
        sales: $rated('sales'),
        refunds: $rated('refunds'),
        uncostedSales: $rated('uncosted_sales'),
        uncostedRefunds: $rated('uncosted_refunds'),
        goods: $stock('goods'),
        fees: $rated('fees'),
        expenses: $rated('expenses'),
        losses: $stock('losses'),
    );

    if ($case['expected_error'] ?? false) {
        expect($run)->toThrow(MoneyRuleViolation::class);

        return;
    }

    $profit = $run();

    expect([
        'sales' => $profit->sales->getMinorAmount()->toInt(),
        'refunds' => $profit->refunds->getMinorAmount()->toInt(),
        'left_out' => $profit->leftOut->getMinorAmount()->toInt(),
        'cost_of_goods' => $profit->costOfGoods->getMinorAmount()->toInt(),
        'fees' => $profit->fees->getMinorAmount()->toInt(),
        'expenses' => $profit->expenses->getMinorAmount()->toInt(),
        'stock_losses' => $profit->stockLosses->getMinorAmount()->toInt(),
        'profit' => $profit->profit->getMinorAmount()->toInt(),
        'covered_percent' => $profit->coveredPercent,
    ])->toBe($case['expected']);
})->with(vectors('simple-profit.json'));

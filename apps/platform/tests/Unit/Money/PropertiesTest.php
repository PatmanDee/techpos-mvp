<?php

use App\Domain\Money\Allocation;
use App\Domain\Money\Cart\CartCalculator;
use App\Domain\Money\Cart\CartLine;
use App\Domain\Money\Cart\Discount;
use App\Domain\Money\Cart\TaxCategory;
use App\Domain\Money\ExchangeRates;
use App\Domain\Money\MoneyRuleViolation;
use App\Domain\Money\Rounding;
use App\Domain\Money\RoundingDirection;
use App\Domain\Money\Settlement\CashDenominations;
use App\Domain\Money\Settlement\PayoutKind;
use App\Domain\Money\Settlement\Settlement;
use App\Domain\Money\Settlement\TenderKind;
use Brick\Math\BigRational;
use Brick\Money\Money;

/*
| Property-based tests (ADR 0008): thousands of random carts, tenders and
| change splits must always reconcile. Seeded, so a failure names the
| exact iteration and can be replayed. Raise MONEY_PROPERTY_RUNS for a
| longer soak, e.g. MONEY_PROPERTY_RUNS=50000.
*/

const PROPERTY_SEED = 20261126;

function runs(int $default): int
{
    $env = getenv('MONEY_PROPERTY_RUNS');

    return is_string($env) && ctype_digit($env) ? (int) $env : $default;
}

function randomDecimal(int $maxWhole, int $decimals): string
{
    $whole = mt_rand(0, $maxWhole);

    return $decimals === 0 ? (string) $whole : $whole.'.'.str_pad((string) mt_rand(0, 10 ** $decimals - 1), $decimals, '0', STR_PAD_LEFT);
}

function randomRate(): string
{
    return mt_rand(1, 80).'.'.str_pad((string) mt_rand(0, 999999), 6, '0', STR_PAD_LEFT);
}

it('allocations always add up and stay within one minor unit of the exact share', function () {
    mt_srand(PROPERTY_SEED);

    for ($run = 0; $run < runs(2000); $run++) {
        $total = Money::ofMinor(mt_rand(-100000, 100000), 'USD');
        $weights = array_map(fn () => mt_rand(0, 3) === 0 ? 0 : mt_rand(1, 50000), range(1, mt_rand(1, 12)));

        $parts = Allocation::largestRemainder($total, $weights);
        $sumWeights = array_sum($weights);

        $sum = array_sum(array_map(fn (Money $m) => $m->getMinorAmount()->toInt(), $parts));
        expect($sum)->toBe($total->getMinorAmount()->toInt(), "run {$run}");

        foreach ($parts as $i => $part) {
            $exact = $sumWeights === 0
                ? BigRational::of($total->getMinorAmount()->toInt())->dividedBy(count($weights))
                : BigRational::of($total->getMinorAmount()->toInt())->multipliedBy($weights[$i])->dividedBy($sumWeights);
            $diff = BigRational::of($part->getMinorAmount()->toInt())->minus($exact)->abs();

            expect($diff->isLessThan(1))->toBeTrue("run {$run}, part {$i}");
        }
    }
});

it('cart totals always equal the sum of their lines, whatever the cart', function () {
    mt_srand(PROPERTY_SEED + 1);
    $categories = [TaxCategory::of('standard', '15.5'), TaxCategory::of('zero', '0'), TaxCategory::of('reduced', '7.25')];

    for ($run = 0; $run < runs(1500); $run++) {
        $currency = mt_rand(0, 1) ? 'USD' : 'ZWG';
        $inclusive = (bool) mt_rand(0, 1);
        $taxEnabled = mt_rand(0, 4) > 0;

        $lines = [];
        foreach (range(1, mt_rand(1, 8)) as $n) {
            $discount = match (mt_rand(0, 3)) {
                0 => Discount::percent(randomDecimal(100, 0)),
                1 => Discount::fixed(Money::of(randomDecimal(50, 2), $currency)),
                default => null,
            };

            $lines[] = CartLine::of(
                "l{$n}",
                Money::of(randomDecimal(500, 2), $currency),
                mt_rand(0, 2) ? (string) mt_rand(1, 20) : bcadd(randomDecimal(19, 3), '0.001', 3),
                $categories[mt_rand(0, 2)],
                $discount,
                mt_rand(0, 9) === 0 ? true : null,
            );
        }

        $cartDiscount = match (mt_rand(0, 3)) {
            0 => Discount::percent(randomDecimal(50, 1)),
            1 => Discount::fixed(Money::of(randomDecimal(100, 2), $currency)),
            default => null,
        };

        $totals = CartCalculator::calculate($currency, $lines, $inclusive, $taxEnabled, $cartDiscount);
        $zero = Money::zero($currency);
        $sum = fn (callable $pick) => array_reduce($totals->lines, fn (Money $c, $l) => $c->plus($pick($l)), $zero);

        expect($sum(fn ($l) => $l->total)->isEqualTo($totals->total))->toBeTrue("run {$run}: total")
            ->and($sum(fn ($l) => $l->tax)->isEqualTo($totals->taxTotal))->toBeTrue("run {$run}: tax")
            ->and(array_reduce($totals->taxByCategory, fn (Money $c, Money $m) => $c->plus($m), $zero)->isEqualTo($totals->taxTotal))->toBeTrue("run {$run}: tax by category")
            ->and($totals->subtotal->minus($totals->discountTotal)->isEqualTo($sum(fn ($l) => $l->amount)))->toBeTrue("run {$run}: discounts")
            ->and($totals->total->isNegative())->toBeFalse("run {$run}: negative total");

        foreach ($totals->lines as $line) {
            expect($line->amount->isNegative() || $line->tax->isNegative())->toBeFalse("run {$run}: negative line {$line->id}");
        }
    }
});

it('every random sale balances: tenders - change = total + rounding', function () {
    mt_srand(PROPERTY_SEED + 2);
    $kinds = [TenderKind::Cash, TenderKind::Cash, TenderKind::Electronic, TenderKind::Wallet, TenderKind::Account];

    for ($run = 0; $run < runs(1500); $run++) {
        $rates = ExchangeRates::of('USD', ['ZWG' => randomRate(), 'ZAR' => randomRate()]);
        $cash = CashDenominations::of(['USD' => ['1.00', '0.05', '0.01'][mt_rand(0, 2)], 'ZWG' => ['5.00', '1.00', '0.10'][mt_rand(0, 2)], 'ZAR' => ['1.00', '0.50'][mt_rand(0, 1)]]);
        $direction = [RoundingDirection::Up, RoundingDirection::Down, RoundingDirection::Nearest][mt_rand(0, 2)];
        $saleCurrency = mt_rand(0, 2) ? 'USD' : 'ZWG';

        $sale = new Settlement(Money::of(randomDecimal(300, 2), $saleCurrency), $rates, $cash, $direction);

        // Pay: partial non-cash tenders, then cash in random currencies until paid.
        while ($sale->remaining()->isPositive()) {
            $kind = $kinds[mt_rand(0, 4)];
            $currency = ['USD', 'ZWG', 'ZAR'][mt_rand(0, 2)];
            $remainingThere = $rates->convert($sale->remaining(), $currency);

            if ($kind === TenderKind::Cash) {
                $amount = Rounding::toIncrement($rates->exactIn($sale->remaining(), $currency), $cash->smallestFor($currency) ?? Money::ofMinor(1, $currency), RoundingDirection::Up)
                    ->plus(Money::ofMinor(mt_rand(0, 3) * 100, $currency));
            } else {
                // A portion of what is left, rounded down so it never exceeds the balance.
                $amount = Rounding::toIncrement(
                    Rounding::exact($remainingThere)->multipliedBy(BigRational::of(mt_rand(1, 100).'/100')),
                    Money::ofMinor(1, $currency),
                    RoundingDirection::Down,
                );

                if ($rates->convert($amount, $saleCurrency)->isGreaterThan($sale->remaining())) {
                    $amount = $amount->minus(Money::ofMinor(1, $currency));
                }
            }

            if ($amount->isPositive()) {
                try {
                    $sale->pay($kind, $kind->value, $amount);
                } catch (MoneyRuleViolation) {
                    // A non-cash rounding edge refused by the rules: fine, try again.
                }
            }
        }

        // Change: sometimes part to the wallet, then cash in random currencies.
        if ($sale->changeDue()->isPositive() && mt_rand(0, 2) === 0) {
            $part = Rounding::toIncrement(Rounding::exact($sale->changeDue())->dividedBy(2), Money::ofMinor(1, $saleCurrency), RoundingDirection::Down);
            if ($part->isPositive()) {
                $sale->giveChange(PayoutKind::Wallet, $part);
            }
        }

        $guard = 0;
        while ($sale->changeOutstanding()->isPositive() && $guard++ < 6) {
            // Start with a random currency; if it cannot settle anything (its
            // smallest coin is too big), try the others, like the POS screen.
            $currencies = ['USD', 'ZWG', 'ZAR'];
            $first = mt_rand(0, 2);
            $order = [...array_slice($currencies, $first), ...array_slice($currencies, 0, $first)];

            $given = false;
            foreach ($order as $currency) {
                $suggested = $sale->suggestChange($currency);

                if ($suggested->isPositive()) {
                    $sale->giveChange(PayoutKind::Cash, $suggested);
                    $given = true;
                    break;
                }
            }

            if (! $given) {
                break; // a remainder smaller than every coin: the shop may keep it
            }
        }

        if ($sale->changeOutstanding()->isPositive() && $direction === RoundingDirection::Up) {
            $sale->giveChange(PayoutKind::Wallet, $sale->changeOutstanding());
        }

        $done = $sale->complete();

        expect($done->isBalanced())->toBeTrue("run {$run}: unbalanced");

        if ($direction === RoundingDirection::Up) {
            expect($done->rounding->isPositive())->toBeFalse("run {$run}: customer short-changed under Up rounding");
        }

        // Drawer effects equal cash tendered minus cash change, per currency.
        $expected = [];
        foreach ($done->tenders as $t) {
            if ($t->kind === TenderKind::Cash) {
                $c = $t->amount->getCurrency()->getCurrencyCode();
                $expected[$c] = ($expected[$c] ?? 0) + $t->amount->getMinorAmount()->toInt();
            }
        }
        foreach ($done->change as $p) {
            if ($p->kind === PayoutKind::Cash) {
                $c = $p->amount->getCurrency()->getCurrencyCode();
                $expected[$c] = ($expected[$c] ?? 0) - $p->amount->getMinorAmount()->toInt();
            }
        }

        expect(array_map(fn (Money $m) => $m->getMinorAmount()->toInt(), $done->drawerEffects()))->toBe($expected, "run {$run}: drawer");
    }
});

it('a sale converted to another currency and back is within one minor unit per conversion', function () {
    mt_srand(PROPERTY_SEED + 3);

    for ($run = 0; $run < runs(2000); $run++) {
        $rates = ExchangeRates::of('USD', ['ZWG' => randomRate(), 'ZAR' => randomRate()]);
        $amount = Money::of(randomDecimal(1000, 2), 'ZAR');

        $there = $rates->convert($amount, 'ZWG');
        $exactBack = $rates->exactIn($there, 'ZAR');

        // The only loss is the half-cent rounding of $there, scaled back to ZAR.
        $tolerance = BigRational::of('0.005')->multipliedBy($rates->rateFor('ZAR'))->dividedBy($rates->rateFor('ZWG'));

        expect(Rounding::exact($amount)->minus($exactBack)->abs()->isLessThanOrEqualTo($tolerance))->toBeTrue("run {$run}");
    }
});

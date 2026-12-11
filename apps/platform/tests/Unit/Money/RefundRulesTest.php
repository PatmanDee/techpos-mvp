<?php

use App\Domain\Money\Balance;
use App\Domain\Money\Refund\Refund;
use App\Domain\Money\Refund\RefundableLine;
use App\Domain\Money\Refund\RefundProblem;
use App\Domain\Money\Refund\RefundRefused;
use App\Domain\Money\Settlement\Drawer;
use Brick\Math\BigDecimal;
use Brick\Money\Money;

/*
| RET-01 to RET-06, ADR 0026: the refund and void rules beyond the shared
| vectors (test-vectors/refunds.json, refund-limits.json, refund-payouts.json).
*/

function refundable(string $id, string $quantity, string $total, string $tax = '0.00', bool $adjustment = false): RefundableLine
{
    return RefundableLine::of($id, $adjustment, $quantity, money($total, 'USD'), money($tax, 'USD'));
}

it('ignores earlier refunds of lines the sale no longer lists', function () {
    $result = Refund::lines('USD', [refundable('L1', '2', '10.00')], ['gone' => '5'], ['L1' => '1']);

    expectMoney($result->total, '5.00', 'USD');
});

it('keeps an adjustment whose VAT comes back even when its amount rounds to nothing', function () {
    $result = Refund::lines('USD', [
        refundable('L1', '1', '10.00'),
        refundable('A', '1', '0.00', '0.01', adjustment: true),
    ], [], ['L1' => '1']);

    expect(array_map(fn ($line) => $line->id, $result->lines))->toBe(['L1', 'A'])
        ->and((string) $result->tax)->toBe('USD 0.01');
});

it('keeps an adjustment whose amount comes back even with no VAT in it', function () {
    $result = Refund::lines('USD', [
        refundable('L1', '1', '10.00'),
        refundable('A', '1', '0.30', adjustment: true),
    ], [], ['L1' => '1']);

    expect(array_map(fn ($line) => $line->id, $result->lines))->toBe(['L1', 'A']);
});

it('refunds a whole line to the last cent even after an earlier part', function () {
    $result = Refund::lines('USD', [refundable('L1', '3', '10.00', '1.37')], ['L1' => '1'], ['L1' => '2']);

    expectMoney($result->total, '6.67', 'USD');
    expectMoney($result->tax, '0.91', 'USD');
});

it('takes a rate as a decimal as well as a string', function () {
    expect(Refund::withinLimit(money('26.50', 'ZWG'), BigDecimal::of('26.5'), money('1.00', 'USD')))->toBeTrue();
});

it('checks that a refund\'s payouts and rounding make up what it owed', function () {
    $owed = money('3.33', 'USD');

    expect(Balance::isPaidOut($owed, [money('3.00', 'USD'), money('0.35', 'USD')], money('-0.02', 'USD')))->toBeTrue()
        ->and(Balance::isPaidOut($owed, [money('3.00', 'USD'), money('0.35', 'USD')], money('0.00', 'USD')))->toBeFalse()
        ->and(Balance::isPaidOut($owed, [], money('3.33', 'USD')))->toBeTrue();
});

it('works out the cash into and out of each currency\'s drawer', function () {
    $effects = Drawer::effects(
        [money('10.00', 'USD'), money('40.00', 'ZAR'), money('5.00', 'USD')],
        [money('20.00', 'ZWG'), money('1.00', 'USD')],
    );

    expect(array_map(fn (Money $m) => (string) $m, $effects))
        ->toBe(['USD' => 'USD 14.00', 'ZAR' => 'ZAR 40.00', 'ZWG' => 'ZWG -20.00']);
});

it('reverses drawer effects exactly for a void', function () {
    $reversed = Drawer::reversed(['USD' => money('14.00', 'USD'), 'ZWG' => money('-20.00', 'ZWG')]);

    expect(array_map(fn (Money $m) => (string) $m, $reversed))->toBe(['USD' => 'USD -14.00', 'ZWG' => 'ZWG 20.00']);
});

it('leaves out a currency whose cash in and out cancel', function () {
    $effects = Drawer::effects([money('5.00', 'USD')], [money('5.00', 'USD')]);

    expect($effects)->toBe([]);
});

it('says why it refuses a refund, for the flag details', function () {
    $refused = new RefundRefused(RefundProblem::OverRefunded, 'Line [a] was refunded beyond what was sold.');

    expect($refused->problem)->toBe(RefundProblem::OverRefunded)
        ->and($refused->getMessage())->toBe('Line [a] was refunded beyond what was sold.');
});

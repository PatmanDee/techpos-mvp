import { describe, expect, it } from 'vite-plus/test';
import {
    calculateCart,
    discountWithinLimit,
    exchangeSplit,
    ExchangeRates,
    largestRemainder,
    methodDiscountLines,
    format,
    money,
    MoneyRuleViolation,
    Payout,
    Ratio,
    Settlement,
    toIncrement,
    toMinor,
} from '../src';

/*
| Rules the vectors do not spell out, mirroring tests/Unit/Money in PHP.
*/

describe('Ratio', () => {
    it('parses decimal strings exactly and never accepts floats as text', () => {
        expect(Ratio.of('18.37').compare(Ratio.of(1837).dividedBy(100))).toBe(
            0,
        );
        expect(() => Ratio.of('1e3')).toThrow();
        expect(() => Ratio.of(0.1)).toThrow();
    });

    it('rounds a tie away from zero, as brick/money HalfUp does', () => {
        expect(Ratio.of('2.5').roundHalfUp()).toBe(3n);
        expect(Ratio.of('-2.5').roundHalfUp()).toBe(-3n);
        expect(Ratio.of('2.4999').roundHalfUp()).toBe(2n);
    });

    it('floors and ceils negative values correctly', () => {
        expect(Ratio.of('-1.2').floor()).toBe(-2n);
        expect(Ratio.of('-1.2').ceil()).toBe(-1n);
        expect(Ratio.of('1.2').ceil()).toBe(2n);
    });
});

describe('rounding', () => {
    it('rounds to the minor unit once', () => {
        expect(toMinor(Ratio.of('9.185'), 'ZAR')).toEqual(money('ZAR', 919));
    });

    it('rounds to a cash denomination in each direction', () => {
        const fiveZwg = money('ZWG', 500);

        expect(toIncrement(Ratio.of('12.01'), fiveZwg, 'up')).toEqual(
            money('ZWG', 1500),
        );
        expect(toIncrement(Ratio.of('12.01'), fiveZwg, 'down')).toEqual(
            money('ZWG', 1000),
        );
        expect(toIncrement(Ratio.of('12.5'), fiveZwg, 'nearest')).toEqual(
            money('ZWG', 1500),
        );
    });
});

describe('money', () => {
    it('refuses fractional minor units and unknown currencies', () => {
        expect(() => money('USD', 9.5)).toThrow();
        expect(() => money('XXX', 1)).toThrow();
    });
});

describe('Settlement', () => {
    const rates = ExchangeRates.of('USD', { ZWG: '40', ZAR: '20' });
    const cash = { USD: 100, ZWG: 100, ZAR: 100 };

    it('refuses an electronic tender above the balance', () => {
        const sale = new Settlement(money('USD', 950), rates, cash);

        expect(() =>
            sale.pay('electronic', 'ecocash', money('USD', 1000)),
        ).toThrow(MoneyRuleViolation);
    });

    it('refuses to complete while change is still owed', () => {
        const sale = new Settlement(money('USD', 950), rates, cash);
        sale.pay('cash', 'cash', money('USD', 1000));

        expect(() => sale.complete()).toThrow(MoneyRuleViolation);
    });

    it('refuses electronic change and cash that is not a whole denomination', () => {
        const sale = new Settlement(money('USD', 950), rates, cash);
        sale.pay('cash', 'cash', money('USD', 1000));

        expect(() =>
            sale.giveChange('electronic', money('USD', 50), 'ecocash'),
        ).toThrow(MoneyRuleViolation);
        expect(() => sale.giveChange('cash', money('ZWG', 1950))).toThrow(
            MoneyRuleViolation,
        );
    });

    // RET-04, ADR 0026 part 9.
    it('takes an exchange credit only in the sale currency, never above the balance, without a fee', () => {
        const sale = new Settlement(money('USD', 2000), rates, cash);

        expect(() =>
            sale.pay('exchange', 'exchange', money('ZWG', 40000)),
        ).toThrow('An exchange credit must be in the sale currency.');
        expect(() =>
            sale.pay('exchange', 'exchange', money('USD', 2001)),
        ).toThrow(MoneyRuleViolation);
        expect(() =>
            sale.pay('exchange', 'exchange', money('USD', 500), undefined, {
                percent: '1',
            }),
        ).toThrow('An exchange credit carries no fee.');
        expect(sale.pay('exchange', 'exchange', money('USD', 2000)).rate).toBe(
            '1',
        );
    });

    it('never gives change to the account (CRD-01, ADR 0033)', () => {
        const sale = new Settlement(money('USD', 950), rates, cash);
        sale.pay('cash', 'cash', money('USD', 1000));

        expect(() => sale.giveChange('account', money('USD', 50))).toThrow(
            'Change is given in cash or to the wallet only.',
        );
    });

    it('never gives change as an exchange credit', () => {
        const sale = new Settlement(money('USD', 950), rates, cash);
        sale.pay('cash', 'cash', money('USD', 1000));

        expect(() => sale.giveChange('exchange', money('USD', 50))).toThrow(
            'Change is given in cash or to the wallet only.',
        );
    });

    it('puts a refund on a new sale only in its currency and never above what is owed', () => {
        const payout = new Payout(money('USD', 2000), rates, cash, 'up');

        expect(() =>
            payout.give('exchange', money('ZWG', 40000), null),
        ).toThrow('An exchange credit must be in the sale currency.');
        expect(() => payout.give('exchange', money('USD', 2001), null)).toThrow(
            MoneyRuleViolation,
        );
        expect(
            payout.give('exchange', money('USD', 1234), null).inSaleCurrency,
        ).toEqual(money('USD', 1234));
        expect(payout.outstanding()).toEqual(money('USD', 766));
    });

    it('refuses a negative amount on either side of an exchange', () => {
        expect(() =>
            exchangeSplit(money('USD', -1), money('USD', 500)),
        ).toThrow(MoneyRuleViolation);
        expect(() =>
            exchangeSplit(money('USD', 100), money('USD', -500)),
        ).toThrow(MoneyRuleViolation);
    });

    it("stores each tender's rate as the decimal text it was given", () => {
        const sale = new Settlement(money('USD', 1200), rates, cash);
        sale.pay('cash', 'cash', money('USD', 1000));
        const zar = sale.pay('cash', 'cash', money('ZAR', 4000));

        expect(zar).toMatchObject({
            rate: '20',
            inSaleCurrency: money('USD', 200),
            fee: null,
        });
    });
});

// ADR 0025 section 8: money reads "USD 12.00", with the currency's minor
// units, never as a float.
describe('format', () => {
    it.each([
        [money('USD', 1200), 'USD 12.00'],
        [money('USD', 5), 'USD 0.05'],
        [money('ZWG', 29200), 'ZWG 292.00'],
        [money('USD', -730), 'USD -7.30'],
    ])('shows %o as %s', (amount, text) => {
        expect(format(amount)).toBe(text);
    });
});

describe('adjustment lines and signed allocation (ADR 0025)', () => {
    const std = { code: 'standard', rate: '15' };

    it('refuses mixed weights that add up to zero', () => {
        expect(() => largestRemainder(money('USD', 10), ['1', '-1'])).toThrow(
            /add up to zero/,
        );
    });

    it('refuses a negative price on an item line', () => {
        expect(() =>
            calculateCart({
                currency: 'USD',
                pricesIncludeTax: true,
                lines: [
                    {
                        id: 'a',
                        unitPrice: money('USD', -1),
                        quantity: '1',
                        taxCategory: std,
                    },
                ],
            }),
        ).toThrow(/cannot be negative/);
    });

    it('refuses a discount on an adjustment line', () => {
        expect(() =>
            calculateCart({
                currency: 'USD',
                pricesIncludeTax: true,
                lines: [
                    {
                        id: 's',
                        unitPrice: money('USD', 50),
                        quantity: '1',
                        taxCategory: std,
                        adjustment: true,
                        discount: { percent: '10' },
                    },
                ],
            }),
        ).toThrow(/adjustment line takes no discount/);
    });

    it('refuses a positive method discount', () => {
        expect(() =>
            methodDiscountLines(money('USD', 5), [
                { code: 'standard', total: money('USD', 100) },
            ]),
        ).toThrow(/cannot be positive/);
    });

    it('compares a discount limit in one currency only', () => {
        expect(() =>
            discountWithinLimit(money('USD', 1), money('ZWG', 100), '5'),
        ).toThrow(/one currency/);
    });
});

import { ExchangeRates, money } from '@pos/core';
import { describe, expect, it } from 'vite-plus/test';
import {
    cashCurrencies,
    cashEntry,
    cashReasons,
    closeCheck,
    countLines,
    expectedOf,
    expectedForUpload,
    floatOf,
    isStale,
    mayCashEvent,
    mayRunShift,
    seesExpectedCash,
    shiftMessage,
    voidBlockByShift,
} from '../src/shifts/shift';
import { rightsOf } from '../src/till/rights';

/*
| SHF-01 to SHF-10, ADR 0034, ADR 0025 slice 17: shifts on the till. A
| shift opens with a float counted by notes and coins; cash in and out of
| the drawer is recorded; the close is counted blind; a difference over the
| currency's threshold needs a manager's PIN and a reason. The money rules
| are @pos/core's (cash-up.json); these are the till's own choices.
*/

const role = (permissions: string[]) =>
    rightsOf({ permissions: JSON.stringify(permissions), limits: null });

describe('expenses paid from the till (SHF-03, ADR 0035)', () => {
    const rates = ExchangeRates.of('USD', { ZWG: '25.5' });
    const typed = {
        amount: money('ZWG', 5000),
        reason: 'expense',
        category: 'transport',
        note: '  Taxi to the bank ',
    } as const;

    it('offers Expense and Stock bought for a pay-out, only while the flag is on', () => {
        expect(cashReasons('pay_out', true)).toEqual([
            'expense',
            'stock_purchase',
            'petty_cash',
            'owner_withdrawal',
            'bank_deposit',
            'float_top_up',
            'other',
        ]);
        expect(cashReasons('pay_out', false)).toEqual(
            cashReasons('pay_in', true),
        );
        expect(cashReasons('pay_in', true)).not.toContain('expense');
        expect(cashReasons('drop', true)).toEqual([]);
        expect(cashReasons('no_sale', true)).toEqual([]);
    });

    it('stores the category and the rate in force with an expense', () => {
        expect(cashEntry('pay_out', typed, rates)).toEqual({
            currency: 'ZWG',
            amountMinor: 5000,
            reason: 'expense',
            note: 'Taxi to the bank',
            expenseCategory: 'transport',
            rate: '25.5',
        });
        expect(
            cashEntry(
                'pay_out',
                { ...typed, amount: money('USD', 5000) },
                rates,
            ),
        ).toMatchObject({ rate: '1' });
    });

    it('saves an expense in a currency with no rate, for the server to flag', () => {
        expect(
            cashEntry(
                'pay_out',
                { ...typed, amount: money('ZAR', 5000) },
                rates,
            ),
        ).toMatchObject({ expenseCategory: 'transport', rate: null });
    });

    it('asks what an expense was for, and for a note when it is "Other"', () => {
        expect(cashEntry('pay_out', { ...typed, category: null }, rates)).toBe(
            'shift.cash.category.required',
        );
        expect(
            cashEntry(
                'pay_out',
                { ...typed, category: 'other', note: ' ' },
                rates,
            ),
        ).toBe('shift.cash.note.required');
        expect(
            cashEntry('pay_in', { ...typed, reason: 'other', note: '' }, rates),
        ).toBe('shift.cash.note.required');
    });

    it('asks for an amount above zero when cash moves', () => {
        expect(cashEntry('drop', { ...typed, amount: null }, rates)).toBe(
            'shift.cash.amount.invalid',
        );
        expect(
            cashEntry('drop', { ...typed, amount: money('USD', 0) }, rates),
        ).toBe('shift.cash.amount.invalid');
    });

    it('keeps the category and rate off everything that is not an expense', () => {
        expect(
            cashEntry('pay_out', { ...typed, reason: 'stock_purchase' }, rates),
        ).toMatchObject({
            reason: 'stock_purchase',
            expenseCategory: null,
            rate: null,
        });
        expect(cashEntry('drop', typed, rates)).toMatchObject({
            reason: null,
            expenseCategory: null,
            rate: null,
        });
        expect(cashEntry('no_sale', { ...typed, amount: null }, rates)).toEqual(
            {
                currency: null,
                amountMinor: null,
                reason: null,
                note: 'Taxi to the bank',
                expenseCategory: null,
                rate: null,
            },
        );
    });
});

describe('cashCurrencies', () => {
    it('lists the currencies taken in cash, with their notes and coins largest first', () => {
        expect(
            cashCurrencies([
                {
                    currency: 'USD',
                    smallest_cash_minor: 100,
                    cash_denominations: null,
                    variance_threshold_minor: null,
                    archived_at: null,
                    position: 0,
                },
                {
                    currency: 'ZAR',
                    smallest_cash_minor: 1000,
                    cash_denominations: '[500,20000,1000]',
                    variance_threshold_minor: 1000,
                    archived_at: null,
                    position: 1,
                },
                {
                    currency: 'ZWG',
                    smallest_cash_minor: null,
                    cash_denominations: null,
                    variance_threshold_minor: null,
                    archived_at: null,
                    position: 2,
                },
                {
                    currency: 'EUR',
                    smallest_cash_minor: 100,
                    cash_denominations: null,
                    variance_threshold_minor: null,
                    archived_at: '2026-11-01',
                    position: 3,
                },
            ]),
        ).toEqual([
            {
                code: 'USD',
                denominations: [10000, 5000, 2000, 1000, 500, 200, 100],
                threshold: 100,
            },
            // A note smaller than the smallest cash is dropped.
            { code: 'ZAR', denominations: [20000, 1000], threshold: 1000 },
        ]);
    });

    it('ignores a broken list of notes and uses the defaults', () => {
        expect(
            cashCurrencies([
                {
                    currency: 'ZWG',
                    smallest_cash_minor: 1000,
                    cash_denominations: 'not json',
                    variance_threshold_minor: null,
                    archived_at: null,
                    position: 0,
                },
            ])[0],
        ).toEqual({
            code: 'ZWG',
            denominations: [20000, 10000, 5000, 2000, 1000],
            threshold: 2500,
        });
    });
});

describe('countLines', () => {
    it('turns what was typed into count lines, skipping blanks and refusing nonsense', () => {
        expect(
            countLines([
                { code: 'USD', quantities: { 2000: '1', 100: '3', 500: '' } },
                { code: 'ZAR', quantities: { 5000: '0' } },
            ]),
        ).toEqual([
            { currency: 'USD', denomination_minor: 2000, quantity: 1 },
            { currency: 'USD', denomination_minor: 100, quantity: 3 },
            { currency: 'ZAR', denomination_minor: 5000, quantity: 0 },
        ]);

        expect(() =>
            countLines([{ code: 'USD', quantities: { 100: '1.5' } }]),
        ).toThrow();
        expect(() =>
            countLines([{ code: 'USD', quantities: { 100: '-1' } }]),
        ).toThrow();
    });
});

describe('the expected cash', () => {
    const float = [
        { currency: 'USD', denomination_minor: 1000, quantity: 2 },
        { currency: 'ZAR', denomination_minor: 5000, quantity: 1 },
    ];

    it('is the float plus every movement, per currency', () => {
        expect(floatOf(float)).toEqual([
            money('USD', 2000),
            money('ZAR', 5000),
        ]);
        expect(
            expectedOf(float, [
                { currency: 'USD', amount_minor: 1000 },
                { currency: 'ZWG', amount_minor: -2000 },
                { currency: 'USD', amount_minor: -500 },
            ]),
        ).toEqual([
            money('USD', 2500),
            money('ZAR', 5000),
            money('ZWG', -2000),
        ]);
    });

    it('goes up as minor units by currency, for the server to compare', () => {
        expect(
            expectedForUpload([money('USD', 2500), money('ZWG', -2000)]),
        ).toEqual({ USD: 2500, ZWG: -2000 });
    });
});

describe('closeCheck (SHF-06, SHF-07)', () => {
    const thresholds = new Map([
        ['USD', 100],
        ['ZAR', 2000],
    ]);

    it("lists each currency's difference and those over the threshold", () => {
        const check = closeCheck(
            [money('USD', 3000), money('ZAR', 5000)],
            [money('USD', 3200), money('ZAR', 5000), money('ZWG', -2000)],
            thresholds,
        );

        expect(check.variances).toEqual([
            money('USD', -200),
            money('ZAR', 0),
            money('ZWG', 2000),
        ]);
        // ZWG has no threshold on this till: the server's default (25) is
        // not known here, so a difference in it counts as over.
        expect(check.over).toEqual(['USD', 'ZWG']);
    });

    it('is not over at exactly the threshold', () => {
        expect(
            closeCheck([money('USD', 3100)], [money('USD', 3200)], thresholds)
                .over,
        ).toEqual([]);
    });
});

describe('rights (SHF-02, SHF-04, SHF-10)', () => {
    it('follows the role', () => {
        const cashier = role(['sales.sell', 'shifts.run']);
        const owner = role([
            'shifts.run',
            'cash.pay_in_out',
            'drawer.no_sale',
            'shifts.see_expected',
        ]);

        expect(mayRunShift(cashier)).toBe(true);
        expect(mayCashEvent(cashier, 'drop')).toBe(true);
        expect(mayCashEvent(cashier, 'pay_out')).toBe(false);
        expect(mayCashEvent(cashier, 'no_sale')).toBe(false);
        expect(seesExpectedCash(cashier)).toBe(false);
        expect(mayCashEvent(owner, 'pay_in')).toBe(true);
        expect(mayCashEvent(owner, 'no_sale')).toBe(true);
        expect(seesExpectedCash(owner)).toBe(true);
        expect(mayRunShift(role([]))).toBe(false);
    });
});

describe('isStale', () => {
    it('is a shift open for more than a day', () => {
        const now = new Date('2026-11-28T08:00:01Z');

        expect(isStale('2026-11-27T08:00:00Z', now)).toBe(true);
        expect(isStale('2026-11-27T08:00:02Z', now)).toBe(false);
    });
});

describe('voidBlockByShift (RET-06, ADR 0034)', () => {
    it('allows a void only in the shift the sale was made in, while it is open', () => {
        expect(voidBlockByShift('shift-1', 'shift-1')).toBeNull();
        expect(voidBlockByShift('shift-1', 'shift-2')).toBe('other_shift');
        expect(voidBlockByShift('shift-1', null)).toBe('other_shift');
    });

    it('leaves a sale from before shifts to the day rule', () => {
        expect(voidBlockByShift(null, 'shift-2')).toBeUndefined();
    });
});

describe('shiftMessage (SHF-08)', () => {
    it('sums the shift up for WhatsApp, with the difference only when counted', () => {
        const text = shiftMessage({
            till: 'Till 1',
            openedAt: '2026-11-27 08:00',
            closedAt: '2026-11-27 18:00',
            rows: [
                {
                    expected: money('USD', 3200),
                    counted: money('USD', 3100),
                    variance: money('USD', -100),
                },
            ],
        });

        expect(text).toContain('Till 1');
        expect(text).toContain('USD 32.00');
        expect(text).toContain('USD 31.00');
        expect(text).toContain('USD -1.00');
    });
});

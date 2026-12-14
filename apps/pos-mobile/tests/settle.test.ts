import { ExchangeRates, money } from '@pos/core';
import { describe, expect, it } from 'vite-plus/test';
import { exactFor, settle, type PayTender } from '../src/pay/settle';
import type { SaleTerms } from '../src/sale';
import type { TillMethod } from '../src/till/payments';

/*
| ADR 0025 section 6, Pay (POS-08, CUR-05 to CUR-09): the screen replays
| the tenders and change into a Settlement from @pos/core on every change,
| so "Still to pay" and "Change" are always the kernel's own numbers.
*/

const terms: SaleTerms = {
    currency: 'USD',
    pricesIncludeTax: true,
    rates: ExchangeRates.of('USD', { ZWG: '26.5', ZAR: '18' }),
    cash: { USD: 100, ZWG: 100, ZAR: 100 },
    changeRounding: 'up',
};

const cash: TillMethod = {
    id: 'm-cash',
    key: 'cash',
    name: null,
    kind: 'cash',
    currencies: ['USD', 'ZWG', 'ZAR'],
    needsReference: false,
};
const ecocash: TillMethod = {
    id: 'm-eco',
    key: 'ecocash',
    name: null,
    kind: 'electronic',
    currencies: ['USD', 'ZWG'],
    needsReference: true,
};

const tender = (
    amount: ReturnType<typeof money>,
    overrides: Partial<PayTender> = {},
): PayTender => ({ method: cash, amount, rule: null, fees: [], ...overrides });

const due = money('USD', 1230);

describe('settle', () => {
    it('shows what is still to pay after a part payment', () => {
        const state = settle(
            due,
            terms,
            [tender(money('USD', 500))],
            [],
            'USD',
        );

        expect(state.remaining).toEqual(money('USD', 730));
        expect(state.changeDue).toEqual(money('USD', 0));
        expect(state.completed).toBeNull();
        expect(state.problem).toBeNull();
    });

    it('takes tenders in several currencies, each at its rate', () => {
        const state = settle(
            due,
            terms,
            [tender(money('USD', 1000)), tender(money('ZWG', 6100))],
            [],
            'USD',
        );

        expect(state.lines[1]?.inSaleCurrency).toEqual(money('USD', 230));
        expect(state.remaining).toEqual(money('USD', 0));
        expect(state.completed?.tenders).toHaveLength(2);
        expect(state.completed?.change).toEqual([]);
    });

    it('suggests the change in the chosen currency, rounded up to its smallest cash', () => {
        const state = settle(
            due,
            terms,
            [tender(money('USD', 2000))],
            [],
            'ZWG',
        );

        // USD 7.70 owed = ZWG 204.05, so ZWG 205.00, worth USD 7.74.
        expect(state.changeDue).toEqual(money('USD', 770));
        expect(state.change.suggested).toEqual(money('ZWG', 20500));
        expect(state.completed?.change[0]?.amount).toEqual(money('ZWG', 20500));
        expect(state.completed?.rounding).toEqual(money('USD', -4));
    });

    it('splits change across currencies (CUR-08)', () => {
        const state = settle(
            due,
            terms,
            [tender(money('USD', 2000))],
            [money('USD', 700)],
            'ZWG',
        );

        // USD 0.70 left = ZWG 18.55, so ZWG 19.00, worth USD 0.72.
        expect(state.change.outstanding).toEqual(money('USD', 70));
        expect(state.change.suggested).toEqual(money('ZWG', 1900));
        expect(state.completed?.change.map((p) => p.amount)).toEqual([
            money('USD', 700),
            money('ZWG', 1900),
        ]);
        expect(state.completed?.rounding).toEqual(money('USD', -2));
    });

    it('adds a method surcharge on the portion paid, and the fee the shop pays (CUR-09, PAY-12)', () => {
        const state = settle(
            money('USD', 200),
            terms,
            [
                tender(money('USD', 206), {
                    method: ecocash,
                    rule: { type: 'surcharge', percent: '3' },
                    fees: [{ percent: '2' }],
                }),
            ],
            [],
            'USD',
        );

        expect(state.total).toEqual(money('USD', 206));
        expect(state.lines[0]?.adjustment).toEqual(money('USD', 6));
        expect(state.lines[0]?.fee).toEqual(money('USD', 4));
        expect(state.completed?.surcharges).toEqual([
            { method: 'ecocash', amount: money('USD', 6) },
        ]);
    });

    it('applies a method discount on the portion paid (CUR-09, ADR 0025)', () => {
        const state = settle(
            due,
            terms,
            [
                tender(money('USD', 1168), {
                    method: ecocash,
                    rule: { type: 'discount', percent: '5' },
                }),
            ],
            [],
            'USD',
        );

        expect(state.total).toEqual(money('USD', 1168));
        expect(state.lines[0]?.adjustment).toEqual(money('USD', -62));
        expect(state.completed?.surcharges).toEqual([
            { method: 'ecocash', amount: money('USD', -62) },
        ]);
    });

    it('reports a tender the kernel refuses instead of throwing', () => {
        const state = settle(
            due,
            terms,
            [tender(money('USD', 1230)), tender(money('USD', 100))],
            [],
            'USD',
        );

        expect(state.problem).toBe('The sale is already paid.');
        expect(state.completed).toBeNull();
    });
});

describe('exactFor', () => {
    it('is the balance in the tender currency, rounded up so it covers', () => {
        expect(exactFor(due, terms, [], 'ZWG', null)).toEqual(
            money('ZWG', 32595),
        );
        expect(
            exactFor(due, terms, [tender(money('USD', 1000))], 'USD', null),
        ).toEqual(money('USD', 230));
    });

    it('includes the method surcharge on the balance', () => {
        expect(
            exactFor(money('USD', 200), terms, [], 'USD', {
                type: 'surcharge',
                percent: '3',
            }),
        ).toEqual(money('USD', 206));
    });

    it('takes the method discount off the balance', () => {
        expect(
            exactFor(due, terms, [], 'USD', { type: 'discount', percent: '5' }),
        ).toEqual(money('USD', 1168));
    });
});

describe('change to the wallet (WAL-02, ADR 0032)', () => {
    it('puts all the change on the wallet, exactly, in the sale currency', () => {
        const state = settle(
            due,
            terms,
            [tender(money('USD', 2000))],
            [],
            'USD',
            true,
        );

        expect(state.change.toWallet).toEqual(money('USD', 770));
        expect(state.change.suggested).toBeNull();
        expect(state.completed?.change).toEqual([
            expect.objectContaining({
                kind: 'wallet',
                amount: money('USD', 770),
            }),
        ]);
    });

    it('puts on the wallet only what is left after the cash given', () => {
        const state = settle(
            due,
            terms,
            [tender(money('USD', 2000))],
            [money('USD', 500)],
            'USD',
            true,
        );

        expect(state.change.toWallet).toEqual(money('USD', 270));
        expect(state.completed?.change.map((p) => p.kind)).toEqual([
            'cash',
            'wallet',
        ]);
    });

    it('puts nothing on the wallet when there is no change', () => {
        const state = settle(
            due,
            terms,
            [tender(money('USD', 1230))],
            [],
            'USD',
            true,
        );

        expect(state.change.toWallet).toBeNull();
        expect(state.completed?.change).toEqual([]);
    });

    it('gives change in cash as before when the wallet is not chosen', () => {
        const state = settle(
            due,
            terms,
            [tender(money('USD', 2000))],
            [],
            'USD',
        );

        expect(state.change.toWallet).toBeNull();
        expect(state.completed?.change.map((p) => p.kind)).toEqual(['cash']);
    });
});

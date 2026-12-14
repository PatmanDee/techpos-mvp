import { ExchangeRates, money } from '@pos/core';
import { describe, expect, it } from 'vite-plus/test';
import {
    creditsMatch,
    creditTender,
    exchangeBlock,
    exchangeSteps,
    EXCHANGE_METHOD,
    planExchange,
    withCredit,
} from '../src/exchange/exchange';
import { settle } from '../src/pay/settle';
import { payBack, voidBlock } from '../src/refund/refund';
import type { SaleTerms } from '../src/cart/totals';

/*
| RET-04 (ADR 0026 part 9, ADR 0025 slice 11): an exchange on the till is a
| refund of the returned goods and a new sale, settled through one credit.
| The split is @pos/core's exchangeSplit; the new sale runs through the
| Settlement and the rest of the refund through the Payout, as ever.
*/

const usd = (minor: number) => money('USD', minor);

const terms: SaleTerms = {
    currency: 'USD',
    pricesIncludeTax: true,
    rates: ExchangeRates.of('USD', { ZWG: '40' }),
    cash: { USD: 100, ZWG: 100 },
    changeRounding: 'up',
};

describe('exchangeBlock', () => {
    const at = {
        on: true,
        tillCurrency: 'USD',
        voided: false,
        nothingLeft: false,
    };

    it('allows an exchange of a sale in the till currency with goods left', () => {
        expect(exchangeBlock({ currency: 'USD' }, at)).toBeNull();
    });

    it('is hidden while the flag is off, and says why it cannot start', () => {
        expect(exchangeBlock({ currency: 'USD' }, { ...at, on: false })).toBe(
            'off',
        );
        expect(
            exchangeBlock({ currency: 'USD' }, { ...at, voided: true }),
        ).toBe('voided');
        expect(exchangeBlock({ currency: 'ZWG' }, at)).toBe('currency');
        expect(
            exchangeBlock({ currency: 'USD' }, { ...at, nothingLeft: true }),
        ).toBe('nothing_left');
    });
});

describe('planExchange', () => {
    it('puts the returned goods on the new sale and says what is left on each side', () => {
        expect(planExchange(usd(475), usd(600))).toEqual({
            credit: usd(475),
            toPay: usd(125),
            toPayBack: usd(0),
        });
        expect(planExchange(usd(475), usd(300))).toEqual({
            credit: usd(300),
            toPay: usd(0),
            toPayBack: usd(175),
        });
    });

    it('gives nothing for a cart in another currency', () => {
        expect(planExchange(usd(475), money('ZWG', 600))).toBeNull();
    });
});

describe('the new sale', () => {
    it('takes the credit first and the rest as usual, with change rounded to the smallest note', () => {
        const state = settle(
            usd(600),
            terms,
            withCredit(usd(475), [
                {
                    method: {
                        id: 'cash',
                        key: 'cash',
                        name: null,
                        kind: 'cash',
                        currencies: ['USD'],
                        needsReference: false,
                    },
                    amount: usd(200),
                    rule: null,
                    fees: [],
                },
            ]),
            [],
            'USD',
        );

        expect(state.problem).toBeNull();
        expect(state.completed?.tenders.map((t) => t.kind)).toEqual([
            'exchange',
            'cash',
        ]);
        expect(state.completed?.change.map((c) => c.amount)).toEqual([
            usd(100),
        ]);
        expect(state.completed?.rounding).toEqual(usd(-25));
    });

    it('is paid by the credit alone when the new goods cost less', () => {
        const state = settle(
            usd(300),
            terms,
            withCredit(usd(300), []),
            [],
            'USD',
        );

        expect(state.remaining).toEqual(usd(0));
        expect(state.completed?.tenders).toHaveLength(1);
    });

    it('takes no credit tender when the new goods are free', () => {
        expect(withCredit(usd(0), [])).toEqual([]);
        expect(creditTender(usd(5)).method).toBe(EXCHANGE_METHOD);
    });
});

describe('paying the rest back', () => {
    it('puts the credit first, then pays the rest at the stored rates', () => {
        const rates = ExchangeRates.of('USD', { ZWG: '36' }).withFallback(
            terms.rates,
        );
        const state = payBack(
            usd(475),
            rates,
            terms.cash,
            'up',
            exchangeSteps(usd(300), [
                { kind: 'cash', method: 'cash', amount: money('ZWG', 6300) },
            ]),
        );

        expect(state.problem).toBeNull();
        expect(state.parts.map((p) => [p.kind, p.inSaleCurrency])).toEqual([
            ['exchange', usd(300)],
            ['cash', usd(175)],
        ]);
        expect(state.rounding).toEqual(usd(0));
    });

    it('needs nothing more for a like-for-like swap', () => {
        const state = payBack(
            usd(475),
            terms.rates,
            terms.cash,
            'up',
            exchangeSteps(usd(475), []),
        );

        expect(state.rounding).toEqual(usd(0));
    });
});

describe('voidBlock', () => {
    it('refuses to void a sale paid with an exchange credit', () => {
        expect(
            voidBlock(
                { device_id: 'd1', device_created_at: '2026-12-10T10:00:00Z' },
                {
                    deviceId: 'd1',
                    now: new Date('2026-12-10T10:05:00Z'),
                    voided: false,
                    refunded: false,
                    exchanged: true,
                },
            ),
        ).toBe('exchange');
    });
});

describe('creditsMatch', () => {
    const exchange = (minor: number, currency = 'USD') => ({
        kind: 'exchange',
        amount: money(currency, minor),
    });
    const cash = { kind: 'cash', amount: usd(175) };

    it('holds when the refund gives what the sale takes', () => {
        expect(creditsMatch([exchange(300), cash], [exchange(300)])).toBe(true);
        expect(creditsMatch([cash], [])).toBe(true);
    });

    it('fails on another amount, another currency or a missing half', () => {
        expect(creditsMatch([exchange(300)], [exchange(299)])).toBe(false);
        expect(creditsMatch([exchange(300)], [exchange(300, 'ZWG')])).toBe(
            false,
        );
        expect(creditsMatch([exchange(300)], [])).toBe(false);
        expect(creditsMatch([], [exchange(300)])).toBe(false);
    });
});

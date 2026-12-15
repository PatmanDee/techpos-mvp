import { ExchangeRates, money } from '@pos/core';
import { describe, expect, it } from 'vite-plus/test';
import { mayTakeAccountPayment, paymentAmounts } from '../src/credit/payment';
import { rightsOf } from '../src/till/rights';

/**
 * CRD-03, ADR 0034 slice 4c: a payment on account taken at the till is
 * converted once into the account's currency, with both rates kept, the
 * way the server's RecordAccountPayment does it (ADR 0002).
 */
const rates = ExchangeRates.of('USD', { ZWG: '40', ZAR: '18.5' });

describe('paymentAmounts', () => {
    it('keeps a payment in the account currency as it is', () => {
        expect(paymentAmounts(rates, money('USD', 1250), 'USD')).toEqual({
            rate: '1',
            accountMinor: 1250,
            accountRate: '1',
        });
    });

    it('converts through the base and rounds once, half up', () => {
        // ZWG 401.00 / 40 = USD 10.025, rounds to 10.03.
        expect(paymentAmounts(rates, money('ZWG', 40100), 'USD')).toEqual({
            rate: '40',
            accountMinor: 1003,
            accountRate: '1',
        });
        // USD 10.00 = ZAR 185.00.
        expect(paymentAmounts(rates, money('USD', 1000), 'ZAR')).toEqual({
            rate: '1',
            accountMinor: 18500,
            accountRate: '18.5',
        });
    });

    it('is nothing without a rate, or when it comes to nothing on the account', () => {
        expect(paymentAmounts(rates, money('GBP', 1000), 'USD')).toBeNull();
        expect(paymentAmounts(rates, money('USD', 1000), 'GBP')).toBeNull();
        expect(paymentAmounts(rates, money('ZWG', 1), 'USD')).toBeNull();
        expect(paymentAmounts(rates, money('USD', 0), 'USD')).toBeNull();
    });
});

describe('mayTakeAccountPayment', () => {
    it('needs credit.sell, which the server checks too', () => {
        const rights = (permissions: string[]) =>
            rightsOf({
                permissions: JSON.stringify(permissions),
                limits: null,
            });

        expect(mayTakeAccountPayment(rights(['credit.sell']))).toBe(true);
        expect(mayTakeAccountPayment(rights(['sales.create']))).toBe(false);
    });
});

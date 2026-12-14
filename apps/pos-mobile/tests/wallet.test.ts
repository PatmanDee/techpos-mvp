import { money } from '@pos/core';
import { describe, expect, it } from 'vite-plus/test';
import {
    spendableIn,
    tillWallet,
    walletPendingParams,
    walletText,
} from '../src/wallet/wallet';

/*
| WAL-01, ADR 0032: store credit on the till. The synced balance plus this
| till's own waiting wallet rows, per currency, never converted.
*/

describe('tillWallet', () => {
    it('shows the synced balance when nothing waits to upload', () => {
        expect(
            tillWallet([{ currency: 'USD', balance_minor: 350 }], []),
        ).toEqual([
            {
                currency: 'USD',
                balance: money('USD', 350),
                spendable: money('USD', 350),
            },
        ]);
    });

    it("takes this till's waiting spends off and adds its waiting credits", () => {
        const wallet = tillWallet(
            [
                { currency: 'USD', balance_minor: 350 },
                { currency: 'ZWG', balance_minor: 1200 },
            ],
            [
                { sign: 'debit', currency: 'USD', amount_minor: 200 },
                { sign: 'credit', currency: 'USD', amount_minor: 25 },
                { sign: 'credit', currency: 'ZAR', amount_minor: 500 },
            ],
        );

        expect(
            wallet.map((w) => [w.currency, w.balance.minor, w.spendable.minor]),
        ).toEqual([
            ['USD', 175, 175],
            ['ZAR', 500, 500],
            ['ZWG', 1200, 1200],
        ]);
    });

    it('shows an overdrawn balance below zero but lets nothing be spent', () => {
        const wallet = tillWallet(
            [{ currency: 'USD', balance_minor: -300 }],
            [],
        );

        expect(wallet[0]?.balance).toEqual(money('USD', -300));
        expect(spendableIn(wallet, 'USD')).toEqual(money('USD', 0));
    });

    it('leaves out a currency spent to zero', () => {
        expect(
            tillWallet(
                [{ currency: 'USD', balance_minor: 200 }],
                [{ sign: 'debit', currency: 'USD', amount_minor: 200 }],
            ),
        ).toEqual([]);
    });

    it('has nothing to spend in a currency the customer does not hold', () => {
        expect(spendableIn([], 'ZWG')).toEqual(money('ZWG', 0));
    });
});

it('asks for the customer and the one they were merged into, five times', () => {
    expect(walletPendingParams('a', 'b')).toEqual([
        'a',
        'b',
        'a',
        'b',
        'a',
        'b',
        'a',
        'b',
        'a',
        'b',
    ]);
});

describe('walletText', () => {
    it('lists each balance by currency, an overdrawn one below zero (WAL-04)', () => {
        const wallet = tillWallet(
            [
                { currency: 'ZWG', balance_minor: 1050 },
                { currency: 'USD', balance_minor: -200 },
            ],
            [],
        );

        expect(walletText(wallet)).toBe('USD -2.00 · ZWG 10.50');
    });

    it('is null when the customer holds no store credit', () => {
        expect(walletText([])).toBeNull();
    });
});

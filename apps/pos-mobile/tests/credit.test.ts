import { money } from '@pos/core';
import { describe, expect, it } from 'vite-plus/test';
import {
    accountCheck,
    accountPendingParams,
    tillAccount,
    type AccountTermsRow,
} from '../src/credit/credit';
import { accountBack } from '../src/refund/refund';
import { saleInsert, type SaleRowValues } from '../src/sale-rows';
import { tillMethods, type PaymentMethodRow } from '../src/till/payments';
import {
    mayApproveCreditLimit,
    maySellOnAccount,
    rightsOf,
} from '../src/till/rights';

/*
| CRD-01 to CRD-03, ADR 0033, ADR 0025 slice 16: the credit book on the
| till. What the customer owes is the balance the server last summed plus
| this till's own waiting account rows, in the account currency; the till
| puts on the account up to the limit and asks for a manager's PIN beyond
| it; the server flags, never refuses. A refund goes back to the account
| first, by as much as the account paid.
*/

const usd = (minor: number) => money('USD', minor);

const terms = (overrides: Partial<AccountTermsRow> = {}): AccountTermsRow => ({
    credit_enabled: 1,
    credit_currency: 'USD',
    credit_limit_minor: 5000,
    credit_terms_days: 30,
    ...overrides,
});

describe('tillAccount', () => {
    it("adds the till's waiting charges and credits to the synced balance", () => {
        const account = tillAccount(
            terms(),
            [{ currency: 'USD', balance_minor: 2000 }],
            [
                { sign: 'charge', currency: 'USD', amount_minor: 950 },
                { sign: 'credit', currency: 'USD', amount_minor: 450 },
            ],
        );

        expect(account).toEqual({
            on: true,
            currency: 'USD',
            limit: usd(5000),
            balance: usd(2500),
            available: usd(2500),
            overLimit: false,
            termsDays: 30,
        });
    });

    it('never offers less than nothing, and marks an account over its limit', () => {
        const account = tillAccount(
            terms(),
            [{ currency: 'USD', balance_minor: 4800 }],
            [{ sign: 'charge', currency: 'USD', amount_minor: 500 }],
        );

        expect(account?.available).toEqual(usd(0));
        expect(account?.overLimit).toBe(true);
    });

    it('counts only the account currency', () => {
        const account = tillAccount(
            terms(),
            [
                { currency: 'USD', balance_minor: 1000 },
                { currency: 'ZWG', balance_minor: 0 },
            ],
            [],
        );

        expect(account?.balance).toEqual(usd(1000));
    });

    it('has no account for a customer whose credit was never set up', () => {
        expect(
            tillAccount(terms({ credit_currency: null }), [], []),
        ).toBeNull();
        expect(tillAccount(null, [], [])).toBeNull();
    });

    it('keeps the balance of a customer whose credit was turned off', () => {
        const account = tillAccount(
            terms({ credit_enabled: 0 }),
            [{ currency: 'USD', balance_minor: 1000 }],
            [],
        );

        expect(account?.on).toBe(false);
        expect(account?.balance).toEqual(usd(1000));
    });
});

describe('accountCheck', () => {
    const account = tillAccount(
        terms(),
        [{ currency: 'USD', balance_minor: 3000 }],
        [],
    )!;

    it('lets the cashier put up to what is available on the account', () => {
        expect(accountCheck(account, usd(0), usd(2000))).toBe('ok');
        expect(accountCheck(account, usd(1500), usd(500))).toBe('ok');
    });

    it('asks for a manager beyond it, counting account tenders already added', () => {
        expect(accountCheck(account, usd(0), usd(2001))).toBe('over_limit');
        expect(accountCheck(account, usd(1500), usd(501))).toBe('over_limit');
    });
});

describe('accountPendingParams', () => {
    it('repeats the customer and the one they were merged into for each part', () => {
        expect(accountPendingParams('a', 'b')).toEqual([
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
});

describe('rights', () => {
    it('lets a role with credit.sell sell on account', () => {
        expect(
            maySellOnAccount(
                rightsOf({
                    permissions: '["sales.sell","credit.sell"]',
                    limits: null,
                }),
            ),
        ).toBe(true);
        expect(
            maySellOnAccount(
                rightsOf({ permissions: '["sales.sell"]', limits: null }),
            ),
        ).toBe(false);
    });

    it('lets someone who gives approvals and may go over limits approve', () => {
        expect(
            mayApproveCreditLimit(
                rightsOf({
                    permissions: '["approvals.give","credit.override"]',
                    limits: null,
                }),
            ),
        ).toBe(true);
        expect(
            mayApproveCreditLimit(
                rightsOf({ permissions: '["approvals.give"]', limits: null }),
            ),
        ).toBe(false);
    });
});

describe('the Account method', () => {
    const row = (
        overrides: Partial<PaymentMethodRow> & { id: string },
    ): PaymentMethodRow => ({
        key: null,
        name: null,
        enabled: 1,
        currencies: '["USD","ZWG"]',
        needs_reference: 1,
        position: 0,
        ...overrides,
    });

    it('is offered in the account currency only, with no reference, to a customer with credit', () => {
        const methods = tillMethods(
            [
                row({ id: 'a', key: 'account' }),
                row({ id: 'k', name: 'InnBucks' }),
            ],
            ['USD', 'ZWG'],
            { wallet: false, account: 'USD' },
        );

        expect(methods.find((m) => m.id === 'a')).toEqual(
            expect.objectContaining({
                id: 'a',
                kind: 'account',
                currencies: ['USD'],
                needsReference: false,
            }),
        );
    });

    it('is not offered without an account, or in a currency the till does not take', () => {
        const rows = [row({ id: 'a', key: 'account' })];

        expect(
            tillMethods(rows, ['USD'], { wallet: false, account: null }),
        ).toEqual([]);
        expect(
            tillMethods(rows, ['ZWG'], { wallet: false, account: 'USD' }),
        ).toEqual([]);
    });
});

describe('accountBack', () => {
    const tenders = [
        { kind: 'account', in_sale_currency_minor: 600 },
        { kind: 'cash', in_sale_currency_minor: 400 },
    ];

    it('goes back to the account first, by what the account paid', () => {
        expect(accountBack(usd(1000), tenders, [])).toEqual(usd(600));
        expect(accountBack(usd(300), tenders, [])).toEqual(usd(300));
    });

    it('less what earlier refunds already put back', () => {
        expect(
            accountBack(usd(1000), tenders, [
                { kind: 'account', in_sale_currency_minor: 500 },
            ]),
        ).toEqual(usd(100));
    });
});

describe('saleInsert', () => {
    const values: SaleRowValues = {
        id: 'sale-1',
        businessId: 'b',
        storeId: 's',
        deviceId: 'd',
        cashierMembershipId: 'm',
        receiptNumber: 'MBR1-POS1-000001',
        currency: 'USD',
        baseCurrency: 'USD',
        rate: '1',
        pricesIncludeTax: true,
        subtotalMinor: 950,
        discountMinor: 0,
        cartDiscountMinor: 0,
        taxMinor: 0,
        totalMinor: 950,
        roundingMinor: 0,
        at: '2026-12-14T10:00:00.000Z',
        priceLevelId: null,
        priceLevelApprovedBy: null,
        cartDiscountApprovedBy: null,
        customerId: 'c',
        creditApprovedBy: 'manager',
    };

    it('names every column once and gives each a value', () => {
        const { sql, params } = saleInsert(values);
        const columns = /\(([^)]*)\)\s*VALUES/s
            .exec(sql)![1]!
            .split(',')
            .map((c) => c.trim());

        expect(columns).toHaveLength(params.length);
        expect(new Set(columns).size).toBe(columns.length);
        expect(
            params[columns.indexOf('credit_approved_by_membership_id')],
        ).toBe('manager');
        expect(params[columns.indexOf('customer_id')]).toBe('c');
        expect(params[columns.indexOf('prices_include_tax')]).toBe(1);
        expect((sql.match(/\?/g) ?? []).length).toBe(params.length);
    });
});

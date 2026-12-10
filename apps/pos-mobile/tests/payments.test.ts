import { money } from '@pos/core';
import { describe, expect, it } from 'vite-plus/test';
import {
    feeRulesFor,
    methodIcon,
    methodName,
    methodPriceFor,
    tillMethods,
    type FeeRuleRow,
    type MethodPriceRow,
    type PaymentMethodRow,
} from '../src/till/payments';

/*
| ADR 0019, ADR 0025 section 6: the Pay screen offers the methods that were
| on when the till last synced, with the price and fee rules in force, all
| from the synced rows, so it works offline.
*/

const method = (
    overrides: Partial<PaymentMethodRow> & { id: string },
): PaymentMethodRow => ({
    key: null,
    name: null,
    enabled: 1,
    currencies: '["USD","ZWG"]',
    position: 0,
    ...overrides,
});

describe('tillMethods', () => {
    it('puts cash first, then the enabled methods in the business order', () => {
        const methods = tillMethods(
            [
                method({ id: 'e', key: 'ecocash', position: 3 }),
                method({ id: 'c', key: 'card', position: 1 }),
                method({ id: 'x', key: 'cash', position: 9 }),
                method({ id: 'o', key: 'onemoney', enabled: 0 }),
            ],
            ['USD', 'ZWG'],
        );

        expect(methods.map((m) => m.id)).toEqual(['x', 'c', 'e']);
        expect(methods[0]?.kind).toBe('cash');
        expect(methods[1]?.kind).toBe('electronic');
    });

    it('leaves out account and store credit until customers come (Stage 6)', () => {
        const methods = tillMethods(
            [
                method({ id: 'a', key: 'account' }),
                method({ id: 's', key: 'store_credit' }),
                method({ id: 'k', name: 'InnBucks' }),
            ],
            ['USD'],
        );

        expect(methods.map((m) => m.id)).toEqual(['k']);
        expect(methods[0]).toMatchObject({ kind: 'electronic', key: null });
    });

    it('keeps only currencies the till takes, and drops a method left with none', () => {
        const methods = tillMethods(
            [
                method({ id: 'c', key: 'card', currencies: '["ZAR","USD"]' }),
                method({ id: 'z', key: 'ecocash', currencies: '["ZAR"]' }),
                method({ id: 'b', key: 'bank_transfer', currencies: 'oops' }),
            ],
            ['USD', 'ZWG'],
        );

        expect(methods).toHaveLength(1);
        expect(methods[0]?.currencies).toEqual(['USD']);
    });
});

const price = (overrides: Partial<MethodPriceRow>): MethodPriceRow => ({
    payment_method_id: 'e',
    currency: 'USD',
    type: 'surcharge',
    percent: '3.0000',
    fixed_minor: 0,
    effective_at: '2026-12-01T00:00:00Z',
    seq: 1,
    ...overrides,
});

describe('methodPriceFor', () => {
    const at = new Date('2026-12-10T10:00:00Z');

    it('takes the newest rule in force for the method and sale currency', () => {
        const rule = methodPriceFor(
            [
                price({ percent: '2' }),
                price({ percent: '3', effective_at: '2026-12-05T00:00:00Z' }),
                price({ percent: '9', effective_at: '2026-12-20T00:00:00Z' }),
                price({ percent: '7', currency: 'ZWG' }),
                price({ percent: '8', payment_method_id: 'c' }),
            ],
            'e',
            'USD',
            at,
        );

        expect(rule).toEqual({ type: 'surcharge', percent: '3' });
    });

    it('takes the one saved last for the same time, with its fixed amount', () => {
        const rule = methodPriceFor(
            [
                price({ percent: '2', seq: 4 }),
                price({ percent: '1', fixed_minor: 10, seq: 5 }),
            ],
            'e',
            'USD',
            at,
        );

        expect(rule).toEqual({
            type: 'surcharge',
            percent: '1',
            fixed: money('USD', 10),
        });
    });

    it('gives nothing when the rule in force clears the price', () => {
        expect(
            methodPriceFor(
                [price({ percent: '3' }), price({ percent: '0', seq: 2 })],
                'e',
                'USD',
                at,
            ),
        ).toBeNull();
        expect(methodPriceFor([], 'e', 'USD', at)).toBeNull();
    });
});

const fee = (overrides: Partial<FeeRuleRow>): FeeRuleRow => ({
    payment_method_id: 'e',
    currency: 'USD',
    percent: '1',
    fixed_minor: 0,
    business_bears_imtt: 1,
    effective_at: '2026-12-01T00:00:00Z',
    seq: 1,
    ...overrides,
});

describe('feeRulesFor', () => {
    const at = new Date('2026-12-10T10:00:00Z');
    const imtt = [
        {
            currency: 'USD',
            rate_percent: '2.0000',
            effective_from: '2026-01-01',
        },
        {
            currency: 'USD',
            rate_percent: '3.0000',
            effective_from: '2027-01-01',
        },
    ];
    const ecocash = { id: 'e', kind: 'electronic' as const };

    it('gives IMTT first when the business bears it, then the provider fee', () => {
        expect(
            feeRulesFor(
                [fee({ fixed_minor: 5 })],
                imtt,
                ecocash,
                'USD',
                at,
                '2026-12-10',
            ),
        ).toEqual([{ percent: '2' }, { percent: '1', fixed: money('USD', 5) }]);
    });

    it('leaves IMTT out when the customer bears it or no rate is known', () => {
        expect(
            feeRulesFor(
                [fee({ business_bears_imtt: 0 })],
                imtt,
                ecocash,
                'USD',
                at,
                '2026-12-10',
            ),
        ).toEqual([{ percent: '1' }]);
        expect(
            feeRulesFor(
                [fee({ currency: 'ZWG' })],
                imtt,
                ecocash,
                'ZWG',
                at,
                '2026-12-10',
            ),
        ).toEqual([{ percent: '1' }]);
    });

    it('charges no fee on cash, or without a rule', () => {
        expect(
            feeRulesFor(
                [fee({})],
                imtt,
                { id: 'e', kind: 'cash' },
                'USD',
                at,
                '2026-12-10',
            ),
        ).toEqual([]);
        expect(feeRulesFor([], imtt, ecocash, 'USD', at, '2026-12-10')).toEqual(
            [],
        );
    });
});

describe('methodIcon', () => {
    it('picks an icon by method, with a card for anything else', () => {
        expect(methodIcon('cash')).toBe('cash');
        expect(methodIcon('ecocash')).toBe('phone');
        expect(methodIcon('onemoney')).toBe('phone');
        expect(methodIcon('bank_transfer')).toBe('bank');
        expect(methodIcon('card')).toBe('card');
        expect(methodIcon('custom')).toBe('card');
    });
});

describe('methodName', () => {
    it('names built-in methods in the till language and keeps custom names', () => {
        expect(methodName('ecocash', null)).toBe('EcoCash');
        expect(methodName('bank_transfer', null)).toBe('Bank transfer');
        expect(methodName(null, 'InnBucks')).toBe('InnBucks');
        expect(methodName('custom', null)).toBe('Other');
    });
});

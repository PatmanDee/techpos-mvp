import { money } from '@pos/core';
import { describe, expect, it } from 'vite-plus/test';
import {
    cleanReference,
    feeRulesFor,
    methodName,
    methodPriceFor,
    methodPriceText,
    missingReferences,
    referenceLabel,
    referenceRequired,
    tillMethods,
    type TillMethod,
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
    needs_reference: 1,
    position: 0,
    ...overrides,
});

describe('tillMethods', () => {
    it('puts Cash, EcoCash, Card and Bank transfer first, then the rest in the business order', () => {
        const methods = tillMethods(
            [
                method({ id: 'k', name: 'InnBucks', position: 7 }),
                method({ id: 'b', key: 'bank_transfer', position: 2 }),
                method({ id: 'e', key: 'ecocash', position: 3 }),
                method({ id: 'm', key: 'onemoney', position: 4 }),
                method({ id: 'c', key: 'card', position: 1 }),
                method({ id: 'x', key: 'cash', position: 9 }),
                method({ id: 'o', key: 'onemoney', enabled: 0 }),
            ],
            ['USD', 'ZWG'],
        );

        expect(methods.map((m) => m.id)).toEqual([
            'x',
            'e',
            'c',
            'b',
            'm',
            'k',
        ]);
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

    it('offers store credit as a wallet tender, with no reference, when a customer with a wallet is attached (ADR 0032)', () => {
        const rows = [
            method({ id: 'a', key: 'account' }),
            method({ id: 's', key: 'store_credit' }),
        ];

        expect(tillMethods(rows, ['USD'], { wallet: true })).toEqual([
            expect.objectContaining({
                id: 's',
                kind: 'wallet',
                needsReference: false,
            }),
        ]);
        expect(tillMethods(rows, ['USD'], { wallet: false })).toEqual([]);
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

describe('references (PAY-10)', () => {
    const till = (overrides: Partial<TillMethod>): TillMethod => ({
        id: 'e',
        key: 'ecocash',
        name: null,
        kind: 'electronic',
        currencies: ['USD'],
        needsReference: true,
        ...overrides,
    });

    it('carries the method setting, on for electronic methods when it is unknown', () => {
        const methods = tillMethods(
            [
                method({ id: 'e', key: 'ecocash' }),
                method({ id: 'c', key: 'card', needs_reference: 0 }),
                method({
                    id: 'b',
                    key: 'bank_transfer',
                    needs_reference: null,
                }),
                method({ id: 'x', key: 'cash', needs_reference: 1 }),
            ],
            ['USD'],
        );

        expect(
            Object.fromEntries(
                methods.map((m) => [m.id, referenceRequired(m)]),
            ),
        ).toEqual({ x: false, e: true, c: false, b: true });
    });

    it('never asks cash for one', () => {
        expect(referenceRequired(till({ key: 'cash', kind: 'cash' }))).toBe(
            false,
        );
    });

    it('asks for what the method calls it', () => {
        expect(referenceLabel('ecocash')).toBe('EcoCash transaction ID');
        expect(referenceLabel('onemoney')).toBe('OneMoney transaction ID');
        expect(referenceLabel('card')).toBe('Card slip or approval code');
        expect(referenceLabel('bank_transfer')).toBe('Transfer reference');
        expect(referenceLabel(null)).toBe('Reference');
    });

    it('trims what was typed, and keeps at most 64 characters', () => {
        expect(cleanReference('  MP261127.1015.A1  ')).toBe('MP261127.1015.A1');
        expect(cleanReference('   ')).toBeNull();
        expect(cleanReference(undefined)).toBeNull();
        expect(cleanReference('A'.repeat(70))).toBe('A'.repeat(64));
    });

    it('lists the tenders still waiting for a reference they need', () => {
        expect(
            missingReferences([
                { method: till({ key: 'cash', kind: 'cash' }) },
                { method: till({}), reference: 'MP1' },
                { method: till({}), reference: ' ' },
                { method: till({ key: 'card', needsReference: false }) },
                { method: till({ key: 'bank_transfer' }) },
            ]),
        ).toEqual([2, 4]);
    });
});

describe('methodPriceText (CUR-09)', () => {
    it('shows the price change small on the tile', () => {
        expect(methodPriceText({ type: 'surcharge', percent: '2' })).toBe(
            '+2%',
        );
        expect(
            methodPriceText({
                type: 'discount',
                percent: '0',
                fixed: money('USD', 50),
            }),
        ).toBe('\u2212USD 0.50');
        expect(
            methodPriceText({
                type: 'surcharge',
                percent: '1.5',
                fixed: money('USD', 10),
            }),
        ).toBe('+1.5% + USD 0.10');
        expect(methodPriceText(null)).toBeNull();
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

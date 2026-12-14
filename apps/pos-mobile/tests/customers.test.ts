import { money } from '@pos/core';
import { describe, expect, it } from 'vite-plus/test';
import {
    customerIds,
    customerLevel,
    localSpend,
    maskPhone,
    mayMerge,
    parsePhone,
    quickAdd,
    rootOf,
    searchCustomers,
    type CustomerRow,
    type GroupRow,
} from '../src/customers/customers';

const customer = (
    id: string,
    name: string,
    phone: string | null,
    more: Partial<CustomerRow> = {},
): CustomerRow => ({
    id,
    name,
    phone,
    tin: null,
    vat_number: null,
    customer_group_id: null,
    price_level_id: null,
    consents_details: 1,
    consents_messages: 0,
    merged_into_id: null,
    archived_at: null,
    ...more,
});

const levels = [
    { id: 'L-retail', key: 'retail', name: 'Retail' },
    { id: 'L-wholesale', key: 'wholesale', name: 'Wholesale' },
    { id: 'L-trade', key: 'L-trade', name: 'Trade' },
];

describe('parsePhone (mirrors PhoneNumber on the server, CUS-01)', () => {
    it.each([
        ['0771 234 567', '+263771234567'],
        ['+263 77 123 4567', '+263771234567'],
        ['263771234567', '+263771234567'],
        ['00263771234567', '+263771234567'],
        ['+27 82 123 4567', '+27821234567'],
    ])('reads %s as %s', (input, e164) => {
        expect(parsePhone(input)).toBe(e164);
    });

    it.each([
        '0242 123456',
        '+263242123456',
        '0701234567',
        '77123',
        '771234567',
        '+263 77 123 4567 8',
        '07712a4567',
        '1+263771234567',
        '',
    ])('refuses %s, which is not a mobile number', (input) => {
        expect(parsePhone(input)).toBeNull();
    });
});

describe('maskPhone (the receipt, ADR 0031)', () => {
    it('hides all but the last four digits', () => {
        expect(maskPhone('+263771234567')).toBe('+••••••••4567');
        expect(maskPhone(null)).toBe('');
    });
});

describe('searchCustomers', () => {
    const rows = [
        customer('1', 'Rudo Chikwanha', '+263771234567'),
        customer('2', 'Tendai Moyo', '+263772345678'),
        customer('3', 'Rudo Banda', '+263779999999', {
            archived_at: '2026-12-01T00:00:00Z',
        }),
        customer('4', 'Rudo Chikwanha', null, { merged_into_id: '1' }),
        customer('5', 'farai rudo', '+263773456789'),
    ];

    it('finds by any part of the name, ignoring case and order', () => {
        expect(searchCustomers(rows, 'rudo').map((c) => c.id)).toEqual([
            '5',
            '1',
        ]);
        expect(searchCustomers(rows, 'chik rudo').map((c) => c.id)).toEqual([
            '1',
        ]);
    });

    it('finds by phone digits, typed the local way or the international way', () => {
        expect(searchCustomers(rows, '0772').map((c) => c.id)).toEqual(['2']);
        expect(searchCustomers(rows, '2345 678').map((c) => c.id)).toEqual([
            '2',
        ]);
        expect(searchCustomers(rows, '+26377').map((c) => c.id)).toEqual([
            '5',
            '1',
            '2',
        ]);
    });

    it('never offers an archived or merged customer, and needs something typed', () => {
        expect(searchCustomers(rows, 'banda')).toEqual([]);
        expect(searchCustomers(rows, '  ')).toEqual([]);
    });

    it('lists at most the limit', () => {
        expect(searchCustomers(rows, '+263', 2)).toHaveLength(2);
    });
});

describe('customerLevel (POS-12, CUS-04)', () => {
    const groups: GroupRow[] = [
        { id: 'G1', price_level_id: 'L-wholesale', archived_at: null },
        {
            id: 'G2',
            price_level_id: 'L-trade',
            archived_at: '2026-12-01T00:00:00Z',
        },
        { id: 'G3', price_level_id: 'L-gone', archived_at: null },
    ];

    it("is their own level first, then their group's, else Retail", () => {
        const rows = [
            customer('own', 'A', null, {
                price_level_id: 'L-trade',
                customer_group_id: 'G1',
            }),
            customer('group', 'B', null, { customer_group_id: 'G1' }),
            customer('none', 'C', null),
        ];

        expect(customerLevel(rows[0], rows, groups, levels)).toBe('L-trade');
        expect(customerLevel(rows[1], rows, groups, levels)).toBe('wholesale');
        expect(customerLevel(rows[2], rows, groups, levels)).toBe('retail');
    });

    it('skips an archived group, and a level the till no longer has', () => {
        const rows = [
            customer('a', 'A', null, { customer_group_id: 'G2' }),
            customer('b', 'B', null, { customer_group_id: 'G3' }),
            customer('c', 'C', null, {
                price_level_id: 'L-gone',
                customer_group_id: 'G1',
            }),
        ];

        expect(customerLevel(rows[0], rows, groups, levels)).toBe('retail');
        expect(customerLevel(rows[1], rows, groups, levels)).toBe('retail');
        expect(customerLevel(rows[2], rows, groups, levels)).toBe('wholesale');
    });

    it('follows a merged customer to the one they were merged into', () => {
        const rows = [
            customer('kept', 'A', '+263771234567', {
                customer_group_id: 'G1',
            }),
            customer('dup', 'A', null, { merged_into_id: 'kept' }),
        ];

        expect(rootOf(rows[1], rows).id).toBe('kept');
        expect(customerLevel(rows[1], rows, groups, levels)).toBe('wholesale');
    });

    it('stops on a merge loop rather than spinning', () => {
        const rows = [
            customer('a', 'A', null, { merged_into_id: 'b' }),
            customer('b', 'B', null, { merged_into_id: 'a' }),
        ];

        expect(['a', 'b']).toContain(rootOf(rows[0], rows).id);
    });
});

describe('customerIds', () => {
    it('is the customer and every row merged into them', () => {
        const rows = [
            customer('kept', 'A', '+263771234567'),
            customer('dup', 'A', null, { merged_into_id: 'kept' }),
            customer('other', 'B', '+263772345678'),
        ];

        expect(customerIds(rows[0], rows).sort()).toEqual(['dup', 'kept']);
        expect(customerIds(rows[1], rows).sort()).toEqual(['dup', 'kept']);
    });
});

describe('localSpend (CUS-03, from what the till holds)', () => {
    it('adds the sales at their stored rates, takes refunds off and leaves voided sales out', () => {
        const spend = localSpend(
            [
                { id: 's1', currency: 'USD', rate: '1', total_minor: 1000 },
                { id: 's2', currency: 'ZWG', rate: '26.5', total_minor: 5300 },
                { id: 's3', currency: 'USD', rate: '1', total_minor: 9999 },
            ],
            [{ sale_id: 's1', currency: 'USD', rate: '1', total_minor: 250 }],
            new Set(['s3']),
            'USD',
        );

        expect(spend.inBase).toEqual(money('USD', 950));
        expect(spend.perCurrency).toEqual([
            money('USD', 750),
            money('ZWG', 5300),
        ]);
    });
});

describe('quickAdd (CUS-01, CUS-02)', () => {
    const base = {
        name: '  Rudo Chikwanha ',
        phone: '0771 234 567',
        tin: '',
        vatNumber: '',
        details: true,
        messages: false,
    };

    it('needs a name, a mobile number and consent to keep the details', () => {
        expect(quickAdd({ ...base, name: ' ' }, [])).toEqual({
            errors: { name: 'customers.errors.name' },
        });
        expect(quickAdd({ ...base, phone: '0242 123456' }, [])).toEqual({
            errors: { phone: 'customers.errors.phone' },
        });
        expect(quickAdd({ ...base, details: false }, [])).toEqual({
            errors: { details: 'customers.errors.details' },
        });
    });

    it('checks the TIN and VAT number are digits, and a VAT number needs a TIN', () => {
        expect(
            quickAdd({ ...base, tin: '12345', vatNumber: '' }, [], {
                tin: 10,
                vat_number: 9,
            }),
        ).toEqual({ errors: { tin: 'customers.errors.tin' } });
        expect(
            quickAdd({ ...base, vatNumber: '123456789' }, [], {
                tin: 10,
                vat_number: 9,
            }),
        ).toEqual({ errors: { vat_number: 'customers.errors.vat_needs_tin' } });
    });

    it('points at the customer who already has the number, archived or not', () => {
        const rows = [
            customer('1', 'Rudo C', '+263771234567', {
                archived_at: '2026-12-01T00:00:00Z',
            }),
        ];

        expect(quickAdd(base, rows)).toEqual({
            errors: { phone: 'customers.errors.phone_taken' },
            existing: rows[0],
        });
    });

    it('gives the cleaned details to save', () => {
        expect(quickAdd(base, [])).toEqual({
            customer: {
                name: 'Rudo Chikwanha',
                phone: '+263771234567',
                tin: null,
                vat_number: null,
            },
            messages: false,
        });
    });
});

describe('mayMerge (TKT-02, ADR 0031)', () => {
    it('refuses tickets for two different customers', () => {
        expect(mayMerge(null, null)).toBe(true);
        expect(mayMerge('a', null)).toBe(true);
        expect(mayMerge(null, 'b')).toBe(true);
        expect(mayMerge('a', 'a')).toBe(true);
        expect(mayMerge('a', 'b')).toBe(false);
    });
});

import { money } from '@pos/core';
import { describe, expect, it } from 'vite-plus/test';
import type { CartLine } from '../src/cart/cart';
import { editedLine, keepsApproval } from '../src/cart/draft';

/*
| The line sheet (POS-04, POS-05, POS-10, ADR 0025): quantity, single or
| pack, price override, discount and note make a new line; an override
| keeps the till's price beside it for the audit trail.
*/

const sugar: CartLine = {
    key: 'v:',
    variantId: 'v',
    packId: null,
    name: 'Sugar',
    baseName: 'Sugar',
    unit: 'kg',
    unitPrice: money('USD', 200),
    quantity: '1',
    taxCategory: { code: 'standard', rate: '15.5' },
    kind: 'item',
};
const edits = {
    quantity: '1',
    pack: null,
    price: null,
    discount: undefined,
    note: '',
};

describe('editedLine', () => {
    it('takes a measured quantity and refuses nothing at all', () => {
        expect(
            editedLine(sugar, { ...edits, quantity: '1.25' }, money('USD', 200))
                ?.quantity,
        ).toBe('1.25');
        expect(
            editedLine(sugar, { ...edits, quantity: '0' }, money('USD', 200)),
        ).toBeNull();
    });

    it('switches to a pack with its own key, name and price', () => {
        const line = editedLine(
            sugar,
            { ...edits, pack: { id: 'p10', name: 'Bag of 10' } },
            money('USD', 1900),
        );

        expect(line).toMatchObject({
            key: 'v:p10',
            packId: 'p10',
            name: 'Sugar · Bag of 10',
            unitPrice: money('USD', 1900),
        });
        expect(line?.listPrice).toBeUndefined();
    });

    it('keeps the till price beside an overridden price, and drops it when they agree', () => {
        expect(
            editedLine(
                sugar,
                { ...edits, price: money('USD', 150) },
                money('USD', 200),
            ),
        ).toMatchObject({
            unitPrice: money('USD', 150),
            listPrice: money('USD', 200),
        });
        expect(
            editedLine(
                sugar,
                { ...edits, price: money('USD', 200) },
                money('USD', 200),
            )?.listPrice,
        ).toBeUndefined();
    });

    it('lets a custom amount or a typed open price change without an override', () => {
        const custom: CartLine = {
            ...sugar,
            variantId: null,
            key: 'amt',
            kind: 'custom',
        };

        expect(
            editedLine(custom, { ...edits, price: money('USD', 999) }, null),
        ).toMatchObject({
            unitPrice: money('USD', 999),
        });
        expect(
            editedLine(custom, { ...edits, price: money('USD', 999) }, null)
                ?.listPrice,
        ).toBeUndefined();
    });

    it('carries the discount and note, and drops an empty note', () => {
        const line = editedLine(
            sugar,
            { ...edits, discount: { percent: '10' }, note: ' Gift ' },
            money('USD', 200),
        );

        expect(line).toMatchObject({
            discount: { percent: '10' },
            note: 'Gift',
        });
        expect(
            editedLine(sugar, { ...edits, note: '  ' }, money('USD', 200))
                ?.note,
        ).toBeUndefined();
    });
});

describe('keepsApproval', () => {
    const approved = {
        ...sugar,
        discount: { percent: '20' },
        approvedBy: 'm',
    } as CartLine;

    it('keeps an approval while the price and discount stay as approved', () => {
        expect(
            keepsApproval(approved, { ...approved, quantity: '3', note: 'x' }),
        ).toBe(true);
        expect(
            keepsApproval(approved, {
                ...approved,
                discount: { percent: '25' },
            }),
        ).toBe(false);
        expect(
            keepsApproval(approved, {
                ...approved,
                unitPrice: money('USD', 100),
            }),
        ).toBe(false);
        expect(
            keepsApproval({ ...approved, approvedBy: undefined }, approved),
        ).toBe(false);
    });
});

import { money } from '@pos/core';
import { expect, it } from 'vite-plus/test';
import {
    addLine,
    appendLine,
    changeQuantity,
    isPlain,
    removeLine,
    reprice,
    updateLine,
    type CartLine,
} from '../src/cart/cart';

const bread = {
    key: 'bread:',
    variantId: 'bread',
    packId: null,
    name: 'Bread',
    unit: 'each',
    unitPrice: money('USD', 200),
    taxCategory: { code: 'standard', rate: '15.5' },
    kind: 'item' as const,
};

it('adds one per tap, on the same line', () => {
    const lines = addLine(addLine([], bread), bread);

    expect(lines).toHaveLength(1);
    expect(lines[0]?.quantity).toBe('2');
});

it('keeps a line at another price apart', () => {
    const lines = addLine(addLine([], bread), {
        ...bread,
        unitPrice: money('USD', 250),
    });

    expect(lines).toHaveLength(2);
});

it('steps quantities and removes a line below one', () => {
    let lines: CartLine[] = addLine([], bread);
    lines = changeQuantity(lines, 0, 1);
    expect(lines[0]?.quantity).toBe('2');
    lines = changeQuantity(lines, 0, -1);
    lines = changeQuantity(lines, 0, -1);
    expect(lines).toEqual([]);
});

it('removes a line', () => {
    expect(removeLine(addLine([], bread), 0)).toEqual([]);
});

/*
| Slice 3 (ADR 0025, POS-04, POS-05, POS-10, POS-12): a line with a note,
| a discount or an overridden price is kept apart; a level change reprices
| only lines priced from the catalogue.
*/

it('never adds a tap to a line with a note, a discount or an overridden price', () => {
    const noted = updateLine(addLine([], bread), 0, {
        ...bread,
        quantity: '1',
        note: 'No sugar',
    });
    const lines = addLine(noted, bread);

    expect(isPlain(noted[0] as CartLine)).toBe(false);
    expect(lines).toHaveLength(2);
    expect(lines[1]?.quantity).toBe('1');
});

it('appends a line from the line sheet without merging it', () => {
    expect(
        appendLine(addLine([], bread), { ...bread, quantity: '3' }),
    ).toHaveLength(2);
});

it('reprices catalogue lines at another level and keeps typed prices', () => {
    const lines: CartLine[] = [
        { ...bread, quantity: '2' },
        {
            ...bread,
            key: 'x',
            quantity: '1',
            listPrice: money('USD', 200),
            unitPrice: money('USD', 150),
        },
        {
            ...bread,
            key: 'amt',
            variantId: null,
            kind: 'custom',
            quantity: '1',
            unitPrice: money('USD', 999),
        },
        {
            ...bread,
            key: 'open',
            quantity: '1',
            typedPrice: true,
            unitPrice: money('USD', 777),
        },
        { ...bread, key: 'gone', variantId: 'gone', quantity: '1' },
    ];

    const result = reprice(lines, (line) =>
        line.variantId === 'gone' ? null : money('USD', 180),
    );

    expect(result.map((l) => l.unitPrice.minor)).toEqual([
        180, 150, 999, 777, 200,
    ]);
});

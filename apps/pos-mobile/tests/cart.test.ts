import { money } from '@pos/core';
import { expect, it } from 'vite-plus/test';
import {
    addLine,
    changeQuantity,
    removeLine,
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

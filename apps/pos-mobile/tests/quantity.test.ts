import { expect, it } from 'vite-plus/test';
import {
    allowsFractions,
    asQuantity,
    step,
    totalQuantity,
    typePercent,
    typeQuantity,
} from '../src/quantity';

it('steps whole and measured quantities without floats', () => {
    expect(step('1', 1)).toBe('2');
    expect(step('2', -1)).toBe('1');
    expect(step('1', -1)).toBeNull();
    expect(step('0.25', 1)).toBe('1.25');
    expect(step('1.25', -1)).toBe('0.25');
    expect(step('0.1', 2)).toBe('2.1');
});

it('adds quantities exactly', () => {
    expect(totalQuantity(['0.1', '0.2'])).toBe('0.3');
    expect(totalQuantity(['2', '1.5', '3'])).toBe('6.5');
    expect(totalQuantity([])).toBe('0');
});

it('refuses what is not a quantity', () => {
    expect(() => step('1e3', 1)).toThrow(RangeError);
    expect(() => step('1.2345', 1)).toThrow(RangeError);
});

// ADR 0020: decimals only for measured units; whole numbers for items sold each and for packs.
it('knows which units take decimals', () => {
    expect(allowsFractions('each')).toBe(false);
    expect(['kg', 'g', 'l', 'ml', 'm'].every(allowsFractions)).toBe(true);
});

it('types a quantity on the keypad', () => {
    const type = (keys: string[], decimals: boolean) =>
        keys.reduce((text, key) => typeQuantity(text, key, decimals), '');

    expect(type(['1', '.', '2', '5', '0', '9'], true)).toBe('1.250');
    expect(type(['1', '.', '2'], false)).toBe('12');
    expect(type(['0', '0', '3'], false)).toBe('3');
    expect(type(['.', '5'], true)).toBe('0.5');
    expect(type(['9', '9', '9', '9', '9', '9', '9', '9'], false)).toBe(
        '999999',
    );
    expect(typeQuantity('1.2', 'delete', true)).toBe('1.');
});

it('reads a typed quantity only when it is above zero', () => {
    expect(asQuantity('1.250')).toBe('1.25');
    expect(asQuantity('2.')).toBe('2');
    expect(asQuantity('0')).toBeNull();
    expect(asQuantity('')).toBeNull();
});

it('types a percentage up to 100 with two decimals', () => {
    const type = (keys: string[]) => keys.reduce(typePercent, '');

    expect(type(['1', '2', '.', '5', '5', '5'])).toBe('12.55');
    expect(type(['1', '0', '0'])).toBe('100');
    expect(type(['1', '0', '1'])).toBe('10');
    expect(type(['1', '0', '0', '.'])).toBe('100');
});

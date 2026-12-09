import { expect, it } from 'vite-plus/test';
import { step, totalQuantity } from '../src/quantity';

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

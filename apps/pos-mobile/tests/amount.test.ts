import { describe, expect, it } from 'vite-plus/test';
import { money } from '@pos/core';
import { keypadText, parseAmount, typeKey } from '../src/amount';

/*
| What a cashier types becomes integer minor units, never a float (ADR 0002).
*/

describe('parseAmount', () => {
    it.each([
        ['9.50', 950],
        ['9,5', 950],
        ['10', 1000],
        [' 0.05 ', 5],
        ['123456789.99', 12345678999],
    ])('reads %s as %i minor units', (text, minor) => {
        expect(parseAmount(text, 'USD')).toEqual({ currency: 'USD', minor });
    });

    it.each(['', 'abc', '9.505', '-1', '1e3', '9.5.0'])(
        'refuses %j',
        (text) => {
            expect(parseAmount(text, 'USD')).toBeNull();
        },
    );
});

describe('typeKey', () => {
    const type = (keys: string, currency = 'USD'): string =>
        keys
            .split('')
            .reduce(
                (text, key) =>
                    typeKey(text, key === '<' ? 'delete' : key, currency),
                '',
            );

    it.each([
        ['12.3', '12.3'],
        ['20', '20'],
        ['007', '7'],
        ['.5', '0.5'],
        ['1.2.3', '1.23'],
        ['1.234', '1.23'],
        ['12<', '1'],
        ['1<<', ''],
        ['1234567890', '123456789'],
    ])('typing %j shows %j', (keys, text) => {
        expect(type(keys)).toBe(text);
    });
});

describe('keypadText', () => {
    it('writes an amount as the keypad types it', () => {
        expect(keypadText(money('USD', 1250))).toBe('12.50');
        expect(keypadText(money('USD', 5))).toBe('0.05');
        expect(keypadText(money('USD', 123456789))).toBe('1234567.89');
    });
});

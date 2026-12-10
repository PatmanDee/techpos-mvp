import { describe, expect, it } from 'vite-plus/test';
import { typeKey } from '../src/amount';
import { amountText, padKeys, pressKey } from '../src/keypad';
import { typeQuantity } from '../src/quantity';

/*
| ADR 0025 slice 5: the redesigned keypads. typeKey and typeQuantity are
| unchanged; the "00" key is two "0" presses through them.
*/

const usd = (text: string, key: string): string => typeKey(text, key, 'USD');

describe('padKeys', () => {
    it('ends with the point, 0 and delete when the field takes decimals', () => {
        expect(padKeys(true)).toEqual([
            '1',
            '2',
            '3',
            '4',
            '5',
            '6',
            '7',
            '8',
            '9',
            '.',
            '0',
            'delete',
        ]);
    });

    it('offers 00 instead of the point when it does not', () => {
        expect(padKeys(false).slice(9)).toEqual(['00', '0', 'delete']);
    });
});

describe('pressKey', () => {
    it.each([
        ['12', '00', '1200'],
        ['', '00', '0'],
        ['0', '00', '0'],
        ['12.', '00', '12.00'],
        ['12.5', '00', '12.50'],
        ['12.50', '00', '12.50'],
        ['12', '.', '12.'],
        ['12', '3', '123'],
        ['12', 'delete', '1'],
    ])('%j then %j gives %j', (text, key, next) => {
        expect(pressKey(usd, text, key)).toBe(next);
    });

    it('keeps the 9 digit limit when 00 would cross it', () => {
        expect(pressKey(usd, '12345678', '00')).toBe('123456780');
    });

    it('goes through the field own rule, such as whole-unit quantities', () => {
        const each = (text: string, key: string) =>
            typeQuantity(text, key, false);

        expect(pressKey(each, '3', '00')).toBe('300');
        expect(pressKey(each, '', '00')).toBe('');
        expect(pressKey(each, '3', '.')).toBe('3');
    });
});

describe('amountText', () => {
    it.each([
        ['', '0'],
        ['0', '0'],
        ['12', '12'],
        ['12.', '12.'],
        ['12.3', '12.3'],
    ])('shows %j as %j', (text, shown) => {
        expect(amountText(text)).toBe(shown);
    });
});

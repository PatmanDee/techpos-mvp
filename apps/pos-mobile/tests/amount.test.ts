import { describe, expect, it } from 'vite-plus/test';
import { parseAmount } from '../src/amount';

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

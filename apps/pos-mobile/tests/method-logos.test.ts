import { describe, expect, it } from 'vite-plus/test';
import { methodLogo, METHOD_IMAGES } from '../src/till/method-logos';

/*
| ADR 0025 slice 4: one map from a method to its logo or icon, used by the
| Pay tiles, the tender lines and the Sales rows. Brand logos are PNGs in the
| app; no brand mark is drawn.
*/

describe('methodLogo', () => {
    it('shows the EcoCash logo that ships with the app', () => {
        expect(METHOD_IMAGES).toContain('ecocash');
        expect(methodLogo('ecocash')).toEqual({ image: 'ecocash' });
    });

    it.each([
        ['cash', 'banknote'],
        ['card', 'credit-card'],
        ['bank_transfer', 'landmark'],
        ['onemoney', 'smartphone'],
        ['account', 'book-user'],
        ['store_credit', 'wallet'],
        ['custom', 'circle-dollar-sign'],
        [null, 'circle-dollar-sign'],
    ] as const)('gives %s the %s icon', (key, icon) => {
        expect(methodLogo(key)).toEqual({ icon });
    });

    it('shows a brand logo only once its PNG is in the app', () => {
        expect(methodLogo('card', new Set(['card']))).toEqual({
            image: 'card',
        });
        expect(methodLogo('onemoney', new Set(['onemoney']))).toEqual({
            image: 'onemoney',
        });
        expect(methodLogo('ecocash', new Set())).toEqual({
            icon: 'smartphone',
        });
    });

    it('never gives cash or bank transfer a brand image', () => {
        const everything = new Set(['cash', 'bank_transfer']);

        expect(methodLogo('cash', everything)).toEqual({ icon: 'banknote' });
        expect(methodLogo('bank_transfer', everything)).toEqual({
            icon: 'landmark',
        });
    });
});

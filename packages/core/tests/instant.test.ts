import { describe, expect, it } from 'vite-plus/test';
import { instant } from '../src/rates-in-force';

// Times arrive from PostgreSQL through PowerSync in more than one ISO shape;
// Hermes's Date.parse is not relied on for any of them.
describe('instant', () => {
    it.each([
        ['2026-12-09T06:00:00Z', Date.UTC(2026, 11, 9, 6, 0, 0)],
        ['2026-12-09 06:00:00Z', Date.UTC(2026, 11, 9, 6, 0, 0)],
        ['2026-12-09T06:00:00.123456Z', Date.UTC(2026, 11, 9, 6, 0, 0, 123)],
        ['2026-12-09 08:00:00+02', Date.UTC(2026, 11, 9, 6, 0, 0)],
        ['2026-12-09T08:30:00+02:30', Date.UTC(2026, 11, 9, 6, 0, 0)],
    ])('reads %s', (text, expected) => {
        expect(instant(text)).toBe(expected);
    });

    it('refuses a time without a zone', () => {
        expect(() => instant('2026-12-09 06:00:00')).toThrow(RangeError);
    });
});

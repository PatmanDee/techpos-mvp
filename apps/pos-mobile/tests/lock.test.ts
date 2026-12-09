import { expect, it } from 'vite-plus/test';
import { awayTooLong, idleTooLong } from '../src/lock';

// ADR 0025 section 2.
it('locks after two minutes without a touch', () => {
    expect(idleTooLong(0, 119_999)).toBe(false);
    expect(idleTooLong(0, 120_000)).toBe(true);
});

it('locks after more than 30 seconds in the background', () => {
    expect(awayTooLong(null, 100_000)).toBe(false);
    expect(awayTooLong(0, 30_000)).toBe(false);
    expect(awayTooLong(0, 30_001)).toBe(true);
});

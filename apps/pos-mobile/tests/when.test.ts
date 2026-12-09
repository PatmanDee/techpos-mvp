import { expect, it } from 'vite-plus/test';
import { dayKey, dayLabel, when } from '../src/when';

// ADR 0025 section 8: local, relative times; never ISO strings on screen.
const now = new Date(2026, 11, 9, 16, 30); // Wed 9 Dec 2026, local time

it('shows today and yesterday by name', () => {
    expect(when(new Date(2026, 11, 9, 14, 2), now)).toBe('Today, 14:02');
    expect(when(new Date(2026, 11, 8, 9, 5), now)).toBe('Yesterday, 09:05');
});

it('shows older days with the weekday and date', () => {
    expect(when(new Date(2026, 11, 7, 16, 40), now)).toBe('Mon 7 Dec, 16:40');
    expect(when(new Date(2025, 11, 31, 8, 0), now)).toBe('Wed 31 Dec, 08:00');
});

it('reads the server time with its zone', () => {
    const local = new Date(Date.UTC(2026, 11, 9, 12, 2));

    expect(when('2026-12-09T12:02:00.000000Z', now)).toBe(when(local, now));
});

it('groups by local day', () => {
    expect(dayKey(new Date(2026, 0, 5, 23, 59))).toBe('2026-01-05');
});

it('heads each day of sales', () => {
    expect(dayLabel(new Date(2026, 11, 9, 8, 0), now)).toBe('Today');
    expect(dayLabel(new Date(2026, 11, 8, 8, 0), now)).toBe('Yesterday');
    expect(dayLabel(new Date(2026, 11, 7, 8, 0), now)).toBe('Mon 7 Dec');
});

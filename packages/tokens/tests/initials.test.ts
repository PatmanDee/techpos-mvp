import { expect, it } from 'vite-plus/test';
import { initials } from '../src';

it.each([
    ['Tendai Moyo', 'TM'],
    ['Rudo Chipo Ncube', 'RN'],
    ['rudo', 'RU'],
    ['  Farai  ', 'FA'],
    ['', '?'],
    ['Ñasha Ödegaard', 'ÑÖ'],
])('%s -> %s', (name, expected) => {
    expect(initials(name)).toBe(expected);
});

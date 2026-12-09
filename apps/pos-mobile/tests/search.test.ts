import { expect, it } from 'vite-plus/test';
import {
    ftsQuery,
    likePatterns,
    looksLikeBarcode,
} from '../src/catalogue/search';

it('matches the start of every word typed', () => {
    expect(ftsQuery('Cok 2L')).toBe('"cok"* "2l"*');
    expect(ftsQuery('  ')).toBeNull();
});

it('drops characters that would break the FTS query', () => {
    expect(ftsQuery('"bread" OR (milk*)')).toBe('"bread"* "or"* "milk"*');
});

it('escapes LIKE wildcards in the fallback search', () => {
    expect(likePatterns('50% off_')).toEqual(['%50%', '%off%']);
});

it('treats scanner input as a barcode', () => {
    expect(looksLikeBarcode('6001087340052')).toBe(true);
    expect(looksLikeBarcode('Bread')).toBe(false);
});

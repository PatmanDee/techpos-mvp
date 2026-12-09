/**
 * POS-01: search by name, SKU or barcode as the cashier types. The words
 * become an SQLite FTS5 query where every word must match the start of a
 * word in the name, SKU or barcodes ("cok 2l" finds "Coke 2L").
 */
export function ftsQuery(text: string): string | null {
    const words = text
        .toLowerCase()
        .split(/[^\p{L}\p{N}]+/u)
        .filter((word) => word.length > 0)
        .slice(0, 8);

    return words.length === 0
        ? null
        : words.map((word) => `"${word}"*`).join(' ');
}

/**
 * The same words for the fallback LIKE search when FTS5 is missing. Words
 * are letters and digits only, so they hold no LIKE wildcard.
 */
export function likePatterns(text: string): string[] {
    return text
        .toLowerCase()
        .split(/[^\p{L}\p{N}]+/u)
        .filter((word) => word.length > 0)
        .slice(0, 8)
        .map((word) => `%${word}%`);
}

/**
 * What a scanner types: digits only, EAN-8 to GTIN-14 and in-store codes.
 * An exact match adds the item straight to the cart.
 */
export function looksLikeBarcode(text: string): boolean {
    return /^\d{4,14}$/.test(text.trim());
}

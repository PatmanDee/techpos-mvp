import type { Catalogue, Product, Variant } from '../catalogue/build';

/**
 * POS-02 (ADR 0025 slice 7): what a keyboard-wedge, Bluetooth or USB
 * scanner, a terminal's built-in scanner or the camera reads, turned into
 * a cart action from the synced catalogue. Pure, so it is tested on Node.
 */

/** The longest code taken: GS1-128 element strings fit; more is noise. */
const MAX_CODE = 48;

/**
 * A code as the till looks it up: the Enter, Tab, spaces and other control
 * characters a scanner adds are dropped. Null for nothing or for noise.
 */
export function cleanScan(raw: string): string | null {
    // eslint-disable-next-line no-control-regex
    const code = raw.replace(/[\u0000-\u001f\u007f]/g, '').trim();

    return code === '' || code.length > MAX_CODE ? null : code;
}

/**
 * Scanners end each code with Enter (sometimes Tab). Splits what the
 * hidden input holds into finished codes and the part still arriving.
 */
export function splitScans(text: string): { codes: string[]; rest: string } {
    const parts = text.split(/[\r\n\t]/);
    const rest = parts.pop() ?? '';

    return {
        codes: parts.flatMap((part) => cleanScan(part) ?? []),
        rest,
    };
}

/**
 * The forms of one code to look up. A UPC-A label (12 digits) is the same
 * product as its EAN-13 form with a leading 0, and shops key either.
 */
export function barcodeCandidates(code: string): string[] {
    if (/^\d{12}$/.test(code)) {
        return [code, `0${code}`];
    }

    if (/^0\d{12}$/.test(code)) {
        return [code, code.slice(1)];
    }

    return [code];
}

/** What the local database found for a code. */
export type ScanHits = {
    /** Barcode rows for any of the code's forms. */
    barcodes: readonly { variantId: string; packId: string | null }[];
    /** Variants whose SKU is exactly the code (when no barcode matched). */
    skus: readonly string[];
};

export type ScanOption = {
    product: Product;
    variant: Variant;
    packId: string | null;
};

export type ScanResult =
    | ({ kind: 'add' } & ScanOption)
    /** An open-price item (PRD-06): the cashier types the price. */
    | { kind: 'price'; product: Product; variant: Variant }
    /** More than one match on this till (a barcode moving in a sync). */
    | { kind: 'choose'; code: string; options: ScanOption[] }
    | { kind: 'notForSale'; code: string }
    | { kind: 'unknown'; code: string };

export function resolveScan(
    code: string,
    hits: ScanHits,
    catalogue: Catalogue,
): ScanResult {
    const found =
        hits.barcodes.length > 0
            ? hits.barcodes
            : hits.skus.map((variantId) => ({ variantId, packId: null }));

    if (found.length === 0) {
        return { kind: 'unknown', code };
    }

    const seen = new Set<string>();
    const options: ScanOption[] = [];

    for (const hit of found) {
        const key = `${hit.variantId}:${hit.packId ?? ''}`;
        const variant = catalogue.variants.get(hit.variantId);
        const product =
            variant === undefined
                ? undefined
                : catalogue.byId.get(variant.productId);
        // A pack the till does not sell is never swapped for a single: that
        // would charge one unit for six.
        const packOk = hit.packId === null || catalogue.packs.has(hit.packId);

        if (
            seen.has(key) ||
            variant === undefined ||
            product === undefined ||
            !packOk
        ) {
            continue;
        }

        seen.add(key);
        options.push({ product, variant, packId: hit.packId });
    }

    const [only, ...others] = options;

    if (only === undefined) {
        return { kind: 'notForSale', code };
    }

    if (others.length > 0) {
        return { kind: 'choose', code, options };
    }

    return only.variant.openPrice
        ? { kind: 'price', product: only.product, variant: only.variant }
        : { kind: 'add', ...only };
}

/**
 * The camera reads a code many times a second while it is in view. Takes a
 * code once, then ignores it until it has been out of view for the window;
 * a different code is taken at once. Scanning the same item twice means
 * moving it away and back.
 */
export function repeatGuard(
    windowMs: number,
): (code: string, now: number) => boolean {
    let last: string | null = null;
    let seenAt = -Infinity;

    return (code, now) => {
        const repeat = code === last && now - seenAt < windowMs;
        last = code;
        seenAt = now;

        return !repeat;
    };
}

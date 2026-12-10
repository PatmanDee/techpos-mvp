import type { Discount, Money, TaxCategory } from '@pos/core';
import { step } from '../quantity';

/**
 * The cart being rung up (POS-04, POS-05, POS-06, POS-10). Each line keeps
 * the price it was added at; totals always come from @pos/core's
 * calculateCart. Pure, so tested on Node.
 */
export type CartLine = {
    /** Variant and pack (or a custom amount's own id). */
    key: string;
    variantId: string | null;
    packId: string | null;
    name: string;
    /** The name without the pack, so the line sheet can switch packs. */
    baseName?: string;
    unit: string;
    unitPrice: Money;
    quantity: string;
    taxCategory: TaxCategory;
    /** A catalogue item, or a custom amount keyed with "+ Amount" (POS-06). */
    kind: 'item' | 'custom';
    /** Typed at the till for an open-price item (PRD-06); a level change keeps it. */
    typedPrice?: boolean;
    note?: string;
    /** POS-05: a percentage or an amount in the sale currency. */
    discount?: Discount;
    /** POS-10: the till's own price, kept when the cashier overrides it. */
    listPrice?: Money;
    /** Who approved an override or a discount above the cashier's limit. */
    approvedBy?: string;
};

export function lineKey(variantId: string, packId: string | null): string {
    return `${variantId}:${packId ?? ''}`;
}

/** A line nothing was done to, so another tap may add to it. */
export function isPlain(line: CartLine): boolean {
    return (
        line.kind === 'item' &&
        (line.note ?? '') === '' &&
        line.discount === undefined &&
        line.listPrice === undefined
    );
}

/** Tapping a tile adds one; the same item again adds to its plain line. */
export function addLine(
    lines: readonly CartLine[],
    line: Omit<CartLine, 'quantity'> & { quantity?: string },
): CartLine[] {
    const existing = lines.find(
        (l) =>
            isPlain(l) &&
            l.key === line.key &&
            l.unitPrice.minor === line.unitPrice.minor,
    );

    if (existing === undefined) {
        return [...lines, { ...line, quantity: line.quantity ?? '1' }];
    }

    return lines.map((l) =>
        l === existing
            ? { ...l, quantity: step(l.quantity, 1) ?? l.quantity }
            : l,
    );
}

/** A line made in the line sheet (a long-pressed tile): never merged. */
export function appendLine(
    lines: readonly CartLine[],
    line: CartLine,
): CartLine[] {
    return [...lines, line];
}

/** The line sheet's changes to one line. */
export function updateLine(
    lines: readonly CartLine[],
    index: number,
    line: CartLine,
): CartLine[] {
    return lines.map((l, i) => (i === index ? line : l));
}

/** The − / + steppers; below one unit the line is removed. */
export function changeQuantity(
    lines: readonly CartLine[],
    index: number,
    by: number,
): CartLine[] {
    return lines.flatMap((line, i) => {
        if (i !== index) {
            return [line];
        }

        const next = step(line.quantity, by);

        return next === null ? [] : [{ ...line, quantity: next }];
    });
}

export function removeLine(
    lines: readonly CartLine[],
    index: number,
): CartLine[] {
    return lines.filter((_, i) => i !== index);
}

/**
 * POS-12: the lines at another price level. Only catalogue prices change:
 * a custom amount, a typed open price and an overridden price stay, and so
 * does a line the level cannot price (priceOf gives null).
 */
export function reprice(
    lines: readonly CartLine[],
    priceOf: (line: CartLine) => Money | null,
): CartLine[] {
    return lines.map((line) => {
        if (
            line.kind !== 'item' ||
            line.typedPrice === true ||
            line.listPrice !== undefined
        ) {
            return line;
        }

        const price = priceOf(line);

        return price === null ? line : { ...line, unitPrice: price };
    });
}

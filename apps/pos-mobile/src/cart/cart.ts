import type { Money, TaxCategory } from '@pos/core';
import { step } from '../quantity';

/**
 * The cart being rung up (POS-04). Each line keeps the price it was added
 * at; totals always come from @pos/core's calculateCart. Pure, so tested on
 * Node.
 */
export type CartLine = {
    /** Variant and pack (or a custom amount's own id). */
    key: string;
    variantId: string | null;
    packId: string | null;
    name: string;
    unit: string;
    unitPrice: Money;
    quantity: string;
    taxCategory: TaxCategory;
};

export function lineKey(variantId: string, packId: string | null): string {
    return `${variantId}:${packId ?? ''}`;
}

/** Tapping a tile adds one; the same item again adds to its line. */
export function addLine(
    lines: readonly CartLine[],
    line: Omit<CartLine, 'quantity'> & { quantity?: string },
): CartLine[] {
    const existing = lines.find(
        (l) => l.key === line.key && l.unitPrice.minor === line.unitPrice.minor,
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

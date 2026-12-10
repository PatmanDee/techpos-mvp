import type { Discount, Money } from '@pos/core';
import { asQuantity } from '../quantity';
import { lineKey, type CartLine } from './cart';

/**
 * The line sheet's edits as a cart line (POS-04, POS-05, POS-10, ADR
 * 0025). No arithmetic: prices come from tillPrice, totals from the
 * kernel. Pure, so tested on Node.
 */
export type LineEdits = {
    /** As typed on the keypad. */
    quantity: string;
    pack: { id: string; name: string } | null;
    /** A typed price, or null for the till's own price. */
    price: Money | null;
    discount: Discount | undefined;
    note: string;
};

/**
 * @param catalogue The till price for the chosen single or pack at the
 *     cart's level; null for a custom amount or a typed open price.
 */
export function editedLine(
    original: CartLine,
    edits: LineEdits,
    catalogue: Money | null,
): CartLine | null {
    const quantity = asQuantity(edits.quantity);

    if (quantity === null) {
        return null;
    }

    const packId = edits.pack?.id ?? null;
    const baseName = original.baseName ?? original.name;
    const typed = original.kind === 'custom' || original.typedPrice === true;
    const tillPrice = typed
        ? null
        : (catalogue ?? original.listPrice ?? original.unitPrice);
    const overridden =
        tillPrice !== null &&
        edits.price !== null &&
        edits.price.minor !== tillPrice.minor;
    const note = edits.note.trim();
    const {
        discount: _discount,
        note: _note,
        listPrice: _listPrice,
        approvedBy: _approvedBy,
        ...rest
    } = original;

    return {
        ...rest,
        key:
            original.variantId === null
                ? original.key
                : lineKey(original.variantId, packId),
        packId,
        name: [baseName, edits.pack?.name].filter(Boolean).join(' · '),
        baseName,
        quantity,
        unitPrice:
            tillPrice === null
                ? (edits.price ?? original.unitPrice)
                : overridden && edits.price !== null
                  ? edits.price
                  : tillPrice,
        ...(overridden && tillPrice !== null ? { listPrice: tillPrice } : {}),
        ...(edits.discount === undefined ? {} : { discount: edits.discount }),
        ...(note === '' ? {} : { note }),
        ...(original.approvedBy === undefined
            ? {}
            : { approvedBy: original.approvedBy }),
    };
}

/** An approval stands while the price and discount stay as approved. */
export function keepsApproval(approved: CartLine, edited: CartLine): boolean {
    return (
        approved.approvedBy !== undefined &&
        edited.unitPrice.minor === approved.unitPrice.minor &&
        edited.listPrice?.minor === approved.listPrice?.minor &&
        JSON.stringify(edited.discount ?? null) ===
            JSON.stringify(approved.discount ?? null)
    );
}

import { isPlain, type CartLine } from '../cart/cart';
import type { CartDiscount } from '../cart/CartProvider';
import { allowsFractions, textOf, thousandths } from '../quantity';
import type { TicketSnapshot } from './tickets';
import { mayMerge } from '../customers/customers';

/**
 * TKT-02 (ADR 0030 part 6b, ADR 0025 slice 13): merging one open ticket's
 * cart into another, and splitting lines or part quantities off a cart.
 * Quantities are exact decimals (src/quantity.ts); no money is worked out
 * here, and a fixed discount is never shared out between tickets, so no
 * money rule is needed. Pure, so tested on Node.
 */

export type MergeResult =
    | { snapshot: TicketSnapshot }
    /**
     * level: the tickets are at different price levels; discount: their cart
     * discounts differ; customer: they are for different customers (ADR 0031).
     */
    | { problem: 'level' | 'discount' | 'customer' };

/** A plain line of the same item, price and VAT that the other may join. */
function sameItem(a: CartLine, b: CartLine): boolean {
    return (
        isPlain(a) &&
        isPlain(b) &&
        a.key === b.key &&
        a.unitPrice.minor === b.unitPrice.minor &&
        a.unitPrice.currency === b.unitPrice.currency &&
        a.taxCategory.code === b.taxCategory.code &&
        a.taxCategory.rate === b.taxCategory.rate
    );
}

/**
 * Both carts have the same cart discount: none, or the same percentage.
 * A percentage from one ticket would otherwise cover the other's goods,
 * and two fixed amounts would have to be added up.
 */
function sameCartDiscount(
    a: CartDiscount | null,
    b: CartDiscount | null,
): boolean {
    if (a === null || b === null) {
        return a === b;
    }

    return (
        'percent' in a.discount &&
        'percent' in b.discount &&
        a.discount.percent === b.discount.percent
    );
}

/**
 * The cart with another ticket's lines added (that ticket already repriced
 * for this till by reopenTicket). Plain lines of the same item and price
 * are combined, as tapping the tile again would; every other line is added
 * as it is, with its note, discount, override and approval. The cart keeps
 * its own cart discount and level, so both tickets must be at the same
 * level with the same cart discount.
 */
export function mergeTickets(
    into: TicketSnapshot,
    added: TicketSnapshot,
): MergeResult {
    if (!mayMerge(into.customerId ?? null, added.customerId ?? null)) {
        return { problem: 'customer' };
    }

    if (into.level !== added.level) {
        return { problem: 'level' };
    }

    if (!sameCartDiscount(into.cartDiscount, added.cartDiscount)) {
        return { problem: 'discount' };
    }

    const lines = [...into.lines];

    for (const line of added.lines) {
        const index = lines.findIndex((l) => sameItem(l, line));
        const existing = index === -1 ? undefined : lines[index];

        if (existing === undefined) {
            lines.push(line);
        } else {
            lines[index] = {
                ...existing,
                quantity: textOf(
                    thousandths(existing.quantity) + thousandths(line.quantity),
                ),
            };
        }
    }

    const customerId = into.customerId ?? added.customerId;

    return {
        snapshot:
            customerId === undefined || customerId === null
                ? { ...into, lines }
                : { ...into, lines, customerId },
    };
}

export type SplitResult =
    | {
          keep: TicketSnapshot;
          moved: TicketSnapshot;
          /** A fixed cart discount stayed on the ticket that keeps the rest. */
          discountStays: boolean;
      }
    | {
          /**
           * nothing: no line moves; everything: no line is left; fixed: part
           * of a line with a fixed discount; quantity: more than the line
           * has, a fraction of an item sold each, or the wrong count.
           */
          problem: 'nothing' | 'everything' | 'fixed' | 'quantity';
      };

/**
 * Splits a cart in two: `moving` holds, for each line, the quantity that
 * moves to the new ticket ('0' for none). A line moved whole goes as it
 * is; part of a line leaves both parts with the same price, percentage
 * discount, override and approval. A line with a fixed discount moves
 * whole or not at all. A percentage cart discount and the price level go
 * to both; a fixed cart discount stays with the lines left behind.
 */
export function splitTicket(
    snapshot: TicketSnapshot,
    moving: readonly string[],
): SplitResult {
    if (moving.length !== snapshot.lines.length) {
        return { problem: 'quantity' };
    }

    const keep: CartLine[] = [];
    const moved: CartLine[] = [];

    for (const [i, line] of snapshot.lines.entries()) {
        let move: bigint;

        try {
            move = thousandths(moving[i] ?? '');
        } catch {
            return { problem: 'quantity' };
        }

        const has = thousandths(line.quantity);

        if (
            move > has ||
            (!allowsFractions(line.unit) && move % 1000n !== 0n)
        ) {
            return { problem: 'quantity' };
        }

        if (move === 0n) {
            keep.push(line);
        } else if (move === has) {
            moved.push(line);
        } else if (line.discount !== undefined && 'fixed' in line.discount) {
            return { problem: 'fixed' };
        } else {
            keep.push({ ...line, quantity: textOf(has - move) });
            moved.push({ ...line, quantity: textOf(move) });
        }
    }

    if (moved.length === 0) {
        return { problem: 'nothing' };
    }

    if (keep.length === 0) {
        return { problem: 'everything' };
    }

    const fixed =
        snapshot.cartDiscount !== null &&
        'fixed' in snapshot.cartDiscount.discount;

    return {
        keep: { ...snapshot, lines: keep },
        moved: {
            ...snapshot,
            lines: moved,
            cartDiscount: fixed ? null : snapshot.cartDiscount,
        },
        discountStays: fixed,
    };
}

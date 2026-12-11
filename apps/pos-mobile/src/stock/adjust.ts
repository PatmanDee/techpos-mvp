import type { MessageKey } from '../i18n';
import { allowsFractions, asQuantity } from '../quantity';

/**
 * INV-03, ADR 0027 part 8: adjusting one item on the till. A till only
 * adds or removes; "set the count to" stays in the back office. The
 * reasons each way are App\Domain\Stock\AdjustmentReason's. Pure, so
 * tested on Node.
 */
export type Direction = 'add' | 'remove';

export type Reason =
    | 'opening'
    | 'damaged'
    | 'expired'
    | 'theft'
    | 'own_use'
    | 'correction'
    | 'other';

const ADD: Reason[] = ['opening', 'correction', 'other'];
const REMOVE: Reason[] = [
    'damaged',
    'expired',
    'theft',
    'own_use',
    'correction',
    'other',
];

export function reasonsFor(direction: Direction): Reason[] {
    return direction === 'add' ? ADD : REMOVE;
}

/** What stops the adjustment being saved, or null when it may be. */
export function adjustmentProblem(input: {
    direction: Direction;
    reason: string | null;
    quantity: string;
    unit: string;
    note: string;
}): MessageKey | null {
    if (
        input.reason === null ||
        !reasonsFor(input.direction).includes(input.reason as Reason)
    ) {
        return 'stock.adjust.chooseReason';
    }

    const quantity = asQuantity(input.quantity);

    if (quantity === null) {
        return 'stock.adjust.quantity';
    }

    if (!allowsFractions(input.unit) && quantity.includes('.')) {
        return 'stock.adjust.whole';
    }

    if (input.reason === 'other' && input.note.trim() === '') {
        return 'stock.adjust.noteNeeded';
    }

    return null;
}

/** The change as stored: below zero takes stock out. */
export function signedQuantity(direction: Direction, quantity: string): string {
    return direction === 'remove' ? `-${quantity}` : quantity;
}

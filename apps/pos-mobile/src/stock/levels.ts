import { thousandths } from '../quantity';

/**
 * Stock levels on the till (INV-01, ADR 0027 part 8): the level synced
 * from the server for this till's own shop, less what this till has done
 * that the server has not stored yet. PowerSync applies a download only
 * once the server has this till's uploads, so a sale is never counted
 * twice. Quantities are signed thousandths (bigint), never floats. Pure,
 * so tested on Node.
 */

const SIGNED = /^(-?)(\d+(?:\.\d{1,3})?)$/;

/** "-2.000" -> -2000n. Throws for anything that is not a decimal quantity. */
export function signedThousandths(quantity: string): bigint {
    const match = SIGNED.exec(quantity);

    if (match === null) {
        throw new RangeError(`[${quantity}] is not a quantity.`);
    }

    const value = thousandths(match[2] ?? '');

    return match[1] === '-' ? -value : value;
}

/** -250n -> "-0.25": a level as people read it. */
export function quantityText(value: bigint): string {
    const negative = value < 0n;
    const abs = negative ? -value : value;
    const whole = abs / 1000n;
    const fraction = (abs % 1000n)
        .toString()
        .padStart(3, '0')
        .replace(/0+$/, '');
    const text = fraction === '' ? whole.toString() : `${whole}.${fraction}`;

    return negative && abs !== 0n ? `-${text}` : text;
}

/**
 * Base units of a quantity sold by the pack: quantity × units per pack,
 * rounded half up to 3 places, as App\Domain\Stock\StockLedger stores it.
 */
export function unitsOf(quantity: string, packFactor: string | null): bigint {
    const q = thousandths(quantity);

    if (packFactor === null || packFactor === '') {
        return q;
    }

    // Thousandths × thousandths = millionths; back to thousandths, half up.
    const millionths = q * thousandths(packFactor);

    return (millionths + 500n) / 1000n;
}

/** A row this till wrote that the server has not stored yet. */
export type PendingRow = {
    kind: 'sale' | 'refund' | 'void' | 'adjustment';
    variant_id: string | null;
    quantity: string;
    pack_factor: string | null;
};

/**
 * What one waiting row does to stock: a sale takes its units out, a
 * restocked refund line and a void put them back, an adjustment moves by
 * its signed quantity.
 */
export function pendingChange(row: PendingRow): bigint {
    switch (row.kind) {
        case 'sale':
            return -unitsOf(row.quantity, row.pack_factor);
        case 'refund':
        case 'void':
            return unitsOf(row.quantity, row.pack_factor);
        case 'adjustment':
            return signedThousandths(row.quantity);
    }
}

/** Each variant's level on this till: synced, then this till's waiting rows. */
export function tillLevels(
    synced: readonly { variant_id: string; quantity: string }[],
    pending: readonly PendingRow[],
): Map<string, bigint> {
    const levels = new Map<string, bigint>();

    for (const row of synced) {
        levels.set(row.variant_id, signedThousandths(row.quantity));
    }

    for (const row of pending) {
        if (row.variant_id === null) {
            continue;
        }

        levels.set(
            row.variant_id,
            (levels.get(row.variant_id) ?? 0n) + pendingChange(row),
        );
    }

    return levels;
}

export type StockStatus = 'below' | 'out' | 'low' | 'ok';

/**
 * INV-06, as the back office reports it: below zero under 0; out at 0 or
 * with no movement in the shop yet; low at or below the variant's level.
 */
export function stockStatus(
    level: bigint | undefined,
    lowStockAt: string | null,
): StockStatus {
    if (level === undefined || level === 0n) {
        return 'out';
    }

    if (level < 0n) {
        return 'below';
    }

    return lowStockAt !== null && level <= signedThousandths(lowStockAt)
        ? 'low'
        : 'ok';
}

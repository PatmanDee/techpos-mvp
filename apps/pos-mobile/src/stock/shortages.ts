import { unitsOf } from './levels';

/**
 * POS-09, ADR 0027 part 8: before Charge, items the cart would take below
 * zero on this till's levels, and what the owner's setting says to do
 * about them. The server never refuses a sale; this is the till's check.
 * Pure, so tested on Node.
 */
export type NegativeStockMode = 'allow' | 'warn' | 'block';

/** The synced setting; an unknown or missing value warns, the default. */
export function negativeStockMode(
    value: string | null | undefined,
): NegativeStockMode {
    return value === 'allow' || value === 'block' ? value : 'warn';
}

export type StockLine = {
    variantId: string | null;
    packFactor: string | null;
    quantity: string;
};

export type Shortage = {
    variantId: string;
    name: string;
    /** Base units the cart takes, in thousandths. */
    needed: bigint;
    /** The till's level now, in thousandths (0 when never stocked here). */
    inStock: bigint;
};

/**
 * Each stock-keeping item whose lines together need more than the till
 * holds. Custom amounts, services and items the till does not know are
 * left out.
 */
export function shortages(
    lines: readonly StockLine[],
    variants: ReadonlyMap<string, { name: string; trackStock: boolean }>,
    levels: ReadonlyMap<string, bigint>,
): Shortage[] {
    const needed = new Map<string, bigint>();

    for (const line of lines) {
        if (line.variantId === null) {
            continue;
        }

        needed.set(
            line.variantId,
            (needed.get(line.variantId) ?? 0n) +
                unitsOf(line.quantity, line.packFactor),
        );
    }

    return [...needed].flatMap(([variantId, units]) => {
        const variant = variants.get(variantId);
        const inStock = levels.get(variantId) ?? 0n;

        return variant === undefined ||
            !variant.trackStock ||
            inStock - units >= 0n
            ? []
            : [{ variantId, name: variant.name, needed: units, inStock }];
    });
}

/**
 * What Charge does: go on, warn (the cashier may sell anyway) or block.
 * Until the till has levels to go by (the Inventory module and a first
 * sync), every sale goes on.
 */
export function stockCheck(
    mode: NegativeStockMode,
    short: readonly Shortage[],
    ready: boolean,
): 'go' | 'warn' | 'block' {
    if (!ready || mode === 'allow' || short.length === 0) {
        return 'go';
    }

    return mode;
}

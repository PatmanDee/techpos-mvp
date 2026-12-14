import type { ScanHits } from '../scan/resolve';
import { thousandths } from '../quantity';

/**
 * CNT-02 (ADR 0029 part 4b): a scan while counting adds to "your count".
 * Uses the same lookup as Sell (barcode, its UPC-A or EAN-13 twin, then an
 * exact SKU), but counting is not selling: a pack barcode adds the pack's
 * units whether or not the till sells that pack, and an open-price item is
 * counted like any other. Pure, so tested on Node.
 */
export type CountScan =
    /** Add this many thousandths of a base unit. */
    | {
          kind: 'add';
          variantId: string;
          units: bigint;
          packFactor: string | null;
      }
    /** More than one item: the list shows the matches to tap. */
    | { kind: 'choose'; code: string; variantIds: string[] }
    /** Known to the till, but it keeps no stock. */
    | { kind: 'notStocked'; code: string }
    | { kind: 'unknown'; code: string };

export function resolveCountScan(
    code: string,
    hits: ScanHits,
    items: ReadonlyMap<string, { trackStock: boolean }>,
    packFactors: ReadonlyMap<string, string>,
): CountScan {
    const found =
        hits.barcodes.length > 0
            ? hits.barcodes
            : hits.skus.map((variantId) => ({ variantId, packId: null }));
    const options = new Map<string, string | null>();
    let notStocked = false;

    for (const hit of found) {
        const item = items.get(hit.variantId);
        const factor =
            hit.packId === null
                ? null
                : (packFactors.get(hit.packId) ?? undefined);

        if (item === undefined || factor === undefined) {
            continue;
        }

        if (!item.trackStock) {
            notStocked = true;

            continue;
        }

        if (!options.has(hit.variantId)) {
            options.set(hit.variantId, factor);
        }
    }

    const ids = [...options.keys()];
    const [only] = ids;

    if (only === undefined) {
        return notStocked
            ? { kind: 'notStocked', code }
            : { kind: 'unknown', code };
    }

    if (ids.length > 1) {
        return { kind: 'choose', code, variantIds: ids };
    }

    const packFactor = options.get(only) ?? null;

    return {
        kind: 'add',
        variantId: only,
        units: packFactor === null ? 1000n : thousandths(packFactor),
        packFactor,
    };
}

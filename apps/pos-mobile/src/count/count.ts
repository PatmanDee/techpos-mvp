import type { MessageKey } from '../i18n';
import { allowsFractions, thousandths } from '../quantity';
import { signedThousandths } from '../stock/levels';

/**
 * Stage 5 slice 4b, ADR 0029 part 4b (CNT-02, CNT-03, CNT-04): counting
 * stock on the till. Entries add up across people within an item's current
 * round; "your count" is the signed-in person's share, changed by saving
 * the difference. Quantities are exact thousandths (never floats). Pure, so
 * tested on Node.
 */

/** A count as the till holds it: this shop's, counting or in review. */
export type CountRow = {
    id: string;
    number: number;
    kind: string;
    blind: number | boolean | null;
    status: string;
    note: string | null;
    started_at: string | null;
};

export type CountItemRow = {
    count_id: string;
    variant_id: string;
    round: number;
    added_during_count: number | boolean | null;
};

export type CountEntryRow = {
    count_id: string;
    variant_id: string;
    round: number;
    quantity: string;
    membership_id: string | null;
    flag: string | null;
    /** Null until the server's copy comes back: still to upload. */
    created_at: string | null;
};

/** CNT-000012, as the back office shows it. */
export function countLabel(number: number): string {
    return `CNT-${String(number).padStart(6, '0')}`;
}

/** Counting first, then in review; oldest first within each. */
export function openCounts<T extends Pick<CountRow, 'status' | 'number'>>(
    counts: readonly T[],
): T[] {
    const rank = (status: string): number =>
        status === 'counting' ? 0 : status === 'review' ? 1 : 2;

    return counts
        .filter((c) => rank(c.status) < 2)
        .sort((a, b) => rank(a.status) - rank(b.status) || a.number - b.number);
}

export function isBlind(count: Pick<CountRow, 'blind'>): boolean {
    return count.blind === true || count.blind === 1;
}

/** One item of a count on the till. */
export type CountLine = {
    variantId: string;
    round: number;
    /** Not in the count when it started, or added on this till offline. */
    added: boolean;
    /** Everyone's entries in the round; null while nobody has counted it. */
    total: bigint | null;
    /** The signed-in person's entries in the round; null if none. */
    mine: bigint | null;
    /** Entries for it still to upload from this till. */
    waiting: number;
};

/**
 * The items of one count with everyone's total and the person's own count.
 * Only entries of the item's current round without a flag count, as on the
 * server. An item this till counted outside the list (not yet on the
 * server's list) shows as added, in round 1.
 */
export function countLines(
    countId: string,
    items: readonly CountItemRow[],
    entries: readonly CountEntryRow[],
    membershipId: string | null,
): Map<string, CountLine> {
    const lines = new Map<string, CountLine>();

    for (const item of items) {
        if (item.count_id === countId) {
            lines.set(item.variant_id, {
                variantId: item.variant_id,
                round: Number(item.round),
                added:
                    item.added_during_count === true ||
                    item.added_during_count === 1,
                total: null,
                mine: null,
                waiting: 0,
            });
        }
    }

    for (const entry of entries) {
        if (entry.count_id !== countId || entry.flag !== null) {
            continue;
        }

        let line = lines.get(entry.variant_id);

        if (line === undefined) {
            line = {
                variantId: entry.variant_id,
                round: 1,
                added: true,
                total: null,
                mine: null,
                waiting: 0,
            };
            lines.set(entry.variant_id, line);
        }

        if (Number(entry.round) !== line.round) {
            continue;
        }

        let quantity: bigint;

        try {
            quantity = signedThousandths(entry.quantity);
        } catch {
            continue;
        }

        line.total = (line.total ?? 0n) + quantity;

        if (membershipId !== null && entry.membership_id === membershipId) {
            line.mine = (line.mine ?? 0n) + quantity;
        }

        if (entry.created_at === null) {
            line.waiting += 1;
        }
    }

    return lines;
}

export type CountFilter = 'all' | 'todo' | 'done';

/** How far the count has got: items counted by anyone, of the total. */
export function progress(lines: Iterable<CountLine>): {
    counted: number;
    total: number;
} {
    let counted = 0;
    let total = 0;

    for (const line of lines) {
        total += 1;

        if (line.total !== null) {
            counted += 1;
        }
    }

    return { counted, total };
}

export type Named = { id: string; name: string; sku: string };

/**
 * The list on screen: filtered by counted or not and by name or SKU (or
 * the variants a barcode matched), in name order.
 */
export function countList<T extends Named>(
    lines: ReadonlyMap<string, CountLine>,
    items: ReadonlyMap<string, T>,
    query: string,
    filter: CountFilter,
    barcodeMatches: ReadonlySet<string> = new Set(),
): { line: CountLine; item: T }[] {
    const words = query.trim().toLowerCase();
    const rows: { line: CountLine; item: T }[] = [];

    for (const line of lines.values()) {
        const item = items.get(line.variantId);

        if (item === undefined) {
            continue;
        }

        if (filter === 'todo' && line.total !== null) {
            continue;
        }

        if (filter === 'done' && line.total === null) {
            continue;
        }

        if (
            barcodeMatches.size > 0
                ? !barcodeMatches.has(item.id)
                : words !== '' &&
                  !item.name.toLowerCase().includes(words) &&
                  !item.sku.toLowerCase().includes(words)
        ) {
            continue;
        }

        rows.push({ line, item });
    }

    return rows.sort((a, b) => a.item.name.localeCompare(b.item.name));
}

/**
 * The entry that makes "your count" the number typed: the difference, so
 * other people's entries stay. A first count of zero is saved ("none
 * here"); setting the same number again saves nothing (null).
 */
export function entryToSet(mine: bigint | null, target: bigint): bigint | null {
    if (mine === null) {
        return target;
    }

    const change = target - mine;

    return change === 0n ? null : change;
}

/** A signed quantity as the server takes it: "-2", "0.25". */
export function entryText(value: bigint): string {
    const sign = value < 0n ? '-' : '';
    const abs = value < 0n ? -value : value;
    const whole = abs / 1000n;
    const fraction = (abs % 1000n)
        .toString()
        .padStart(3, '0')
        .replace(/0+$/, '');

    return `${sign}${fraction === '' ? whole : `${whole}.${fraction}`}`;
}

export type CountMode = 'add' | 'set';

/**
 * What is wrong with a typed amount, or null. "Add" needs more than zero;
 * "Set my count to" takes zero. Whole numbers for items sold each.
 */
export function countProblem(
    text: string,
    unit: string,
    mode: CountMode,
): MessageKey | null {
    const clean = text.endsWith('.') ? text.slice(0, -1) : text;
    let value: bigint;

    try {
        value = thousandths(clean);
    } catch {
        return 'count.problem.quantity';
    }

    if (mode === 'add' && value === 0n) {
        return 'count.problem.quantity';
    }

    if (!allowsFractions(unit) && value % 1000n !== 0n) {
        return 'count.problem.whole';
    }

    return null;
}

/**
 * The Count tab shows only while it may be used: the flag and the
 * Inventory module are on, the person may count stock, and the shop has a
 * count being counted or reviewed.
 */
export function countTabOn(facts: {
    flag: boolean;
    inventory: boolean;
    mayCount: boolean;
    openCounts: number;
}): boolean {
    return (
        facts.flag && facts.inventory && facts.mayCount && facts.openCounts > 0
    );
}

/**
 * CNT-04 on the till: while a blind count is open, people who may not
 * adjust stock do not see the levels of the items in it (on the Stock tab
 * or the cart). Returns the variants to hide.
 */
export function hiddenLevels(
    counts: readonly Pick<CountRow, 'id' | 'blind' | 'status'>[],
    items: readonly Pick<CountItemRow, 'count_id' | 'variant_id'>[],
    seesBlind: boolean,
): Set<string> {
    if (seesBlind) {
        return new Set();
    }

    const blind = new Set(
        counts
            .filter(
                (c) =>
                    isBlind(c) &&
                    (c.status === 'counting' || c.status === 'review'),
            )
            .map((c) => c.id),
    );

    return new Set(
        items.filter((i) => blind.has(i.count_id)).map((i) => i.variant_id),
    );
}

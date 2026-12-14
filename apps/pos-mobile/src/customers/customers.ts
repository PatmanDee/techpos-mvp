import { customerSpend, money, type CustomerSpend } from '@pos/core';

/**
 * Customers on the till (ADR 0031, CUS-01 to CUS-04), as pure functions so
 * they are unit-tested on Node. The till holds only what it needs to find a
 * customer, price at their level and print their receipt: never their
 * email, address or notes, and never an erased customer.
 */

/** A customers row as the till holds it (sync-config.yaml). */
export type CustomerRow = {
    id: string;
    name: string;
    phone: string | null;
    tin: string | null;
    vat_number: string | null;
    customer_group_id: string | null;
    price_level_id: string | null;
    consents_details: number | null;
    consents_messages: number | null;
    merged_into_id: string | null;
    archived_at: string | null;
};

export type GroupRow = {
    id: string;
    price_level_id: string | null;
    archived_at: string | null;
};

export type LevelOption = { id: string; key: string };

const ZIMBABWE = '263';

/** ONB-02: ZIMRA's TIN and VAT number lengths, as the server's defaults. */
export const TAX_ID_DIGITS = { tin: 10, vat_number: 9 } as const;

/**
 * CUS-01: a mobile number in E.164, or null. Mirrors PhoneNumber::parse on
 * the server: 07…, 2637…, 002637… and +2637… are Zimbabwe mobiles; any
 * other country needs + or 00. A landline belongs in the back office notes.
 */
export function parsePhone(input: string): string | null {
    const trimmed = input.trim();

    if (
        !/^[0-9+() -]+$/.test(input) ||
        (input.match(/\+/g) ?? []).length > 1 ||
        (input.includes('+') && !trimmed.startsWith('+'))
    ) {
        return null;
    }

    let digits = input.replace(/\D/g, '');
    let international = trimmed.startsWith('+');

    if (!international && digits.startsWith('00')) {
        digits = digits.slice(2);
        international = true;
    } else if (!international && digits.startsWith('0')) {
        digits = ZIMBABWE + digits.slice(1);
        international = true;
    } else if (!international && digits.startsWith(ZIMBABWE)) {
        international = true;
    }

    if (!international) {
        return null;
    }

    const valid = digits.startsWith(ZIMBABWE)
        ? /^2637[1-9]\d{7}$/.test(digits)
        : /^[1-9]\d{7,14}$/.test(digits);

    return valid ? `+${digits}` : null;
}

/** ADR 0031: the receipt shows only the last four digits of the phone. */
export function maskPhone(phone: string | null): string {
    if (phone === null) {
        return '';
    }

    const digits = phone.replace(/\D/g, '');

    return `+${'•'.repeat(Math.max(digits.length - 4, 0))}${digits.slice(-4)}`;
}

/** Customers the till offers: not archived and not merged into another. */
function offered(row: CustomerRow): boolean {
    return row.archived_at === null && row.merged_into_id === null;
}

/**
 * CUS-01: customers matching what was typed. Digits (with spaces, + or
 * brackets) search the phone, the local 07… way or the international way;
 * anything else searches the name, every word in any order. By name.
 */
export function searchCustomers(
    rows: readonly CustomerRow[],
    query: string,
    limit = 20,
): CustomerRow[] {
    const typed = query.trim();

    if (typed === '') {
        return [];
    }

    let match: (row: CustomerRow) => boolean;

    if (/^[0-9+() -]+$/.test(typed) && typed.replace(/\D/g, '').length >= 3) {
        let digits = typed.replace(/\D/g, '');

        if (!typed.startsWith('+') && digits.startsWith('00')) {
            digits = digits.slice(2);
        } else if (!typed.startsWith('+') && digits.startsWith('0')) {
            digits = ZIMBABWE + digits.slice(1);
        }

        match = (row) => (row.phone ?? '').replace(/\D/g, '').includes(digits);
    } else {
        const words = typed.toLocaleLowerCase().split(/\s+/);

        match = (row) => {
            const name = row.name.toLocaleLowerCase();

            return words.every((word) => name.includes(word));
        };
    }

    return rows
        .filter((row) => offered(row) && match(row))
        .sort((a, b) =>
            a.name.localeCompare(b.name, undefined, { sensitivity: 'base' }),
        )
        .slice(0, limit);
}

/**
 * The customer a merged row was merged into (a second till added the same
 * phone, ADR 0031), or the row itself. A loop stops where it started.
 */
export function rootOf(
    row: CustomerRow,
    rows: readonly CustomerRow[],
): CustomerRow {
    const byId = new Map(rows.map((r) => [r.id, r] as const));
    const seen = new Set<string>();
    let current = row;

    while (current.merged_into_id !== null && !seen.has(current.id)) {
        seen.add(current.id);
        const next = byId.get(current.merged_into_id);

        if (next === undefined) {
            break;
        }

        current = next;
    }

    return current;
}

/** The customer and every row merged into them: one customer's sales. */
export function customerIds(
    row: CustomerRow,
    rows: readonly CustomerRow[],
): string[] {
    const root = rootOf(row, rows);

    return rows.filter((r) => rootOf(r, rows).id === root.id).map((r) => r.id);
}

/**
 * POS-12, CUS-04: the price level key the cart switches to when the
 * customer is attached: their own level, else their group's, else Retail.
 * A level or group the till no longer has (archived) is skipped, as the
 * server's CustomerPriceLevel does.
 */
export function customerLevel(
    row: CustomerRow,
    rows: readonly CustomerRow[],
    groups: readonly GroupRow[],
    levels: readonly LevelOption[],
): string {
    const root = rootOf(row, rows);
    const keyOf = (id: string | null): string | null =>
        id === null ? null : (levels.find((l) => l.id === id)?.key ?? null);
    const group = groups.find(
        (g) => g.id === root.customer_group_id && g.archived_at === null,
    );

    return (
        keyOf(root.price_level_id) ??
        keyOf(group?.price_level_id ?? null) ??
        'retail'
    );
}

type SpendSale = {
    id: string;
    currency: string;
    rate: string;
    total_minor: number;
};
type SpendRefund = {
    sale_id: string;
    currency: string;
    rate: string;
    total_minor: number;
};

/**
 * CUS-03: what the customer spent, from the sales this till holds: each at
 * its stored rate, refunds taken off and voided sales left out, by the
 * shared money rule (customerSpend in @pos/core).
 */
export function localSpend(
    sales: readonly SpendSale[],
    refunds: readonly SpendRefund[],
    voided: ReadonlySet<string>,
    base: string,
): CustomerSpend {
    const kept = sales.filter((s) => !voided.has(s.id));
    const ids = new Set(kept.map((s) => s.id));

    return customerSpend(
        [
            ...kept.map((s) => ({
                amount: money(s.currency, s.total_minor),
                rate: s.rate,
            })),
            ...refunds
                .filter((r) => ids.has(r.sale_id))
                .map((r) => ({
                    amount: money(r.currency, -r.total_minor),
                    rate: r.rate,
                })),
        ],
        base,
    );
}

export type QuickAddInput = {
    name: string;
    phone: string;
    tin: string;
    vatNumber: string;
    /** CUS-02: consent to keep the details, read out at the till. */
    details: boolean;
    /** CUS-02: consent to receive messages; off unless asked for. */
    messages: boolean;
};

export type QuickAddResult =
    | {
          customer: {
              name: string;
              phone: string;
              tin: string | null;
              vat_number: string | null;
          };
          messages: boolean;
      }
    | { errors: Record<string, string>; existing?: CustomerRow };

/**
 * CUS-01, CUS-02: checks a quick-add the way the server will. A number the
 * till already knows, archived or not, points at that customer instead.
 * Error values are i18n keys.
 */
export function quickAdd(
    input: QuickAddInput,
    rows: readonly CustomerRow[],
    digits: { tin: number; vat_number: number } = TAX_ID_DIGITS,
): QuickAddResult {
    const name = input.name.trim();
    const phone = parsePhone(input.phone);
    const tin = input.tin.trim() === '' ? null : input.tin.trim();
    const vat = input.vatNumber.trim() === '' ? null : input.vatNumber.trim();

    if (name === '') {
        return { errors: { name: 'customers.errors.name' } };
    }

    if (phone === null) {
        return { errors: { phone: 'customers.errors.phone' } };
    }

    if (tin !== null && !new RegExp(`^\\d{${digits.tin}}$`).test(tin)) {
        return { errors: { tin: 'customers.errors.tin' } };
    }

    if (vat !== null && !new RegExp(`^\\d{${digits.vat_number}}$`).test(vat)) {
        return { errors: { vat_number: 'customers.errors.vat_number' } };
    }

    if (vat !== null && tin === null) {
        return { errors: { vat_number: 'customers.errors.vat_needs_tin' } };
    }

    if (!input.details) {
        return { errors: { details: 'customers.errors.details' } };
    }

    const existing = rows.find((r) => r.phone === phone);

    if (existing !== undefined) {
        return {
            errors: { phone: 'customers.errors.phone_taken' },
            existing,
        };
    }

    return {
        customer: { name, phone, tin, vat_number: vat },
        messages: input.messages,
    };
}

/**
 * TKT-02, ADR 0031: two tickets for different customers are not merged; a
 * ticket with no customer takes the other's.
 */
export function mayMerge(a: string | null, b: string | null): boolean {
    return a === null || b === null || a === b;
}

import {
    compare,
    isBalanced,
    Settlement,
    sum,
    type CompletedSettlement,
    type Discount,
    type Money,
} from '@pos/core';
import type { PowerSyncDatabase } from '@powersync/react-native';
import { cartTotals, type SaleLine, type SaleTerms } from './cart/totals';
import { getSetting, setSetting } from './db/database';
import { uuidv7 } from './ids';
import type { Session } from './session';
import {
    insertMergedVersions,
    insertPaidVersion,
    type MergedSource,
} from './tickets/save';

export { parseAmount } from './amount';
export { cartTotals, type SaleLine, type SaleTerms } from './cart/totals';

/**
 * A sale, worked out with @pos/core (the same rules and test vectors as the
 * server) and written to the local database in one transaction, so it
 * uploads as one batch (ADR 0012). Lines come from the cart; tenders,
 * change and method surcharge and discount lines from the Pay screen
 * (ADR 0025).
 */

/** The method behind each tender, in the settlement's order (ADR 0019). */
export type TenderMethod = {
    id: string;
    /** A built-in key; null for the business's own method. */
    key: string | null;
    /** PAY-12, in the tender currency; null for cash. */
    fee: Money | null;
    /** PAY-10: the transaction ID, slip or transfer reference; null for none. */
    reference: string | null;
};

/** What the cart says about the whole sale (POS-05, POS-12). */
export type SaleExtras = {
    cartDiscount?: Discount;
    cartDiscountApprovedBy?: string | null;
    /** The price level's id; null for Retail. */
    priceLevelId?: string | null;
    priceLevelApprovedBy?: string | null;
    /** POS-07, ADR 0031: the customer attached at the till; the sale keeps only the id. */
    customerId?: string | null;
    /** ADR 0030: the open ticket this sale pays; closed in the same transaction. */
    ticketId?: string | null;
    /**
     * TKT-02, ADR 0030 part 6b: tickets added to the cart, closed as merged
     * into ticketId in the same transaction, before it is paid.
     */
    mergedTickets?: readonly MergedSource[];
};

export function newSettlement(total: Money, terms: SaleTerms): Settlement {
    return new Settlement(total, terms.rates, terms.cash, terms.changeRounding);
}

/**
 * The next receipt number for this phone (RCP-06): device prefix plus a
 * sequence that only goes up. After a reinstall it continues from the
 * highest number this device has synced.
 */
export async function nextReceiptNumber(
    db: PowerSyncDatabase,
    session: Session,
): Promise<string> {
    const prefix = session.device.receipt_prefix;
    const saved = Number((await getSetting(db, 'receipt_sequence')) ?? '0');
    const synced = await db.getOptional<{ receipt_number: string }>(
        'SELECT receipt_number FROM sales WHERE device_id = ? ORDER BY receipt_number DESC LIMIT 1',
        [session.device.id],
    );
    const syncedSequence = Number(
        synced?.receipt_number.split('-').pop() ?? '0',
    );
    const next = Math.max(saved, syncedSequence) + 1;

    await setSetting(db, 'receipt_sequence', String(next));

    return `${prefix}-${String(next).padStart(6, '0')}`;
}

/** A local write transaction, as PowerSync gives it to writeTransaction. */
export type WriteTx = Parameters<
    Parameters<PowerSyncDatabase['writeTransaction']>[0]
>[0];

/** A sale checked and worked out, ready to be written. */
export type PreparedSale = {
    lines: readonly SaleLine[];
    cart: ReturnType<typeof cartTotals>;
    cartDiscount: Money;
    settlement: CompletedSettlement;
    terms: SaleTerms;
    methods: readonly TenderMethod[];
    extras: SaleExtras;
};

/**
 * Checks a sale before it is written: lines, every tender's method and the
 * balance (ADR 0002). Throws when any is wrong.
 */
export function prepareSale(
    lines: readonly SaleLine[],
    settlement: CompletedSettlement,
    terms: SaleTerms,
    methods: readonly TenderMethod[],
    extras: SaleExtras = {},
): PreparedSale {
    if (lines.length === 0) {
        throw new Error('A sale needs a line.');
    }

    const cart = cartTotals(lines, terms, extras.cartDiscount);
    const cartDiscount = sum(
        terms.currency,
        cart.lines.map((l) => l.cartDiscount),
    );

    if (compare(cart.total, settlement.total) !== 0) {
        throw new Error('The lines do not add up to the amount paid for.');
    }

    if (methods.length !== settlement.tenders.length) {
        throw new Error('Every tender needs its payment method.');
    }

    if (
        !isBalanced(
            settlement.total,
            settlement.tenders.map((t) => t.inSaleCurrency),
            settlement.change.map((c) => c.inSaleCurrency),
            settlement.rounding,
        )
    ) {
        throw new Error('The sale does not balance.');
    }

    return { lines, cart, cartDiscount, settlement, terms, methods, extras };
}

/**
 * Writes the sale, its lines (surcharge lines included), tenders and change
 * in one local transaction. Stored rates and amounts are the settlement's
 * own and are never recomputed. Returns the sale id, the receipt number and
 * how long the write took.
 */
export async function saveSale(
    db: PowerSyncDatabase,
    session: Session,
    cashierMembershipId: string,
    lines: readonly SaleLine[],
    settlement: CompletedSettlement,
    terms: SaleTerms,
    methods: readonly TenderMethod[],
    extras: SaleExtras = {},
): Promise<{ saleId: string; receiptNumber: string; ms: number }> {
    const sale = prepareSale(lines, settlement, terms, methods, extras);
    const started = Date.now();
    const saleId = uuidv7();
    const receiptNumber = await nextReceiptNumber(db, session);

    const at = new Date().toISOString();

    await db.writeTransaction(async (tx) => {
        await insertSale(tx, session, cashierMembershipId, sale, {
            saleId,
            receiptNumber,
            at,
        });

        const ticketId = extras.ticketId ?? null;

        if (ticketId !== null) {
            await insertMergedVersions(
                tx,
                session,
                cashierMembershipId,
                ticketId,
                extras.mergedTickets ?? [],
                at,
            );
            await insertPaidVersion(
                tx,
                session,
                cashierMembershipId,
                ticketId,
                saleId,
                at,
            );
        }
    });

    return { saleId, receiptNumber, ms: Date.now() - started };
}

/** Writes a prepared sale inside a transaction (saveSale, saveExchange). */
export async function insertSale(
    tx: WriteTx,
    session: Session,
    cashierMembershipId: string,
    sale: PreparedSale,
    ids: {
        saleId: string;
        receiptNumber: string;
        at: string;
        /** RET-04: the refund whose credit an exchange tender spends. */
        refundId?: string;
    },
): Promise<void> {
    const { lines, cart, cartDiscount, settlement, terms, methods, extras } =
        sale;
    const { saleId, receiptNumber, at: now } = ids;
    const currency = cart.total.currency;
    const {
        business_id: businessId,
        store_id: storeId,
        id: deviceId,
    } = session.device;

    await tx.execute(
        `INSERT INTO sales (id, business_id, store_id, device_id, cashier_membership_id, receipt_number,
            currency, base_currency, rate, prices_include_tax, subtotal_minor, discount_minor,
            cart_discount_minor, tax_minor, total_minor, rounding_minor, device_created_at,
            price_level_id, price_level_approved_by_membership_id, cart_discount_approved_by_membership_id,
            customer_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
        [
            saleId,
            businessId,
            storeId,
            deviceId,
            cashierMembershipId,
            receiptNumber,
            currency,
            terms.rates.base,
            terms.rates.rateText(currency),
            terms.pricesIncludeTax ? 1 : 0,
            cart.subtotal.minor,
            cart.discountTotal.minor,
            cartDiscount.minor,
            cart.taxTotal.minor,
            settlement.total.minor,
            settlement.rounding.minor,
            now,
            extras.priceLevelId ?? null,
            extras.priceLevelApprovedBy ?? null,
            cartDiscount.minor > 0
                ? (extras.cartDiscountApprovedBy ?? null)
                : null,
            extras.customerId ?? null,
        ],
    );

    for (const [i, line] of lines.entries()) {
        const totals = cart.lines[i];

        if (totals === undefined) {
            throw new Error('A line has no totals.');
        }

        // ADR 0026: the pack's units, stored so stock moves by them.
        const pack =
            line.packId === undefined
                ? null
                : await tx.getOptional<{ factor: string | null }>(
                      'SELECT factor FROM variant_packs WHERE id = ?',
                      [line.packId],
                  );

        await tx.execute(
            `INSERT INTO sale_lines (id, business_id, sale_id, position, item_id, name, unit_price_minor,
                quantity, tax_category, tax_rate, discount_minor, cart_discount_minor, amount_minor,
                tax_minor, total_minor, price_includes_tax, kind, note, list_price_minor,
                approved_by_membership_id, pack_id, pack_factor)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
            [
                uuidv7(),
                businessId,
                saleId,
                i + 1,
                line.itemId,
                line.name,
                line.unitPrice.minor,
                line.quantity,
                line.taxCategory.code,
                line.taxCategory.rate,
                totals.lineDiscount.minor,
                totals.cartDiscount.minor,
                totals.amount.minor,
                totals.tax.minor,
                totals.total.minor,
                line.priceIncludesTax === undefined
                    ? null
                    : line.priceIncludesTax
                      ? 1
                      : 0,
                line.kind,
                line.note ?? null,
                line.listPrice?.minor ?? null,
                line.approvedBy ?? null,
                line.packId ?? null,
                pack?.factor ?? null,
            ],
        );
    }

    for (const [i, tender] of settlement.tenders.entries()) {
        const method = methods[i];
        // RET-04: an exchange credit names its refund, not a payment method.
        const credit = tender.kind === 'exchange';

        if (credit && ids.refundId === undefined) {
            throw new Error('An exchange credit needs its refund.');
        }

        await tx.execute(
            `INSERT INTO sale_tenders (id, business_id, sale_id, position, kind, method, currency,
                amount_minor, rate, in_sale_currency_minor, fee_minor, payment_method_id, reference, refund_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
            [
                uuidv7(),
                businessId,
                saleId,
                i + 1,
                tender.kind,
                method?.key ?? 'custom',
                tender.amount.currency,
                tender.amount.minor,
                tender.rate,
                tender.inSaleCurrency.minor,
                method?.fee?.minor ?? null,
                credit ? null : (method?.id ?? null),
                method?.reference ?? null,
                credit ? (ids.refundId ?? null) : null,
            ],
        );
    }

    for (const [i, part] of settlement.change.entries()) {
        await tx.execute(
            `INSERT INTO sale_change_parts (id, business_id, sale_id, position, kind, currency,
                amount_minor, rate, in_sale_currency_minor)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)`,
            [
                uuidv7(),
                businessId,
                saleId,
                i + 1,
                part.kind,
                part.amount.currency,
                part.amount.minor,
                part.rate,
                part.inSaleCurrency.minor,
            ],
        );
    }
}

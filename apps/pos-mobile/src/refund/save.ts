import {
    compare,
    plus,
    sum,
    type Money,
    type PayoutPart,
    type RefundTotals,
} from '@pos/core';
import type { PowerSyncDatabase } from '@powersync/react-native';
import { uuidv7 } from '../ids';
import { nextReceiptNumber, type WriteTx } from '../sale';
import type { Session } from '../session';

/**
 * RET-02, RET-03, RET-06 (ADR 0026): a refund or a void is a new record
 * written in one local transaction, so it uploads as one batch. The sale
 * itself is never changed (ADR 0004).
 */

export type RefundSale = {
    id: string;
    currency: string;
    base_currency: string;
    rate: string;
};

/** The stored sale line a refunded line comes from. */
export type RefundSourceLine = {
    id: string;
    item_id: string | null;
    pack_id: string | null;
    pack_factor: string | null;
    name: string;
};

export type RefundPayoutInput = {
    part: PayoutPart;
    /** The payment method's id; null for cash and wallet. */
    paymentMethodId: string | null;
    reference: string | null;
};

export type RefundInput = {
    sale: RefundSale;
    lines: readonly RefundSourceLine[];
    plan: RefundTotals;
    /** Sale line ids marked damaged: they do not go back to stock. */
    damaged: ReadonlySet<string>;
    payouts: readonly RefundPayoutInput[];
    rounding: Money;
    approvedBy: string | null;
    reason: string | null;
    /**
     * WAL-03 (ADR 0032): whose wallet a wallet payout goes to when the sale
     * had no customer; the server uses the sale's customer otherwise.
     */
    customerId?: string | null;
};

/** Checks a refund before it is written: payouts plus rounding make up the refund. */
export function checkRefund(input: RefundInput): void {
    const paid = plus(
        sum(
            input.sale.currency,
            input.payouts.map((p) => p.part.inSaleCurrency),
        ),
        input.rounding,
    );

    if (compare(paid, input.plan.total) !== 0) {
        throw new Error('The payouts do not make up the refund.');
    }
}

export async function saveRefund(
    db: PowerSyncDatabase,
    session: Session,
    cashierMembershipId: string,
    input: RefundInput,
): Promise<{ refundId: string; receiptNumber: string }> {
    checkRefund(input);

    const refundId = uuidv7();
    const receiptNumber = await nextReceiptNumber(db, session);

    await db.writeTransaction((tx) =>
        insertRefund(tx, session, cashierMembershipId, input, {
            refundId,
            receiptNumber,
            at: new Date().toISOString(),
        }),
    );

    return { refundId, receiptNumber };
}

/** Writes a checked refund inside a transaction (saveRefund, saveExchange). */
export async function insertRefund(
    tx: WriteTx,
    session: Session,
    cashierMembershipId: string,
    input: RefundInput,
    ids: {
        refundId: string;
        receiptNumber: string;
        at: string;
        /** RET-04: the new sale an exchange payout pays for. */
        exchangeSaleId?: string;
    },
): Promise<void> {
    const { plan, sale } = input;
    const { refundId, receiptNumber } = ids;
    const byId = new Map(input.lines.map((line) => [line.id, line]));
    const {
        business_id: businessId,
        store_id: storeId,
        id: deviceId,
    } = session.device;

    await tx.execute(
        `INSERT INTO refunds (id, business_id, store_id, device_id, sale_id, cashier_membership_id,
            approved_by_membership_id, receipt_number, currency, base_currency, rate, total_minor,
            tax_minor, rounding_minor, reason, customer_id, device_created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
        [
            refundId,
            businessId,
            storeId,
            deviceId,
            sale.id,
            cashierMembershipId,
            input.approvedBy,
            receiptNumber,
            sale.currency,
            sale.base_currency,
            sale.rate,
            plan.total.minor,
            plan.tax.minor,
            input.rounding.minor,
            input.reason,
            input.customerId ?? null,
            ids.at,
        ],
    );

    for (const [i, line] of plan.lines.entries()) {
        const source = byId.get(line.id);

        if (source === undefined) {
            throw new Error('A refunded line is not on the sale.');
        }

        // Method lines come back as quantity "0" and never move stock;
        // the server moves stock only for lines with an item.
        const goods = line.quantity !== '0';

        await tx.execute(
            `INSERT INTO refund_lines (id, business_id, refund_id, position, sale_line_id, item_id,
                pack_id, pack_factor, name, quantity, total_minor, tax_minor, restock)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
            [
                uuidv7(),
                businessId,
                refundId,
                i + 1,
                line.id,
                source.item_id,
                source.pack_id,
                source.pack_factor,
                source.name,
                line.quantity,
                line.total.minor,
                line.tax.minor,
                goods && !input.damaged.has(line.id) ? 1 : 0,
            ],
        );
    }

    for (const [i, payout] of input.payouts.entries()) {
        const credit = payout.part.kind === 'exchange';

        if (credit && ids.exchangeSaleId === undefined) {
            throw new Error('An exchange credit needs its new sale.');
        }

        await tx.execute(
            `INSERT INTO refund_payouts (id, business_id, refund_id, position, kind, method,
                payment_method_id, reference, currency, amount_minor, rate, in_sale_currency_minor,
                exchange_sale_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
            [
                uuidv7(),
                businessId,
                refundId,
                i + 1,
                payout.part.kind,
                payout.part.method,
                payout.paymentMethodId,
                payout.reference,
                payout.part.amount.currency,
                payout.part.amount.minor,
                payout.part.rate,
                payout.part.inSaleCurrency.minor,
                credit ? (ids.exchangeSaleId ?? null) : null,
            ],
        );
    }
}

/** RET-06: a void always names the manager who approved it with their PIN. */
export async function saveVoid(
    db: PowerSyncDatabase,
    session: Session,
    cashierMembershipId: string,
    saleId: string,
    approvedBy: string,
    reason: string | null,
): Promise<string> {
    const voidId = uuidv7();
    const {
        business_id: businessId,
        store_id: storeId,
        id: deviceId,
    } = session.device;

    await db.execute(
        `INSERT INTO sale_voids (id, business_id, store_id, device_id, sale_id, cashier_membership_id,
            approved_by_membership_id, reason, device_created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)`,
        [
            voidId,
            businessId,
            storeId,
            deviceId,
            saleId,
            cashierMembershipId,
            approvedBy,
            reason,
            new Date().toISOString(),
        ],
    );

    return voidId;
}

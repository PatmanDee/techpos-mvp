import { OPEN_SHIFT_ID } from '../shifts/sql';
import type { RefundInput } from './save';

/**
 * RET-02, WAL-03 (ADR 0026, ADR 0032 part 3): the refunds row a till
 * writes, as SQL and parameters, so it is tested on Node. customer_id is
 * the customer chosen for a refund to the wallet when the sale had none;
 * null otherwise. ADR 0034: it takes the till's open shift in the insert.
 */
export function refundInsert(
    device: { business_id: string; store_id: string; id: string },
    cashierMembershipId: string,
    input: RefundInput,
    ids: { refundId: string; receiptNumber: string; at: string },
): { sql: string; params: (string | number | null)[] } {
    const { plan, sale } = input;

    return {
        sql: `INSERT INTO refunds (id, business_id, store_id, device_id, sale_id, cashier_membership_id,
            approved_by_membership_id, receipt_number, currency, base_currency, rate, total_minor,
            tax_minor, rounding_minor, reason, customer_id, device_created_at, shift_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ${OPEN_SHIFT_ID})`,
        params: [
            ids.refundId,
            device.business_id,
            device.store_id,
            device.id,
            sale.id,
            cashierMembershipId,
            input.approvedBy,
            ids.receiptNumber,
            sale.currency,
            sale.base_currency,
            sale.rate,
            plan.total.minor,
            plan.tax.minor,
            input.rounding.minor,
            input.reason,
            input.customerId ?? null,
            ids.at,
            device.id,
        ],
    };
}

/**
 * RET-06 (ADR 0026): a void names the manager who approved it with their
 * PIN, and takes the till's open shift (ADR 0034).
 */
export function voidInsert(
    device: { business_id: string; store_id: string; id: string },
    v: {
        voidId: string;
        saleId: string;
        cashierMembershipId: string;
        approvedBy: string;
        reason: string | null;
        at: string;
    },
): { sql: string; params: (string | number | null)[] } {
    return {
        sql: `INSERT INTO sale_voids (id, business_id, store_id, device_id, sale_id, cashier_membership_id,
            approved_by_membership_id, reason, device_created_at, shift_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ${OPEN_SHIFT_ID})`,
        params: [
            v.voidId,
            device.business_id,
            device.store_id,
            device.id,
            v.saleId,
            v.cashierMembershipId,
            v.approvedBy,
            v.reason,
            v.at,
            device.id,
        ],
    };
}

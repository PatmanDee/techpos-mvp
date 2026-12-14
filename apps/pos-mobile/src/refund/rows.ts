import type { RefundInput } from './save';

/**
 * RET-02, WAL-03 (ADR 0026, ADR 0032 part 3): the refunds row a till
 * writes, as SQL and parameters, so it is tested on Node. customer_id is
 * the customer chosen for a refund to the wallet when the sale had none;
 * null otherwise.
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
            tax_minor, rounding_minor, reason, customer_id, device_created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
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
        ],
    };
}

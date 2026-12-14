import { t } from '../i18n';
import type { Receipt } from '../receipt/receipt';

/**
 * NOT-01, WAL-04 (ADR 0032 part 9, ADR 0025 slice 15): a receipt as a
 * WhatsApp message. Until a WhatsApp provider is chosen the till opens it
 * in the shop's own WhatsApp through a wa.me link; a person presses send.
 * Pure, so tested on Node; the log row is written by logMessage.
 */

/** Only to a customer with a number who agreed to messages (CUS-02). */
export function mayMessage(
    customer:
        | { phone: string | null; consents_messages: number | null }
        | undefined,
): boolean {
    return (
        customer !== undefined &&
        customer.phone !== null &&
        customer.phone !== '' &&
        customer.consents_messages === 1
    );
}

/** The receipt's lines, its total and the customer's store credit. */
export function receiptMessage(
    receipt: Receipt,
    sale: { business: string; receiptNumber: string },
): string {
    const total = receipt.totals.find((line) => line.strong);

    return [
        t('message.receiptHello', {
            name: receipt.customer?.name ?? '',
            receipt: sale.receiptNumber,
            business: sale.business,
        }),
        ...receipt.lines.map((line) =>
            [line.name, line.detail, line.amount].join(' '),
        ),
        ...(total === undefined ? [] : [`${total.label} ${total.value}`]),
        ...(receipt.customer?.wallet == null ? [] : [receipt.customer.wallet]),
        ...(receipt.customer?.account == null
            ? []
            : [receipt.customer.account]),
    ].join('\n');
}

/** https://wa.me/263772123456?text=… (ADR 0028 part 10). */
export function waLink(phone: string, text: string): string {
    return `https://wa.me/${phone.replace(/^\+/, '')}?text=${encodeURIComponent(text)}`;
}

/** A message the till handed to WhatsApp, for the usage count (NOT-05). */
export type LoggedMessage = {
    customerId: string;
    kind: 'receipt';
    saleId: string | null;
    membershipId: string | null;
};

/**
 * NOT-05: the insert-only business_messages row. No number and no text;
 * the server adds the shop, the device and the status.
 */
export function messageLogInsert(
    businessId: string,
    message: LoggedMessage,
    row: { id: string; at: string },
): { sql: string; params: (string | null)[] } {
    return {
        sql: `INSERT INTO business_messages (id, business_id, customer_id, kind, channel, sale_id,
            membership_id, occurred_at)
         VALUES (?, ?, ?, ?, 'wa_link', ?, ?, ?)`,
        params: [
            row.id,
            businessId,
            message.customerId,
            message.kind,
            message.saleId,
            message.membershipId,
            row.at,
        ],
    };
}

/**
 * Opens the message in WhatsApp, then logs it. Never rejects: says what
 * went wrong so the screen can show it. Nothing is logged when WhatsApp
 * did not open.
 */
export async function sendOnWhatsApp(
    open: () => Promise<unknown>,
    log: () => Promise<unknown>,
): Promise<'sent' | 'not_opened' | 'not_logged'> {
    try {
        await open();
    } catch {
        return 'not_opened';
    }

    try {
        await log();
    } catch {
        return 'not_logged';
    }

    return 'sent';
}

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
    ].join('\n');
}

/** https://wa.me/263772123456?text=… (ADR 0028 part 10). */
export function waLink(phone: string, text: string): string {
    return `https://wa.me/${phone.replace(/^\+/, '')}?text=${encodeURIComponent(text)}`;
}

import type { PowerSyncDatabase } from '@powersync/react-native';
import { uuidv7 } from '../ids';
import { checkRefund, insertRefund, type RefundInput } from '../refund/save';
import { insertSale, nextReceiptNumber, type PreparedSale } from '../sale';
import type { Session } from '../session';
import { creditsMatch } from './exchange';

/**
 * RET-04 (ADR 0026 part 9): an exchange is written as a refund and a new
 * sale in one local transaction, so they upload as one batch and the server
 * checks them together. The refund's exchange payout names the new sale;
 * the sale's exchange tender names the refund. Each takes its own receipt
 * number from the till's counter (RCP-06): the refund first, then the sale.
 */
export async function saveExchange(
    db: PowerSyncDatabase,
    session: Session,
    cashierMembershipId: string,
    refund: RefundInput,
    sale: PreparedSale,
): Promise<{
    refundId: string;
    saleId: string;
    refundReceipt: string;
    saleReceipt: string;
}> {
    checkRefund(refund);

    if (
        !creditsMatch(
            refund.payouts.map((p) => p.part),
            sale.settlement.tenders,
        )
    ) {
        throw new Error('The credit on the new sale is not what was returned.');
    }

    const refundId = uuidv7();
    const saleId = uuidv7();
    const refundReceipt = await nextReceiptNumber(db, session);
    const saleReceipt = await nextReceiptNumber(db, session);
    const at = new Date().toISOString();

    await db.writeTransaction(async (tx) => {
        await insertRefund(tx, session, cashierMembershipId, refund, {
            refundId,
            receiptNumber: refundReceipt,
            at,
            exchangeSaleId: saleId,
        });
        await insertSale(tx, session, cashierMembershipId, sale, {
            saleId,
            receiptNumber: saleReceipt,
            at,
            refundId,
        });
    });

    return { refundId, saleId, refundReceipt, saleReceipt };
}

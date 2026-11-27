import {
    calculateCart,
    ExchangeRates,
    isBalanced,
    Settlement,
    type CompletedSettlement,
    type Money,
} from '@pos/core';
import type { PowerSyncDatabase } from '@powersync/react-native';
import {
    BASE_CURRENCY,
    CASH_DENOMINATIONS,
    DEFAULT_RATES,
    DEFAULT_TAX,
} from './config';
import { getSetting, setSetting } from './db/database';
import { uuidv7 } from './ids';

export { parseAmount } from './amount';
import type { Session } from './session';

/**
 * One sale, worked out with @pos/core (the same rules and test vectors as
 * the server) and written to the local database in one transaction, so it
 * uploads as one batch (ADR 0012). Spike scope: one line, cash tenders in
 * any currency, cash change in one currency.
 */

export type DraftLine = { name: string; unitPrice: Money; quantity: string };

export async function shopRates(db: PowerSyncDatabase): Promise<ExchangeRates> {
    const saved = await getSetting(db, 'rates');
    const rates =
        saved === null
            ? DEFAULT_RATES
            : (JSON.parse(saved) as Record<string, string>);

    return ExchangeRates.of(BASE_CURRENCY, rates);
}

export async function saveShopRates(
    db: PowerSyncDatabase,
    rates: Record<string, string>,
): Promise<void> {
    ExchangeRates.of(BASE_CURRENCY, rates); // refuses a bad rate before saving
    await setSetting(db, 'rates', JSON.stringify(rates));
}

export function cartFor(line: DraftLine, pricesIncludeTax = true) {
    return calculateCart({
        currency: line.unitPrice.currency,
        pricesIncludeTax,
        lines: [
            {
                id: 'line',
                unitPrice: line.unitPrice,
                quantity: line.quantity,
                taxCategory: DEFAULT_TAX,
            },
        ],
    });
}

export function newSettlement(total: Money, rates: ExchangeRates): Settlement {
    return new Settlement(total, rates, CASH_DENOMINATIONS, 'up');
}

/**
 * The next receipt number for this phone (RCP-06): device prefix plus a
 * sequence that only goes up. After a reinstall it continues from the
 * highest number this device has synced.
 */
async function nextReceiptNumber(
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

/**
 * Writes the sale, its line, tenders and change in one local transaction.
 * Returns the receipt number and how long the write took.
 */
export async function saveSale(
    db: PowerSyncDatabase,
    session: Session,
    cashierMembershipId: string,
    line: DraftLine,
    settlement: CompletedSettlement,
    rates: ExchangeRates,
): Promise<{ receiptNumber: string; ms: number }> {
    const cart = cartFor(line);
    const lineTotals = cart.lines[0];

    if (lineTotals === undefined) {
        throw new Error('A sale needs a line.');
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

    const started = Date.now();
    const saleId = uuidv7();
    const now = new Date().toISOString();
    const currency = cart.total.currency;
    const {
        business_id: businessId,
        store_id: storeId,
        id: deviceId,
    } = session.device;
    const receiptNumber = await nextReceiptNumber(db, session);

    await db.writeTransaction(async (tx) => {
        await tx.execute(
            `INSERT INTO sales (id, business_id, store_id, device_id, cashier_membership_id, receipt_number,
                currency, base_currency, rate, prices_include_tax, subtotal_minor, discount_minor,
                cart_discount_minor, tax_minor, total_minor, rounding_minor, device_created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
            [
                saleId,
                businessId,
                storeId,
                deviceId,
                cashierMembershipId,
                receiptNumber,
                currency,
                rates.base,
                rates.rateText(currency),
                1,
                cart.subtotal.minor,
                cart.discountTotal.minor,
                0,
                cart.taxTotal.minor,
                settlement.total.minor,
                settlement.rounding.minor,
                now,
            ],
        );

        await tx.execute(
            `INSERT INTO sale_lines (id, business_id, sale_id, position, item_id, name, unit_price_minor,
                quantity, tax_category, tax_rate, discount_minor, cart_discount_minor, amount_minor,
                tax_minor, total_minor)
             VALUES (?, ?, ?, 1, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
            [
                uuidv7(),
                businessId,
                saleId,
                line.name,
                line.unitPrice.minor,
                line.quantity,
                DEFAULT_TAX.code,
                DEFAULT_TAX.rate,
                lineTotals.lineDiscount.minor,
                lineTotals.cartDiscount.minor,
                lineTotals.amount.minor,
                lineTotals.tax.minor,
                lineTotals.total.minor,
            ],
        );

        for (const [i, tender] of settlement.tenders.entries()) {
            await tx.execute(
                `INSERT INTO sale_tenders (id, business_id, sale_id, position, kind, method, currency,
                    amount_minor, rate, in_sale_currency_minor, fee_minor)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
                [
                    uuidv7(),
                    businessId,
                    saleId,
                    i + 1,
                    tender.kind,
                    tender.method,
                    tender.amount.currency,
                    tender.amount.minor,
                    tender.rate,
                    tender.inSaleCurrency.minor,
                    tender.fee?.minor ?? null,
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
    });

    return { receiptNumber, ms: Date.now() - started };
}

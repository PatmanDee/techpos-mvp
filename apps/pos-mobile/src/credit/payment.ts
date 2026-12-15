import type { ExchangeRates, Money } from '@pos/core';
import { OPEN_SHIFT_ID, type Statement } from '../shifts/sql';
import { maySellOnAccount, type Rights } from '../till/rights';

/**
 * CRD-03, ADR 0034 slice 4c: a payment against a customer's account taken
 * at the till. Pure and SQL only, so it is tested on Node and SQLite
 * (tests/account-payment.test.ts, tests/shift-sql.test.ts).
 */
export type PaymentAmounts = {
    /** Units of the paid currency per 1 base unit, as stored. */
    rate: string;
    /** What it takes off the account, converted once. */
    accountMinor: number;
    /** Units of the account currency per 1 base unit, as stored. */
    accountRate: string;
};

/**
 * The paid amount in the account's currency, converted once through the
 * base and rounded half up (ADR 0002, as RecordAccountPayment does), with
 * both rates kept. Null without a rate for either currency, or when it
 * comes to nothing on the account.
 */
export function paymentAmounts(
    rates: ExchangeRates,
    paid: Money,
    accountCurrency: string,
): PaymentAmounts | null {
    if (!rates.supports(paid.currency) || !rates.supports(accountCurrency)) {
        return null;
    }

    const converted = rates.convert(paid, accountCurrency);

    if (paid.minor <= 0 || converted.minor <= 0) {
        return null;
    }

    return {
        rate: rates.rateText(paid.currency),
        accountMinor: converted.minor,
        accountRate: rates.rateText(accountCurrency),
    };
}

/**
 * Whoever may sell on account may take a payment on it (credit.sell);
 * RecordTillAccountPayment flags one taken without it.
 */
export function mayTakeAccountPayment(rights: Rights): boolean {
    return maySellOnAccount(rights);
}

type Device = { business_id: string; store_id: string; id: string };

/**
 * The payment row, in the till's open shift if there is one (SHF-04). The
 * server sets the shop, till and time again from the upload.
 */
export function accountPaymentInsert(
    device: Device,
    payment: {
        id: string;
        customerId: string;
        membershipId: string;
        paymentMethodId: string | null;
        method: string;
        currency: string;
        amountMinor: number;
        rate: string;
        accountCurrency: string;
        accountMinor: number;
        accountRate: string;
        reference: string | null;
        at: string;
    },
): Statement {
    return {
        sql: `INSERT INTO account_payments (id, business_id, store_id, device_id, shift_id, customer_id,
                membership_id, payment_method_id, method, currency, amount_minor, rate, account_currency,
                account_minor, account_rate, reference, occurred_at)
            VALUES (?, ?, ?, ?, ${OPEN_SHIFT_ID}, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
        params: [
            payment.id,
            device.business_id,
            device.store_id,
            device.id,
            device.id,
            payment.customerId,
            payment.membershipId,
            payment.paymentMethodId,
            payment.method,
            payment.currency,
            payment.amountMinor,
            payment.rate,
            payment.accountCurrency,
            payment.accountMinor,
            payment.accountRate,
            payment.reference,
            payment.at,
        ],
    };
}

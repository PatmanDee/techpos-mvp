import {
    methodPortion,
    methodPriceAdjustment,
    paymentFees,
    Settlement,
    zero,
    type CompletedSettlement,
    type FeeRule,
    type MethodPriceRule,
    type Money,
} from '@pos/core';
import type { SaleTerms } from '../cart/totals';
import type { TillMethod } from '../till/payments';

/**
 * The Pay screen's arithmetic (POS-08, CUR-05 to CUR-09, ADR 0025 section
 * 6). Every change replays the tenders and change into a Settlement from
 * @pos/core, so the screen shows the kernel's own numbers and the sale it
 * completes is the one it showed. Pure, so it is tested on Node.
 */
export type PayTender = {
    method: TillMethod;
    /** In the tender's own currency. */
    amount: Money;
    /** The method price in force for the sale currency, when there is one. */
    rule: MethodPriceRule | null;
    /** What the business pays on this tender (PAY-12); empty for cash. */
    fees: readonly FeeRule[];
    /** As typed: the transaction ID, slip or transfer reference (PAY-10). */
    reference?: string;
};

export type PayLine = {
    tender: PayTender;
    inSaleCurrency: Money;
    /**
     * The method price this tender carries, in the sale currency: positive
     * for a surcharge, negative for a discount (CUR-09); null for none.
     */
    adjustment: Money | null;
    /** In the tender currency; null for cash. */
    fee: Money | null;
};

export type PayState = {
    /** The cart total plus method surcharges, less method discounts. */
    total: Money;
    remaining: Money;
    changeDue: Money;
    lines: PayLine[];
    change: {
        given: Money[];
        /** Change still owed, in the sale currency, before the suggestion. */
        outstanding: Money;
        /** The rest of the change in the chosen currency; given on completion. */
        suggested: Money | null;
        /**
         * WAL-02, ADR 0032: the rest of the change credited to the
         * customer's store credit instead, exact, in the sale currency.
         */
        toWallet: Money | null;
    };
    completed: CompletedSettlement | null;
    problem: string | null;
};

function newSettlement(due: Money, terms: SaleTerms): Settlement {
    return new Settlement(due, terms.rates, terms.cash, terms.changeRounding);
}

export function settle(
    due: Money,
    terms: SaleTerms,
    tenders: readonly PayTender[],
    changeGiven: readonly Money[],
    changeCurrency: string,
    restToWallet = false,
): PayState {
    const settlement = newSettlement(due, terms);
    const lines: PayLine[] = [];
    const none = zero(due.currency);
    let suggested: Money | null = null;
    let toWallet: Money | null = null;
    let outstanding = none;

    try {
        for (const tender of tenders) {
            const rule = tender.rule;
            const inSaleCurrency = terms.rates.convert(
                tender.amount,
                due.currency,
            );
            const adjustment =
                rule === null
                    ? null
                    : methodPortion(
                          inSaleCurrency,
                          settlement.remaining(),
                          rule,
                      ).adjustment;
            const fee =
                tender.fees.length === 0
                    ? null
                    : paymentFees(tender.amount, tender.fees).total;

            settlement.pay(
                tender.method.kind,
                tender.method.key ?? 'custom',
                tender.amount,
                adjustment ?? undefined,
            );
            lines.push({
                tender,
                inSaleCurrency,
                adjustment:
                    adjustment !== null && adjustment.minor !== 0
                        ? adjustment
                        : null,
                fee,
            });
        }

        if (
            settlement.remaining().minor === 0 &&
            settlement.changeDue().minor > 0
        ) {
            for (const part of changeGiven) {
                settlement.giveChange('cash', part);
            }

            outstanding = settlement.changeOutstanding();

            if (outstanding.minor > 0 && restToWallet) {
                toWallet = outstanding;
                settlement.giveChange('wallet', outstanding);
            } else if (outstanding.minor > 0) {
                suggested = settlement.suggestChange(changeCurrency);

                if (suggested.minor > 0) {
                    settlement.giveChange('cash', suggested);
                }
            }
        }

        const completed =
            settlement.remaining().minor === 0 ? settlement.complete() : null;

        return {
            total: settlement.total(),
            remaining: settlement.remaining(),
            changeDue: settlement.changeDue(),
            lines,
            change: {
                given: [...changeGiven],
                outstanding,
                suggested,
                toWallet,
            },
            completed,
            problem: null,
        };
    } catch (e) {
        return {
            total: settlement.total(),
            remaining: settlement.remaining(),
            changeDue: settlement.changeDue(),
            lines,
            change: {
                given: [...changeGiven],
                outstanding,
                suggested,
                toWallet,
            },
            completed: null,
            problem: e instanceof Error ? e.message : String(e),
        };
    }
}

/**
 * The exact amount for the next tender in a currency: the balance with the
 * method's surcharge or discount on it, rounded up so it always covers.
 */
export function exactFor(
    due: Money,
    terms: SaleTerms,
    tenders: readonly PayTender[],
    currency: string,
    rule: MethodPriceRule | null,
): Money {
    const settlement = newSettlement(due, terms);

    try {
        for (const tender of tenders) {
            settlement.pay(
                tender.method.kind,
                tender.method.key ?? 'custom',
                tender.amount,
                tender.rule === null
                    ? undefined
                    : methodPortion(
                          terms.rates.convert(tender.amount, due.currency),
                          settlement.remaining(),
                          tender.rule,
                      ).adjustment,
            );
        }
    } catch {
        return zero(currency);
    }

    const remaining = settlement.remaining();

    return settlement.remainingIn(
        currency,
        rule === null || remaining.minor === 0
            ? undefined
            : methodPriceAdjustment(remaining, rule),
    );
}

/**
 * The method price on the balance, shown before the money is taken:
 * positive for a surcharge, negative for a discount.
 */
export function previewAdjustment(
    remaining: Money,
    rule: MethodPriceRule | null,
): Money | null {
    if (rule === null || remaining.minor === 0) {
        return null;
    }

    const amount = methodPriceAdjustment(remaining, rule);

    return amount.minor === 0 ? null : amount;
}

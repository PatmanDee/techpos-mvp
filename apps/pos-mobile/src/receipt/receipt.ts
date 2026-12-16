import { format, money, plus, sum, type Money } from '@pos/core';
import { t, type MessageKey } from '../i18n';
import { maskPhone } from '../customers/customers';
import { methodName } from '../till/payments';

/**
 * RCP-05 (ADR 0025 slice 7): a completed sale as the receipt view shows
 * it, from the rows this phone stored when the sale was made. Amounts and
 * rates are the stored ones, only added up for display; nothing is priced
 * or converted again (ADR 0002). Pure, so it is tested on Node.
 */
export type ReceiptSaleRow = {
    id: string;
    receipt_number: string;
    currency: string;
    base_currency: string;
    prices_include_tax: number;
    subtotal_minor: number;
    discount_minor: number;
    cart_discount_minor: number;
    tax_minor: number;
    total_minor: number;
    rounding_minor: number;
    device_created_at: string;
    server_received_at: string | null;
    business_name: string | null;
    store_name: string | null;
    cashier_name: string | null;
};

export type ReceiptLineRow = {
    name: string;
    kind: string | null;
    quantity: string;
    unit_price_minor: number;
    tax_category: string;
    tax_rate: string;
    /** 1 for a surcharge or method discount line; null: the sale's setting. */
    price_includes_tax: number | null;
    discount_minor: number;
    cart_discount_minor: number;
    amount_minor: number;
    tax_minor: number;
    total_minor: number;
    note: string | null;
};

export type ReceiptTenderRow = {
    method: string;
    method_name: string | null;
    currency: string;
    amount_minor: number;
    rate: string;
    in_sale_currency_minor: number;
    reference: string | null;
    /** RET-04: for an exchange credit, the refund's receipt number. */
    exchange_receipt?: string | null;
};

export type ReceiptChangeRow = {
    currency: string;
    amount_minor: number;
    rate: string;
    in_sale_currency_minor: number;
};

/** RET-02: a refund stored against the sale, on this phone or synced from another. */
export type ReceiptRefundRow = {
    id: string;
    receipt_number: string;
    total_minor: number;
    rounding_minor: number;
    device_created_at: string;
    cashier_name: string | null;
    lines: readonly {
        name: string;
        quantity: string;
        total_minor: number;
        /** 1: back to stock; 0: marked damaged (or a method line). */
        restock: number;
    }[];
    payouts: readonly {
        kind: string;
        method: string | null;
        method_name: string | null;
        currency: string;
        amount_minor: number;
        /** RET-04: for an exchange payout, the new sale's receipt number. */
        exchange_receipt?: string | null;
    }[];
};

/** RET-06: the sale's void, if it has one. */
export type ReceiptVoidRow = {
    device_created_at: string;
    approver_name: string | null;
    reason: string | null;
};

export type ReceiptRows = {
    sale: ReceiptSaleRow;
    lines: readonly ReceiptLineRow[];
    tenders: readonly ReceiptTenderRow[];
    change: readonly ReceiptChangeRow[];
    /** Flag reasons the server sent for this sale, its refunds or its void (sync_flags). */
    flags: readonly string[];
    refunds?: readonly ReceiptRefundRow[];
    voided?: ReceiptVoidRow | null;
    /** ADR 0031: the customer the sale names, as the till holds them now. */
    customer?: ReceiptCustomerRow | null;
    /** WAL-04: the customer's store credit now (walletText); null when none or off. */
    wallet?: string | null;
    /** CRD-01: what the customer owes on account now; null when they have no account or it is off. */
    account?: Money | null;
};

export type ReceiptCustomerRow = {
    name: string;
    phone: string | null;
    tin: string | null;
    vat_number: string | null;
};

export type ReceiptLine = {
    name: string;
    /** "2 × USD 1.50" */
    detail: string;
    /** Quantity times price, before discounts. */
    amount: string;
    /** The line's own discount; the cart discount is in the totals. */
    discount: string | null;
    note: string | null;
};

export type ReceiptTotal = { label: string; value: string; strong: boolean };

export type ReceiptTender = {
    methodKey: string;
    label: string;
    amount: string;
    /** In the sale currency, when the tender was in another one. */
    converted: string | null;
    rate: string | null;
    reference: string | null;
};

export type ReceiptStatus = 'uploading' | 'uploaded' | 'attention';

export type ReceiptRefund = {
    id: string;
    receiptNumber: string;
    /** The device time, for when() in the view. */
    at: string;
    cashier: string | null;
    total: string;
    lines: {
        name: string;
        /** "1 × refunded"; null for a method line that came back with the goods. */
        detail: string | null;
        amount: string;
        /** Marked damaged: it did not go back to stock. */
        damaged: boolean;
    }[];
    /** "Cash USD 2.00", one per payout. */
    payouts: string[];
    /** What the shop kept below its smallest coin; null for none. */
    rounding: string | null;
};

export type Receipt = {
    lines: ReceiptLine[];
    totals: ReceiptTotal[];
    tenders: ReceiptTender[];
    change: string[];
    status: ReceiptStatus;
    flags: string[];
    refunds: ReceiptRefund[];
    /** Every refund added up; null when there is none. */
    refunded: string | null;
    voided: {
        at: string;
        approver: string | null;
        reason: string | null;
    } | null;
    /**
     * ADR 0031: the customer's name, their phone with all but the last four
     * digits hidden, and their TIN and VAT number for a tax invoice.
     */
    customer: {
        name: string;
        phone: string;
        taxIds: string | null;
        /** WAL-04: their store credit balance, as this till knows it. */
        wallet: string | null;
        /** CRD-01: what they owe on account, as this till knows it. */
        account: string | null;
    } | null;
};

export function buildReceipt(rows: ReceiptRows): Receipt {
    const { sale } = rows;
    const of = (minor: number): Money => money(sale.currency, minor);

    const lines = rows.lines.map((line): ReceiptLine => {
        // Before any discount: what the line came to after both discounts,
        // plus the two discounts it stored.
        const gross = sum(sale.currency, [
            of(line.amount_minor),
            of(line.discount_minor),
            of(line.cart_discount_minor),
        ]);

        return {
            name: line.name,
            detail: t('receipt.quantity', {
                // Synced back from the server as "2.000".
                quantity: plainRate(line.quantity),
                price: format(of(line.unit_price_minor)),
            }),
            amount: format(gross),
            discount:
                line.discount_minor === 0
                    ? null
                    : format(of(-line.discount_minor)),
            note:
                line.note === null || line.note.trim() === ''
                    ? null
                    : line.note,
        };
    });

    const totals: ReceiptTotal[] = [
        row('receipt.subtotal', of(sale.subtotal_minor)),
    ];

    if (sale.discount_minor !== 0) {
        totals.push(row('receipt.discounts', of(-sale.discount_minor)));
    }

    for (const group of vatGroups(rows)) {
        totals.push({
            label: t(group.inclusive ? 'receipt.vatIncluded' : 'receipt.vat', {
                rate: plainRate(group.rate),
            }),
            value: format(group.tax),
            strong: false,
        });
    }

    totals.push(row('receipt.total', of(sale.total_minor), true));

    if (sale.rounding_minor !== 0) {
        totals.push(row('receipt.rounding', of(sale.rounding_minor)));
        totals.push(
            row(
                'receipt.paid',
                plus(of(sale.total_minor), of(sale.rounding_minor)),
                true,
            ),
        );
    }

    const flags = [...new Set(rows.flags)];
    const refunds = (rows.refunds ?? []).map((refund) =>
        refundOf(refund, sale.currency),
    );
    const voided = rows.voided ?? null;
    const customer = rows.customer ?? null;
    const taxIds = [
        customer?.tin == null
            ? null
            : t('receipt.customerTin', { tin: customer.tin }),
        customer?.vat_number == null
            ? null
            : t('receipt.customerVat', { vat: customer.vat_number }),
    ].filter((v): v is string => v !== null);

    return {
        customer:
            customer === null
                ? null
                : {
                      name: customer.name,
                      phone: maskPhone(customer.phone),
                      taxIds: taxIds.length === 0 ? null : taxIds.join(' · '),
                      wallet:
                          rows.wallet == null
                              ? null
                              : t('receipt.wallet', { amount: rows.wallet }),
                      account: accountLine(rows.account ?? null),
                  },
        refunds,
        refunded:
            refunds.length === 0
                ? null
                : format(
                      sum(
                          sale.currency,
                          (rows.refunds ?? []).map((r) => of(r.total_minor)),
                      ),
                  ),
        voided:
            voided === null
                ? null
                : {
                      at: voided.device_created_at,
                      approver: voided.approver_name,
                      reason:
                          voided.reason === null || voided.reason.trim() === ''
                              ? null
                              : voided.reason,
                  },
        lines,
        totals,
        tenders: rows.tenders.map((tender) => {
            const other = tender.currency !== sale.currency;

            return {
                methodKey: tender.method,
                label:
                    tender.method === 'exchange' &&
                    typeof tender.exchange_receipt === 'string'
                        ? t('receipt.exchangeCredit', {
                              receipt: tender.exchange_receipt,
                          })
                        : methodName(
                              tender.method === 'custom' ? null : tender.method,
                              tender.method_name,
                          ),
                amount: format(money(tender.currency, tender.amount_minor)),
                converted: other
                    ? format(of(tender.in_sale_currency_minor))
                    : null,
                rate: other
                    ? t('done.rate', {
                          base: sale.base_currency,
                          rate: plainRate(tender.rate),
                          currency: tender.currency,
                      })
                    : null,
                reference:
                    tender.reference === null || tender.reference === ''
                        ? null
                        : tender.reference,
            };
        }),
        change: rows.change.map((part) =>
            format(money(part.currency, part.amount_minor)),
        ),
        status:
            flags.length > 0
                ? 'attention'
                : sale.server_received_at === null
                  ? 'uploading'
                  : 'uploaded',
        flags: flags.map(flagText),
    };
}

function refundOf(refund: ReceiptRefundRow, currency: string): ReceiptRefund {
    const of = (minor: number): Money => money(currency, minor);

    return {
        id: refund.id,
        receiptNumber: refund.receipt_number,
        at: refund.device_created_at,
        cashier: refund.cashier_name,
        total: format(of(refund.total_minor)),
        lines: refund.lines.map((line) => {
            const method = /^0(\.0*)?$/.test(line.quantity);

            return {
                name: line.name,
                detail: method
                    ? null
                    : t('receipt.refundedQuantity', {
                          quantity: plainRate(line.quantity),
                      }),
                amount: format(of(line.total_minor)),
                damaged: !method && line.restock !== 1,
            };
        }),
        payouts: refund.payouts.map((payout) =>
            t('receipt.payout', {
                method:
                    payout.kind === 'wallet'
                        ? t('refund.wallet')
                        : payout.kind === 'account'
                          ? t('refund.account')
                          : payout.kind === 'exchange'
                            ? t('receipt.exchangedOn', {
                                  receipt: payout.exchange_receipt ?? '',
                              })
                            : methodName(
                                  payout.method === 'custom'
                                      ? null
                                      : payout.method,
                                  payout.method_name,
                              ),
                amount: format(money(payout.currency, payout.amount_minor)),
            }),
        ),
        rounding:
            refund.rounding_minor === 0
                ? null
                : format(of(refund.rounding_minor)),
    };
}

function row(key: MessageKey, value: Money, strong = false): ReceiptTotal {
    return { label: t(key), value: format(value), strong };
}

/**
 * The stored tax per VAT rate and per inclusive or added, in the order the
 * lines first use them. Groups with no tax are left out.
 */
function vatGroups(
    rows: ReceiptRows,
): { rate: string; inclusive: boolean; tax: Money }[] {
    const groups = new Map<
        string,
        { rate: string; inclusive: boolean; taxes: Money[] }
    >();

    for (const line of rows.lines) {
        const inclusive =
            (line.price_includes_tax ?? rows.sale.prices_include_tax) === 1;
        const key = `${line.tax_category}|${line.tax_rate}|${inclusive}`;
        const group = groups.get(key) ?? {
            rate: line.tax_rate,
            inclusive,
            taxes: [],
        };
        group.taxes.push(money(rows.sale.currency, line.tax_minor));
        groups.set(key, group);
    }

    return [...groups.values()]
        .map((g) => ({
            rate: g.rate,
            inclusive: g.inclusive,
            tax: sum(rows.sale.currency, g.taxes),
        }))
        .filter((g) => g.tax.minor !== 0);
}

/** "26.500000" -> "26.5": a stored rate or quantity as people read it. */
export function plainRate(rate: string): string {
    return rate.includes('.') ? rate.replace(/\.?0+$/, '') : rate;
}

const FLAGS: Record<string, MessageKey> = {
    no_lines: 'flag.no_lines',
    totals_mismatch: 'flag.totals_mismatch',
    conversion_mismatch: 'flag.conversion_mismatch',
    rates_inconsistent: 'flag.rates_inconsistent',
    unbalanced: 'flag.unbalanced',
    currency_not_enabled: 'flag.currency_not_enabled',
    unknown_cashier: 'flag.unknown_cashier',
    duplicate_receipt_number: 'flag.duplicate_receipt_number',
    licence_suspended: 'flag.licence_suspended',
    approval_missing: 'flag.approval_missing',
    reference_missing: 'flag.reference_missing',
    original_missing: 'flag.original_missing',
    original_arrived: 'flag.original_arrived',
    not_the_sale_terms: 'flag.not_the_sale_terms',
    over_refunded: 'flag.over_refunded',
    wallet_not_enabled: 'flag.wallet_not_enabled',
    already_voided: 'flag.already_voided',
    refund_of_voided_sale: 'flag.refund_of_voided_sale',
    void_after_refund: 'flag.void_after_refund',
    void_outside_window: 'flag.void_outside_window',
    stock_below_zero: 'flag.stock_below_zero',
    exchange_unmatched: 'flag.exchange_unmatched',
    exchange_matched: 'flag.exchange_matched',
    exchange_mismatch: 'flag.exchange_mismatch',
    exchange_reused: 'flag.exchange_reused',
    void_of_exchange: 'flag.void_of_exchange',
    ticket_closed: 'flag.ticket_closed',
    customer_missing: 'flag.customer_missing',
    // WAL-02, WAL-03 (ADR 0032).
    wallet_without_customer: 'flag.wallet_without_customer',
    wallet_overdrawn: 'flag.wallet_overdrawn',
    wallet_customer_erased: 'flag.wallet_customer_erased',
    wallet_not_returned: 'flag.wallet_not_returned',
    // CRD-01 to CRD-03 (ADR 0033).
    account_without_customer: 'flag.account_without_customer',
    account_not_enabled: 'flag.account_not_enabled',
    account_customer_erased: 'flag.account_customer_erased',
    account_not_allowed: 'flag.account_not_allowed',
    account_over_limit: 'flag.account_over_limit',
    // ADR 0034: a sale made while shifts are on, with no shift open.
    no_shift: 'flag.no_shift',
    // DEV-02, ADR 0025 slice 19.
    device_retired: 'flag.device_retired',
    account_currency_mismatch: 'flag.account_currency_mismatch',
    account_not_returned: 'flag.account_not_returned',
};

const TICKET_FLAGS: Record<string, MessageKey> = {
    ticket_closed: 'ticketFlag.ticket_closed',
    ticket_two_tills: 'ticketFlag.ticket_two_tills',
    ticket_approval_missing: 'ticketFlag.ticket_approval_missing',
    unknown_ticket: 'ticketFlag.unknown_ticket',
    // TKT-02, ADR 0030 part 6b.
    ticket_merge_stale: 'ticketFlag.ticket_merge_stale',
};

/**
 * A flag on an open ticket's version (App\Domain\Tickets\TicketFlag, ADR
 * 0030) in plain words.
 */
export function ticketFlagText(reason: string): string {
    const key = TICKET_FLAGS[reason];

    return key === undefined ? t('flag.other', { reason }) : t(key);
}

const STOCK_FLAGS: Record<string, MessageKey> = {
    archived_item: 'stockFlag.archived_item',
    unknown_item: 'stockFlag.unknown_item',
    not_tracked: 'stockFlag.not_tracked',
    invalid_quantity: 'stockFlag.invalid_quantity',
    reason_mismatch: 'stockFlag.reason_mismatch',
    note_missing: 'stockFlag.note_missing',
    shop_archived: 'stockFlag.shop_archived',
    unknown_person: 'stockFlag.unknown_person',
    approval_missing: 'stockFlag.approval_missing',
    unknown_adjustment: 'stockFlag.unknown_adjustment',
};

/**
 * A flag on a till's stock adjustment (App\Domain\Stock\AdjustmentFlagReason,
 * ADR 0027 part 8) in plain words.
 */
export function stockFlagText(reason: string): string {
    const key = STOCK_FLAGS[reason];

    return key === undefined ? t('flag.other', { reason }) : t(key);
}

const COUNT_FLAGS: Record<string, MessageKey> = {
    late: 'countFlag.late',
    cancelled: 'countFlag.cancelled',
    not_started: 'countFlag.not_started',
    old_round: 'countFlag.old_round',
    unknown_round: 'countFlag.unknown_round',
    other_shop: 'countFlag.other_shop',
    unknown_item: 'countFlag.unknown_item',
    not_tracked: 'countFlag.not_tracked',
    other_count: 'countFlag.other_count',
    invalid_quantity: 'countFlag.invalid_quantity',
    below_zero: 'countFlag.below_zero',
    unknown_count: 'countFlag.unknown_count',
};

/**
 * Why a till's stock count entry did not count
 * (App\Domain\Stock\CountEntryFlag, ADR 0029 part 4b), in plain words.
 */
export function countFlagText(reason: string): string {
    const key = COUNT_FLAGS[reason];

    return key === undefined ? t('flag.other', { reason }) : t(key);
}

/**
 * A flag reason (App\Domain\Sales\SaleFlagReason or ReversalFlagReason)
 * in plain words.
 */
export function flagText(reason: string): string {
    const key = FLAGS[reason];

    return key === undefined ? t('flag.other', { reason }) : t(key);
}

/** CRD-01: the account line for the receipt and the customer sheet. */
export function accountLine(balance: Money | null): string | null {
    if (balance === null) {
        return null;
    }

    if (balance.minor === 0) {
        return t('receipt.accountSettled');
    }

    return balance.minor > 0
        ? t('receipt.accountOwed', { amount: format(balance) })
        : t('receipt.accountInCredit', {
              amount: format(money(balance.currency, -balance.minor)),
          });
}

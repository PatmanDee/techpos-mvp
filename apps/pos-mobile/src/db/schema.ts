import { column, Schema, Table } from '@powersync/react-native';

/**
 * The local database (ADR 0012). Synced tables mirror the streams in
 * infra/powersync/sync-config.yaml (two streams may fill one table): integers stay integers (money in minor
 * units), numeric columns arrive as exact text, booleans as 1 or 0.
 */

const businesses = new Table({
    name: column.text,
    trading_name: column.text,
    base_currency: column.text,
    pricing_mode: column.text,
    prices_include_tax: column.integer,
    change_rounding: column.text,
    vat_registered: column.integer,
    /** POS-09: allow | warn | block a sale below zero (ADR 0027). */
    negative_stock: column.text,
});

const stores = new Table({
    business_id: column.text,
    name: column.text,
    code: column.text,
    archived_at: column.text,
});

const counters = new Table({
    business_id: column.text,
    store_id: column.text,
    name: column.text,
    archived_at: column.text,
});

const business_currencies = new Table({
    business_id: column.text,
    currency: column.text,
    is_transaction_currency: column.integer,
    smallest_cash_minor: column.integer,
    price_step_minor: column.integer,
    price_rounding: column.text,
    position: column.integer,
    archived_at: column.text,
    /** SHF-04, ADR 0034: notes and coins counted, a JSON list of minor units; null for the defaults. */
    cash_denominations: column.text,
    /** SHF-07: a difference above this needs approval; null for the default. */
    variance_threshold_minor: column.integer,
});

const roles = new Table({
    business_id: column.text,
    key: column.text,
    name: column.text,
    permissions: column.text,
    limits: column.text,
    archived_at: column.text,
});

const memberships = new Table({
    business_id: column.text,
    user_id: column.text,
    role_id: column.text,
    display_name: column.text,
    pin_hash: column.text,
    deactivated_at: column.text,
});

/* The catalogue (ADR 0025 section 7). No cost prices ever arrive. */

const categories = new Table({ business_id: column.text, name: column.text });

const products = new Table(
    {
        business_id: column.text,
        category_id: column.text,
        name: column.text,
        tax_category: column.text,
        available_for_sale: column.integer,
        tile_colour: column.text,
        tile_shape: column.text,
        tile_image: column.integer,
    },
    { indexes: { by_category: ['category_id'] } },
);

const product_variants = new Table(
    {
        business_id: column.text,
        product_id: column.text,
        name: column.text,
        sku: column.text,
        unit: column.text,
        open_price: column.integer,
        position: column.integer,
        /** 1: keeps stock; 0: a service (ADR 0027). */
        track_stock: column.integer,
        /** INV-05: low at or below this many base units, as exact text. */
        low_stock_at: column.text,
    },
    { indexes: { by_product: ['product_id'], by_sku: ['sku'] } },
);

const variant_barcodes = new Table(
    {
        business_id: column.text,
        variant_id: column.text,
        pack_id: column.text,
        barcode: column.text,
    },
    { indexes: { by_barcode: ['barcode'] } },
);

const variant_packs = new Table(
    {
        business_id: column.text,
        variant_id: column.text,
        name: column.text,
        factor: column.text,
        sold: column.integer,
        position: column.integer,
    },
    { indexes: { by_variant: ['variant_id'] } },
);

const price_levels = new Table({
    business_id: column.text,
    key: column.text,
    name: column.text,
    position: column.integer,
});

const variant_prices = new Table(
    {
        business_id: column.text,
        variant_id: column.text,
        pack_id: column.text,
        price_level_id: column.text,
        store_id: column.text,
        currency: column.text,
        price_minor: column.integer,
    },
    { indexes: { by_variant: ['variant_id'] } },
);

const tax_rates = new Table({
    category: column.text,
    rate_percent: column.text,
    effective_from: column.text,
});

const exchange_rates = new Table({
    business_id: column.text,
    store_id: column.text,
    currency: column.text,
    rate: column.text,
    effective_at: column.text,
    seq: column.integer,
});

const payment_methods = new Table({
    business_id: column.text,
    key: column.text,
    name: column.text,
    enabled: column.integer,
    currencies: column.text,
    needs_reference: column.integer,
    position: column.integer,
});

const payment_method_prices = new Table({
    business_id: column.text,
    payment_method_id: column.text,
    currency: column.text,
    type: column.text,
    percent: column.text,
    fixed_minor: column.integer,
    effective_at: column.text,
    seq: column.integer,
});

const payment_fee_rules = new Table({
    business_id: column.text,
    payment_method_id: column.text,
    currency: column.text,
    percent: column.text,
    fixed_minor: column.integer,
    business_bears_imtt: column.integer,
    effective_at: column.text,
    seq: column.integer,
});

/** National IMTT rates (ADR 0019): the fee the shop bears on electronic tenders. */
const imtt_rates = new Table({
    currency: column.text,
    rate_percent: column.text,
    effective_from: column.text,
});

const product_images = new Table({
    business_id: column.text,
    product_id: column.text,
    position: column.integer,
    width: column.integer,
    height: column.integer,
    updated_at: column.text,
});

const sales = new Table(
    {
        business_id: column.text,
        store_id: column.text,
        device_id: column.text,
        cashier_membership_id: column.text,
        receipt_number: column.text,
        currency: column.text,
        base_currency: column.text,
        rate: column.text,
        prices_include_tax: column.integer,
        subtotal_minor: column.integer,
        discount_minor: column.integer,
        cart_discount_minor: column.integer,
        tax_minor: column.integer,
        total_minor: column.integer,
        rounding_minor: column.integer,
        device_created_at: column.text,
        server_received_at: column.text,
        /** POS-12: the price level used; null for Retail. */
        price_level_id: column.text,
        price_level_approved_by_membership_id: column.text,
        cart_discount_approved_by_membership_id: column.text,
        // CRD-02, ADR 0033: who approved going over the customer's credit limit.
        credit_approved_by_membership_id: column.text,
        /** POS-07, ADR 0031: the customer attached at the till; no copy of the name. */
        customer_id: column.text,
        /** ADR 0034: the shift it was sold in; null before shifts or with none open. */
        shift_id: column.text,
    },
    {
        indexes: {
            by_time: ['device_created_at'],
            by_customer: ['customer_id'],
            by_shift: ['shift_id'],
        },
    },
);

const sale_lines = new Table(
    {
        business_id: column.text,
        sale_id: column.text,
        position: column.integer,
        item_id: column.text,
        name: column.text,
        unit_price_minor: column.integer,
        quantity: column.text,
        tax_category: column.text,
        tax_rate: column.text,
        discount_minor: column.integer,
        cart_discount_minor: column.integer,
        amount_minor: column.integer,
        tax_minor: column.integer,
        total_minor: column.integer,
        /** 1 for a method surcharge or discount line, always tax-inclusive (ADR 0009). */
        price_includes_tax: column.integer,
        /** item, custom, surcharge or method_discount (ADR 0025). */
        kind: column.text,
        note: column.text,
        /** POS-10: the till price before an override. */
        list_price_minor: column.integer,
        approved_by_membership_id: column.text,
        /** The pack sold and its units per pack, for stock (ADR 0026). */
        pack_id: column.text,
        pack_factor: column.text,
        server_received_at: column.text,
    },
    { indexes: { by_sale: ['sale_id'] } },
);

const sale_tenders = new Table(
    {
        business_id: column.text,
        sale_id: column.text,
        position: column.integer,
        kind: column.text,
        method: column.text,
        currency: column.text,
        amount_minor: column.integer,
        rate: column.text,
        in_sale_currency_minor: column.integer,
        fee_minor: column.integer,
        payment_method_id: column.text,
        /** PAY-10: transaction ID, slip or approval code, or transfer reference. */
        reference: column.text,
        /** RET-04: for an exchange credit, the refund it comes from (ADR 0026 part 9). */
        refund_id: column.text,
        server_received_at: column.text,
    },
    { indexes: { by_sale: ['sale_id'], by_refund: ['refund_id'] } },
);

const sale_change_parts = new Table(
    {
        business_id: column.text,
        sale_id: column.text,
        position: column.integer,
        kind: column.text,
        currency: column.text,
        amount_minor: column.integer,
        rate: column.text,
        in_sale_currency_minor: column.integer,
        server_received_at: column.text,
    },
    { indexes: { by_sale: ['sale_id'] } },
);

/**
 * RET-02, RET-03 (ADR 0026): refunds against a sale, from any till of the
 * business. A refund names its sale without a foreign key: it may reach
 * the server first.
 */
const refunds = new Table(
    {
        business_id: column.text,
        store_id: column.text,
        device_id: column.text,
        sale_id: column.text,
        cashier_membership_id: column.text,
        approved_by_membership_id: column.text,
        receipt_number: column.text,
        currency: column.text,
        base_currency: column.text,
        rate: column.text,
        total_minor: column.integer,
        tax_minor: column.integer,
        rounding_minor: column.integer,
        reason: column.text,
        /** WAL-03, ADR 0032: whose wallet, when the sale had no customer. */
        customer_id: column.text,
        device_created_at: column.text,
        server_received_at: column.text,
        /** ADR 0034: the shift its cash went out of. */
        shift_id: column.text,
    },
    { indexes: { by_sale: ['sale_id'], by_shift: ['shift_id'] } },
);

const refund_lines = new Table(
    {
        business_id: column.text,
        refund_id: column.text,
        position: column.integer,
        sale_line_id: column.text,
        item_id: column.text,
        pack_id: column.text,
        pack_factor: column.text,
        name: column.text,
        quantity: column.text,
        total_minor: column.integer,
        tax_minor: column.integer,
        /** 1: back to stock; 0: marked damaged. */
        restock: column.integer,
    },
    { indexes: { by_refund: ['refund_id'], by_sale_line: ['sale_line_id'] } },
);

const refund_payouts = new Table(
    {
        business_id: column.text,
        refund_id: column.text,
        position: column.integer,
        /** cash, wallet, electronic, or exchange (RET-04: put on a new sale). */
        kind: column.text,
        method: column.text,
        payment_method_id: column.text,
        reference: column.text,
        currency: column.text,
        amount_minor: column.integer,
        rate: column.text,
        in_sale_currency_minor: column.integer,
        /** RET-04: for an exchange payout, the new sale the credit pays for. */
        exchange_sale_id: column.text,
    },
    { indexes: { by_refund: ['refund_id'] } },
);

/** RET-06 (ADR 0026): a void reverses a whole sale; the sale is never changed. */
const sale_voids = new Table(
    {
        business_id: column.text,
        store_id: column.text,
        device_id: column.text,
        sale_id: column.text,
        cashier_membership_id: column.text,
        approved_by_membership_id: column.text,
        reason: column.text,
        device_created_at: column.text,
        server_received_at: column.text,
        /** ADR 0034: the shift it was voided in (RET-06: the sale's own). */
        shift_id: column.text,
    },
    { indexes: { by_sale: ['sale_id'], by_shift: ['shift_id'] } },
);

/*
 * SHF-01 to SHF-10, ADR 0034, ADR 0025 slice 17: this shop's shifts, their
 * counts and cash events. Append-only: a shift is closed by a closing
 * count (from the till, or from the office when a till is lost).
 */
const shifts = new Table(
    {
        business_id: column.text,
        store_id: column.text,
        device_id: column.text,
        opened_by_membership_id: column.text,
        device_created_at: column.text,
    },
    { indexes: { by_device: ['device_id', 'device_created_at'] } },
);

const shift_counts = new Table(
    {
        business_id: column.text,
        shift_id: column.text,
        /** open, mid, close, or office_close (written by the back office). */
        kind: column.text,
        store_id: column.text,
        device_id: column.text,
        membership_id: column.text,
        approved_by_membership_id: column.text,
        reason: column.text,
        /** The till's expected cash, JSON minor units by currency; for the server to compare. */
        expected: column.text,
        device_created_at: column.text,
    },
    { indexes: { by_shift: ['shift_id'] } },
);

const shift_count_lines = new Table(
    {
        business_id: column.text,
        count_id: column.text,
        position: column.integer,
        currency: column.text,
        denomination_minor: column.integer,
        quantity: column.integer,
        loose: column.integer,
    },
    { indexes: { by_count: ['count_id'] } },
);

const cash_events = new Table(
    {
        business_id: column.text,
        store_id: column.text,
        device_id: column.text,
        shift_id: column.text,
        /** pay_in, pay_out, drop or no_sale. */
        kind: column.text,
        currency: column.text,
        amount_minor: column.integer,
        reason: column.text,
        note: column.text,
        membership_id: column.text,
        approved_by_membership_id: column.text,
        device_created_at: column.text,
        /** SHF-03, ADR 0035: what an expense was for, and the rate then in force; else null. */
        expense_category: column.text,
        rate: column.text,
    },
    { indexes: { by_shift: ['shift_id'] } },
);

/*
 * CRD-03, ADR 0034 slice 4c: payments on account this shop's tills took.
 * The till writes the whole row; the server sends back only what the
 * cash-up needs (no customer, account amount or reference), with a
 * created_at. Until then the row counts in ACCOUNT_PENDING.
 */
const account_payments = new Table(
    {
        business_id: column.text,
        store_id: column.text,
        device_id: column.text,
        shift_id: column.text,
        customer_id: column.text,
        membership_id: column.text,
        payment_method_id: column.text,
        /** cash, ecocash, card, bank_transfer, or custom. */
        method: column.text,
        currency: column.text,
        amount_minor: column.integer,
        rate: column.text,
        account_currency: column.text,
        account_minor: column.integer,
        account_rate: column.text,
        reference: column.text,
        occurred_at: column.text,
        created_at: column.text,
    },
    { indexes: { by_shift: ['shift_id'], by_customer: ['customer_id'] } },
);

/*
 * Stage 5 slice 2b (ADR 0027 part 8): this shop's stock levels and
 * adjustments, never another shop's and never a cost. An adjustment this
 * till made has no created_at until the server's copy comes back.
 */
const stock_levels = new Table(
    {
        business_id: column.text,
        store_id: column.text,
        variant_id: column.text,
        /** Base units, exact text, may be below zero. */
        quantity: column.text,
        last_moved_at: column.text,
    },
    { indexes: { by_variant: ['variant_id'] } },
);

const stock_adjustments = new Table(
    {
        business_id: column.text,
        store_id: column.text,
        device_id: column.text,
        membership_id: column.text,
        approved_by_membership_id: column.text,
        reason: column.text,
        note: column.text,
        occurred_at: column.text,
        created_at: column.text,
    },
    { indexes: { by_device: ['device_id'] } },
);

const stock_adjustment_lines = new Table(
    {
        business_id: column.text,
        adjustment_id: column.text,
        position: column.integer,
        variant_id: column.text,
        /** Signed base units, exact text. */
        quantity: column.text,
        counted_quantity: column.text,
        created_at: column.text,
    },
    {
        indexes: {
            by_adjustment: ['adjustment_id'],
            by_variant: ['variant_id'],
        },
    },
);

/*
 * Stage 5 slice 4b (ADR 0029 part 4b): this shop's counts being counted or
 * reviewed, their items and everyone's entries. Never an expected quantity,
 * a threshold or a cost, so blind counts stay blind. An entry this till
 * made has no created_at until the server's copy comes back.
 */
const stock_counts = new Table(
    {
        business_id: column.text,
        store_id: column.text,
        number: column.integer,
        /** full | partial | cycle */
        kind: column.text,
        /** 1: nobody counting sees what was expected (CNT-04). */
        blind: column.integer,
        /** counting | review */
        status: column.text,
        note: column.text,
        started_at: column.text,
        finished_at: column.text,
    },
    { indexes: { by_store: ['store_id'] } },
);

const stock_count_items = new Table(
    {
        business_id: column.text,
        count_id: column.text,
        variant_id: column.text,
        /** CNT-07: a recount starts the next round; only the latest counts. */
        round: column.integer,
        added_during_count: column.integer,
        recount_requested_at: column.text,
    },
    { indexes: { by_count: ['count_id'] } },
);

const stock_count_entries = new Table(
    {
        business_id: column.text,
        count_id: column.text,
        variant_id: column.text,
        round: column.integer,
        /** Signed base units, exact text. */
        quantity: column.text,
        membership_id: column.text,
        device_id: column.text,
        /** Set by the server when the entry did not count. */
        flag: column.text,
        occurred_at: column.text,
        created_at: column.text,
    },
    { indexes: { by_count: ['count_id', 'variant_id'] } },
);

/*
 * Stage 5 slice 6a (ADR 0030, TKT-01 to TKT-03): this shop's open tickets
 * and those closed in the last seven days, with every version. The till
 * writes a ticket once and adds a version for each save, open, payment and
 * deletion; status and closed_at are the server's, and the till works its
 * own out from the versions (src/tickets/tickets.ts).
 */
const open_tickets = new Table(
    {
        business_id: column.text,
        store_id: column.text,
        device_id: column.text,
        /** One sequence per till (TKT-01). */
        number: column.integer,
        created_by_membership_id: column.text,
        device_created_at: column.text,
        /** open | paid | deleted | merged, from the server. */
        status: column.text,
        closed_at: column.text,
    },
    { indexes: { by_store: ['store_id'] } },
);

const open_ticket_versions = new Table(
    {
        business_id: column.text,
        ticket_id: column.text,
        /** save | open | paid | deleted | merged | split (TKT-02, ADR 0030 part 6b) */
        kind: column.text,
        based_on_id: column.text,
        /** merged: the ticket it went into; split: the ticket it came from. */
        related_ticket_id: column.text,
        device_id: column.text,
        device_name: column.text,
        membership_id: column.text,
        approved_by_membership_id: column.text,
        name: column.text,
        currency: column.text,
        /** A save's or split's cart as JSON: money in whole minor units. */
        cart: column.text,
        total_minor: column.integer,
        sale_id: column.text,
        reason: column.text,
        /** Set by the server on insert. */
        flag: column.text,
        occurred_at: column.text,
    },
    { indexes: { by_ticket: ['ticket_id'] } },
);

/**
 * Stage 6 slice 1 (ADR 0031, CUS-01 to CUS-04): what the till needs to find
 * a customer, price at their level and print their receipt. Never their
 * email, address or notes; erased customers are not sent. The till only
 * adds customers (quick-add), with device_created_at and
 * created_by_membership_id, which are local and uploaded; edits happen in
 * the back office.
 */
const customers = new Table(
    {
        business_id: column.text,
        name: column.text,
        phone: column.text,
        tin: column.text,
        vat_number: column.text,
        customer_group_id: column.text,
        price_level_id: column.text,
        /** CUS-02: the consent in force, 1 or 0, kept by the server. */
        consents_details: column.integer,
        consents_messages: column.integer,
        /** Set by the server when a second till added the same phone. */
        merged_into_id: column.text,
        archived_at: column.text,
        // CRD-01, CRD-02, ADR 0033: the credit terms, synced from the server only.
        credit_enabled: column.integer,
        credit_currency: column.text,
        credit_limit_minor: column.integer,
        credit_terms_days: column.integer,
        device_created_at: column.text,
        created_by_membership_id: column.text,
    },
    { indexes: { by_phone: ['phone'] } },
);

const customer_groups = new Table({
    business_id: column.text,
    name: column.text,
    price_level_id: column.text,
    archived_at: column.text,
});

/**
 * Stage 6 slice 2 (ADR 0032, WAL-01): each customer's store credit per
 * currency, as the server last summed it. Download only; the till adds its
 * own waiting wallet rows (wallet/wallet.ts) and never writes here.
 */
const wallet_balances = new Table(
    {
        business_id: column.text,
        customer_id: column.text,
        currency: column.text,
        balance_minor: column.integer,
        last_entry_at: column.text,
    },
    { indexes: { by_customer: ['customer_id'] } },
);

/**
 * CRD-01, ADR 0033, ADR 0025 slice 16: what each customer owes on account,
 * as the server last summed it. Download only; the till adds its own
 * waiting account rows (credit/credit.ts).
 */
const account_balances = new Table(
    {
        business_id: column.text,
        customer_id: column.text,
        currency: column.text,
        balance_minor: column.integer,
        last_entry_at: column.text,
    },
    { indexes: { by_customer: ['customer_id'] } },
);

/**
 * CUS-02: consent given or withdrawn at the till, with the wording read
 * out. Upload only: the server keeps the log, and the cached state comes
 * back on the customer row.
 */
const customer_consents = new Table(
    {
        business_id: column.text,
        customer_id: column.text,
        purpose: column.text,
        granted: column.integer,
        wording: column.text,
        membership_id: column.text,
    },
    { insertOnly: true },
);

/**
 * NOT-05 (ADR 0032 part 9): a message this till handed to WhatsApp, for the
 * business's usage count. Upload only; no number and no text.
 */
const business_messages = new Table(
    {
        business_id: column.text,
        customer_id: column.text,
        /** receipt */
        kind: column.text,
        /** wa_link: opened in the shop's own WhatsApp. */
        channel: column.text,
        sale_id: column.text,
        membership_id: column.text,
        occurred_at: column.text,
    },
    { insertOnly: true },
);

/**
 * This phone only: sales the server stored with a flag (ADR 0012), shown
 * as "Needs attention" until someone opens the sync screen.
 */
const sync_flags = new Table(
    {
        /**
         * The sale; with kind "adjustment" the adjustment, "count" the count
         * entry, "ticket" the ticket version.
         */
        sale_id: column.text,
        /** null for a sale; "adjustment" (ADR 0027), "count" (ADR 0029) or "ticket" (ADR 0030). */
        kind: column.text,
        reason: column.text,
        created_at: column.text,
        seen_at: column.text,
    },
    { localOnly: true },
);

/** This phone only: appearance, the receipt counter. */
const device_settings = new Table({ value: column.text }, { localOnly: true });

/** This phone only: what the spike measures (ADR 0013). */
const spike_metrics = new Table(
    {
        kind: column.text,
        value: column.real,
        detail: column.text,
        created_at: column.text,
    },
    { localOnly: true },
);

export const AppSchema = new Schema({
    businesses,
    stores,
    counters,
    business_currencies,
    roles,
    memberships,
    categories,
    products,
    product_variants,
    variant_barcodes,
    variant_packs,
    price_levels,
    variant_prices,
    tax_rates,
    exchange_rates,
    payment_methods,
    payment_method_prices,
    payment_fee_rules,
    imtt_rates,
    product_images,
    sales,
    sale_lines,
    sale_tenders,
    sale_change_parts,
    refunds,
    refund_lines,
    refund_payouts,
    sale_voids,
    shifts,
    shift_counts,
    shift_count_lines,
    cash_events,
    account_payments,
    stock_levels,
    stock_adjustments,
    stock_adjustment_lines,
    stock_counts,
    stock_count_items,
    stock_count_entries,
    open_tickets,
    open_ticket_versions,
    customers,
    customer_groups,
    customer_consents,
    business_messages,
    wallet_balances,
    account_balances,
    sync_flags,
    device_settings,
    spike_metrics,
});

export type Database = (typeof AppSchema)['types'];
export type SaleRow = Database['sales'];
export type MembershipRow = Database['memberships'];
export type CustomerDbRow = Database['customers'];

import { column, Schema, Table } from '@powersync/react-native';

/**
 * The local database (ADR 0012). Synced tables mirror the streams in
 * infra/powersync/sync-config.yaml: integers stay integers (money in minor
 * units), numeric columns arrive as exact text, booleans as 1 or 0.
 */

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
    position: column.integer,
    archived_at: column.text,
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
    pin_hash: column.text,
    deactivated_at: column.text,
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
    },
    { indexes: { by_time: ['device_created_at'] } },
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
        server_received_at: column.text,
    },
    { indexes: { by_sale: ['sale_id'] } },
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

/** This phone only: shop rates and the receipt counter. */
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
    stores,
    counters,
    business_currencies,
    roles,
    memberships,
    sales,
    sale_lines,
    sale_tenders,
    sale_change_parts,
    device_settings,
    spike_metrics,
});

export type Database = (typeof AppSchema)['types'];
export type SaleRow = Database['sales'];
export type MembershipRow = Database['memberships'];

-- The tables devices download (ADR 0012, ADR 0025). Run as the postgres
-- superuser, connected to the techpos database, after setup.sql and after
-- every change to sync-config.yaml or a `php artisan migrate:fresh`:
--
--   psql -U postgres -d techpos -f publication.sql
--
-- Safe to run again. Keep both lists equal to the tables in
-- sync-config.yaml; apps/platform/tests/Feature/Sync/SyncStreamsTest.php
-- fails when they drift.

GRANT SELECT ON
    businesses, stores, counters, business_currencies, roles, memberships,
    categories, products, product_variants, variant_barcodes, variant_packs,
    price_levels, variant_prices, tax_rates, exchange_rates,
    payment_methods, payment_method_prices, payment_fee_rules, imtt_rates, product_images,
    sales, sale_lines, sale_tenders, sale_change_parts,
    refunds, refund_lines, refund_payouts, sale_voids,
    stock_levels, stock_adjustments, stock_adjustment_lines,
    stock_counts, stock_count_items, stock_count_entries,
    open_tickets, open_ticket_versions,
    customers, customer_groups,
    wallet_balances, account_balances,
    shifts, shift_counts, shift_count_lines, cash_events, account_payments
TO powersync_role;

ALTER PUBLICATION powersync SET TABLE
    businesses, stores, counters, business_currencies, roles, memberships,
    categories, products, product_variants, variant_barcodes, variant_packs,
    price_levels, variant_prices, tax_rates, exchange_rates,
    payment_methods, payment_method_prices, payment_fee_rules, imtt_rates, product_images,
    sales, sale_lines, sale_tenders, sale_change_parts,
    refunds, refund_lines, refund_payouts, sale_voids,
    stock_levels, stock_adjustments, stock_adjustment_lines,
    stock_counts, stock_count_items, stock_count_entries,
    open_tickets, open_ticket_versions,
    customers, customer_groups,
    wallet_balances, account_balances,
    shifts, shift_counts, shift_count_lines, cash_events, account_payments;

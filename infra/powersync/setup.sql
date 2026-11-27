-- One-time PostgreSQL setup for PowerSync (ADR 0012). Run as the postgres
-- superuser, connected to the techpos database, with your own passwords:
--
--   psql -U postgres -d techpos -v source_password='...' -v storage_password='...' -f setup.sql
--
-- Before this: set wal_level = logical and restart PostgreSQL (README.md).

-- Replication role. BYPASSRLS because PowerSync reads every business's rows
-- and filters them per device in sync-config.yaml; this is the one role
-- allowed past row-level security, and it can only read.
CREATE ROLE powersync_role WITH REPLICATION BYPASSRLS LOGIN PASSWORD :'source_password';

-- Only the tables devices download. Keep this list, the publication and
-- sync-config.yaml in step.
GRANT SELECT ON
    stores, counters, business_currencies, roles, memberships,
    sales, sale_lines, sale_tenders, sale_change_parts
TO powersync_role;

-- PowerSync expects a publication named "powersync".
CREATE PUBLICATION powersync FOR TABLE
    stores, counters, business_currencies, roles, memberships,
    sales, sale_lines, sale_tenders, sale_change_parts;

-- PowerSync's own storage, in its own database.
CREATE ROLE powersync_storage_user WITH LOGIN PASSWORD :'storage_password';
CREATE DATABASE powersync_storage OWNER powersync_storage_user;

# 0004. Identifiers and append-only records

- Status: Accepted
- Date: 2026-11-24
- Spec: sections 7.2, 7.3, 8.1

## Decision

- Primary keys are UUIDv7, generated on the device for synced records and by the server
  otherwise. Users and businesses also use UUIDv7.
- Append-only tables are never updated or deleted: sales, sale lines, tenders, change parts,
  stock movements, cash movements, account and wallet entries, fiscal receipts, audit log.
  A mistake is corrected by a reversing row that references the original.
- This is enforced three ways: no update or delete paths in the code, a PostgreSQL trigger that
  raises on `UPDATE` or `DELETE`, and tests that prove the trigger fires.
- Status that changes over time (for example fiscal submission status, mobile money
  verification) lives in a separate append-only event table or a small mutable status table,
  never by editing the original row.
- Mutable tables use `archived_at` instead of hard deletes.
- Receipt numbers: store device prefix + counter + per-device sequence, for example
  `HRE1-POS2-000153`.
- Synced rows carry `device_created_at` and `server_received_at` (`timestamptz`).

## Consequences

Schema changes follow expand, migrate, contract over separate releases; no destructive migration
ships in the same release that stops using the old structure.

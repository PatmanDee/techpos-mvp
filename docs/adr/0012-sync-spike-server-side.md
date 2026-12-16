# 0012. Sync spike, server side: sale tables, upload, PowerSync tokens

- Status: Accepted (the spike's outcome on the phone is recorded separately when measured)
- Date: 2026-11-27
- Refines: [ADR 0004](0004-identifiers-and-append-only-records.md),
  [ADR 0006](0006-sync-and-conflicts.md)
- Spec: 7.3, 9.2, 9.3, LPV-07
- Code: `apps/platform/app/Domain/{Sales,Sync}`, `infra/powersync/`

## Context

Stage 2.5 proves the offline path end to end. The server half is built to the normal rules,
so Stage 4 extends it rather than replacing it.

## Decision

### Sale tables

- `sales`, `sale_lines`, `sale_tenders`, `sale_change_parts` and `sale_flags`: append-only
  (model guard and database trigger), forced row-level security, ids generated on the device.
- A line stores a copy of its price, tax category and tax rate at the time of sale. The
  catalogue (Stage 3) is not needed to store or check a sale, and later price changes never
  alter a stored sale. `item_id` has no foreign key until the catalogue exists.
- A sale stores its base currency and its own rate. Each tender and change part stores its
  currency, rate and converted amount (ADR 0002).
- The business, store and device come from the device token, never from the uploaded data.
- Times are stored in UTC. The database connection is pinned to UTC, whatever the server's
  own time zone.

### Upload (`POST /api/v1/sync/upload`)

- A batch of up to 500 items `{ op, table, id, data, idempotency_key, device_ts }` (spec 9.3),
  in one transaction, with a savepoint per item.
- **One local transaction on the device = one upload.** A sale and its lines, tenders and
  change must arrive in the same batch. Within it, any order works: sales are applied first.
- Every item is kept in `sync_upload_items` with its raw payload, status and reasons. A repeated
  idempotency key returns the stored result and applies nothing. Keys are per business.
- The answer is always 200 once the batch is processed: `acked` lists the ids stored, and
  `flagged` lists every `{ id, reason }`. That covers both a sale stored with a flag and an
  item refused. The device clears the whole batch on a 200 and retries only on errors.
  PowerSync completes a whole transaction at once, so per-item retries are not possible.
- Refused, and logged as a client defect: `invalid` (missing fields, a JSON float for money, a
  numeric string for an integer), `unknown_table`, `append_only` (PATCH or DELETE),
  `duplicate_id`, `unknown_sale`.
- **A completed sale is never refused once it is well formed.** After the batch is applied,
  each new sale is recomputed with the money kernel from its own stored values:
  `CartCalculator` for lines and totals, `ExchangeRates` for every conversion, and `Balance`
  for the invariant. Every difference becomes a `sale_flags` row (LPV-07). The other flags
  are: no lines, a currency the business has not enabled, an unknown cashier (stored as
  null), and a duplicate receipt number.
- Money in the payload is JSON integers; quantities, rates and tax rates are decimal strings.

### PowerSync

- **Tokens:** `POST /api/v1/sync/token` returns an RS256 JWT valid for 10 minutes, with
  `sub` = device id, `aud`, `business_id` and `store_id`. The public key is at
  `/api/v1/sync/jwks`. With no key configured the endpoint answers 503 rather than issuing
  an unverifiable token. PowerSync's docs expect `sub` to be a user. Here it is the device,
  because the token is the device's and the person is identified by PIN. No stream uses
  `auth.user_id()`.
- **Self-hosted** in Docker (`infra/powersync`). PowerSync's own state goes in a separate
  `powersync_storage` database on the same PostgreSQL 17 server, so no MongoDB is needed.
- **Replication role:** `powersync_role` has `REPLICATION` and `BYPASSRLS` and can only
  `SELECT` the published tables. This is the one deliberate exception to row-level security.
  Tenant isolation on download is enforced by the sync streams, each filtered on the token's
  `business_id`.
- **Streams** list their columns. `memberships.pin_lookup` (keyed with the server pepper) and
  the `users` table are never synced, so staff names are not on the device yet. They need a
  sync-safe source that carries no phone number or password hash.
- The public key is written into the PowerSync config by `php artisan pos:powersync-config`,
  rather than fetched by URL, because the container cannot reliably reach the Herd site.

## Consequences

- Stage 4 still owes:
  - mutable tables with per-field last-write-wins
  - clock-skew measurement and flags
  - the deactivated-device rule in ADR 0006, which conflicts with ADR 0010: deactivation
    revokes the token, so such a device cannot upload at all. Decided 2026-12-16: both stand, with
    a recovery sign-in (ADR 0006, ADR 0025 slice 19).
  - payment fees checked against fee rules
  - how much sales history a device keeps; for the spike it is the whole business
  - a migration-managed publication instead of `setup.sql`
- A sale split across two uploads is stored, but checked when its header arrives, so it is
  flagged. That is a device defect by the rule above.

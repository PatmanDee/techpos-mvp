# 0010. Tenancy, devices and PINs: implementation decisions

- Status: Accepted
- Date: 2026-11-27
- Refines: [ADR 0003](0003-tenancy.md), [ADR 0005](0005-authentication.md)
- Code: `apps/platform/app/Domain/{Tenancy,Identity,Devices,Audit}`

## Decision

### Tenant context

- `TenantContext` (one per request or job) holds the current business and person. Setting it
  sets the PostgreSQL session settings `app.business_id` and `app.user_id` used by row-level
  security, and adds both ids to the log context. Queue workers clear it before every job.
- Every tenant table has `ENABLE` **and** `FORCE ROW LEVEL SECURITY`, because the application
  connects as the table owner. The app role is `NOSUPERUSER NOBYPASSRLS`, locally and in CI.
  A test fails if either is ever false.
- Without context, the Eloquent scope adds `1 = 0` and the policies match nothing.
- `businesses` is visible as the current business or to its members; `memberships` are
  visible in the current business or as the current person's own (for a business switcher).
  `Membership::ownedByUserAcrossBusinesses()` is the only sanctioned bypass of the Eloquent
  scope, and row-level security still limits it to the current person.
- Exempt from row-level security, with the reason recorded in the guard test:
  `personal_access_tokens` (looked up before the business is known).
- Foreign keys include `business_id` (`(business_id, store_id) -> stores(business_id, id)`), so
  a row can never point at another business's row even by a bug.

### People and staff

- `users.password` is nullable. Staff added by phone have no password: they use a PIN on
  registered devices and can never sign in to the back office.
- An employee added with a phone that already has an account reuses that person and never
  renames them.
- There is no account deletion: sales and the audit log refer to users.

### Devices

- A device's code (POS1, POS2...) is unique per business, and its receipt prefix is
  **store code + device code** (e.g. `HRE1-POS2`). The spec's store + counter prefix would
  collide when two devices share a counter.
- Registration needs phone + password + a second factor: the authenticator code, a recovery
  code (used once), or a new-device code sent by WhatsApp/SMS (for managers without an
  authenticator app). The person must be an active member with `devices.manage`.
- Each device has its own Sanctum token; the token row stores the device's business, and
  finding the token sets the tenant context so the device can load.
- Deactivation revokes every token at once and is audited. The only token a deactivated device can
  get afterwards is the one-hour, upload-only one in ADR 0025 slice 19, audited as
  `device.recovery_started`. Server-side actions done from a
  device on someone's behalf verify that person's PIN on the server (5 tries a minute per
  device and person, failures audited).

### PINs

- Exactly 4 ASCII digits. Blocked: one repeated digit, straight runs up or down, and repeated
  pairs (1212, 1122).
- Two stored forms: a keyed HMAC lookup (server-only pepper `POS_PIN_PEPPER`, unique index per
  business) and a PBKDF2-SHA256 hash with a random salt (`pbkdf2_sha256$iterations$salt$hash`)
  synced to devices. The iteration count (default 60,000) is tuned in the Stage 2.5 spike so a
  2 GB Android phone checks a PIN in under 300 ms.
- Only owners and managers set PINs; only an owner may set an owner's PIN or add an owner.

### One-time codes

- 6 digits, valid 10 minutes, stored hashed, 5 attempts, at most 3 per phone and purpose in 10
  minutes. Purposes: sign-up, password reset, new device.
- Delivery is behind `SendsOneTimeCodes`: a fake in tests, the log locally, and a sender that
  refuses in production until a WhatsApp/SMS provider is configured.
- The code request endpoint always answers 202, so it does not reveal which numbers have
  accounts.

## Consequences

- `POS_PIN_PEPPER` must be set in production and never changed without re-keying every PIN.
- Every new tenant table needs `RowLevelSecurity::enableFor()` in its migration, or the guard
  test fails.

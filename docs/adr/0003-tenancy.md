# 0003. Tenancy and data isolation

- Status: Accepted
- Date: 2026-11-24
- Spec: section 8.1, 13.6

## Decision

- The tenant is the **business**. Every tenant-owned table has a non-null `business_id`.
- A person (`users`) is global and identified by phone number. Access to a business is a
  **membership** carrying a role. One person can belong to many businesses (owner of two shops,
  external accountant, onboarding agent). The starter kit's Teams are removed.
- First guard: a `BelongsToBusiness` trait applies a global scope from the current business
  context and sets `business_id` on create. Code never filters by `business_id` by hand.
- Second guard: PostgreSQL row-level security on every tenant table, using a session setting
  (`app.business_id`) set per request and per queued job. The application connects as a role
  without `BYPASSRLS`. Migrations and PowerSync replication use separate roles.
- Shared, non-tenant tables (for example `catalogue_products`, currencies) are explicitly listed.
- Each area has tests that deliberately try to read, update and create rows in another business
  through the API, through Eloquent and through raw SQL, and expect failure.

## Consequences

- Queued jobs must carry `business_id` and restore the context before touching data.
- A missing tenant context fails closed (no rows), never open.

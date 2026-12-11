# 0016. Plans, modules and licences (operator console, phase 2)

- Status: Accepted
- Date: 2026-11-27
- Refines: [ADR 0003](0003-tenancy.md), [ADR 0012](0012-sync-spike-server-side.md),
  [ADR 0015](0015-operator-console.md) (its "still to come": plans, modules, staged suspension)
- Spec: section 18 (packaging and pricing), section 13 (fiscalisation), ONB-04, ONB-07, DEV-01
- Code: `apps/platform/app/Domain/Licensing`, `app/Domain/Platform/ClientDirectory.php`,
  `app/Domain/Money/SubscriptionCharge.php`, `app/Http/Controllers/Admin/{ClientController,ClientLicenceController,PlanController}.php`,
  `app/Http/Controllers/Business/PlanController.php`, `app/Http/Middleware/EnsureLicenceAllowsChanges.php`,
  `database/migrations/2026_11_30_000001_create_licensing_tables.php`, `test-vectors/subscription.json`

## Context

Phase 1 of the console lets ZimOrbit staff add clients. To run clients from it, operators need plans,
modules and a licence per client with dates, grace and suspension. The product owner settled the
shape on 2026-11-27 (see [IDEAS.md](../IDEAS.md)) and answered four questions in this session: prices
are per shop per month, add-ons carry their own price, the Fiscal rule is enforced in both the console
and the back office, and the seed plans below.

## Decision

### Tables: global and tenant

| Table | Kind | Why |
| --- | --- | --- |
| `modules` | Global | What ZimOrbit sells; add-on prices. No business owns it. |
| `plans` | Global | Named bundles with limits and a price; only operators change them. |
| `business_licences` | Tenant: `business_id`, `BelongsToBusiness`, forced row-level security, append-only | A business's own licence history. |

`business_licences` has a cross-tenant test that expects failure (Eloquent, raw SQL read, raw insert),
and the guard test checks its row-level security like every other tenant table. The operator reads
and writes it inside the client's business context (`TenantContext::runAs`), so no new row-level
security exception was needed. `businesses.plan` from Stage 2 is no longer read; it is dropped in a
later release (expand, then contract).

### Modules

- Core (settings, shops, staff, devices) is always on. Selling (the till) and Inventory (stock) come
  with a plan. Fiscal and Messaging are add-ons.
- Add-ons have a USD price: Fiscal $10.00 per active device per month (spec 18), Messaging $0.00 per
  business until the bundles are priced. Operators edit them on the Plans page.
- Extra modules on a licence are add-ons only. To get Selling, a Stock only client changes plan.

### Plans

Prices are integer USD minor units via `brick/money`, per shop per month (spec 18). An empty limit
means no limit. Seeded:

| Plan | Modules | Shops | Devices | Staff | USD a shop a month |
| --- | --- | --- | --- | --- | --- |
| Free | Core, Selling, Inventory | 1 | 1 | 3 | 0.00 |
| Stock only | Core, Inventory | 1 | 2 | 5 | 5.00 |
| Shop | Core, Selling, Inventory | 1 | 3 | 10 | 10.00 |
| Business | Core, Selling, Inventory | 3 | 9 | 30 | 25.00 |

- Operators add, edit and archive plans. An archived plan is not offered for new or changed
  licences; clients on it keep it.
- **Changes to a plan's modules and limits apply at once to every client on it.** Each licence
  version keeps its own copy of the plan and add-on prices, so a price change reaches a client only
  when their licence is next written (renewal or any other change). Invoices (phase 3) read the copy.
- Plan edits are not checked against each client's VAT registration; removing Fiscal from a plan is
  not possible anyway, because add-ons are not part of plans.

### Licences

- One row per version: plan, add-ons, start date, end date (empty: no end), grace days (0 to 90),
  trial or not, an operator's suspension time, the copied prices, why it was written
  (`started`, `plan_changed`, `add_ons_changed`, `renewed`, `suspended`, `reactivated`), an optional
  note and who wrote it. The highest version is the current licence. Rows are never updated or
  deleted (model guard and trigger). `(business_id, version)` is unique, so two operators changing
  the same client at once cannot both win: the second is asked to reload.
- Defaults (`config/pos.php`, `licences`): Shop plan, a 30-day trial from today, 7 days of grace.
  The console's add-client form is filled in with them. Onboarding (when sign-up opens again) gets
  the same default trial.
- Businesses that existed before this change got the default trial from the day they were created,
  with Fiscal if VAT-registered.

### Status from the dates

No daily job: the status is worked out on each request from the current licence and today's date
**in Harare** (`LicenceState`).

| Status | When |
| --- | --- |
| Trial or Active | Up to and including the end date (or always, with no end date) |
| Grace | The grace days after the end date |
| Suspended | From midnight after the last grace day, or from the moment an operator suspends, whichever is first |

- Renewing sets a new end date (today or later) and grace days, ends the trial and lifts an
  operator's suspension: the client is active again.
- Reactivating lifts an operator's suspension only. Once the licence and its grace have ended, the
  console asks for a renewal instead, because the dates would suspend the client again.
- Data is never deleted, whatever the status.

### Entitlements: one place

`App\Domain\Licensing\Entitlements` answers both questions:

- **May this business use module X?** One Laravel Pennant feature per module (`module.selling`...),
  scoped to the business id and resolved from the current licence. It uses Pennant's `array` store,
  so nothing is persisted that could go stale: the value is resolved once per request or job and
  forgotten when a licence or plan changes. The `features` table stays for real feature flags.
- **May it add one more shop, device or staff member?** Active things only: shops not archived,
  devices not deactivated, people not deactivated (the owner included). `ManageStores::add`,
  `RegisterDevice` and `AddEmployee` check it inside their transaction after locking the business
  row, so two additions at once cannot both take the last place. The refusal is a validation error on
  `limit`.
- After a downgrade nothing is removed; the business just cannot add more until it is under the limit.

The back office receives the modules (`auth.modules`) and the licence (`auth.licence`) on every page.
Navigation items may name a module and are hidden without it; the roles page hides the till
permissions without Selling and the stock permissions without Inventory. Today every back-office page
is Core, so the visible effect is the roles page; Stage 3 onwards uses the same mechanism.

### A VAT-registered business that sells must have Fiscal (spec 13)

- The console refuses any licence change that leaves a VAT-registered business with Selling and
  without Fiscal (`add_ons` error).
- In the back office, turning VAT registration on is refused for a business that sells without
  Fiscal: "Ask ZimOrbit to add Fiscal to your plan first."
- Onboarding a VAT-registered business gives a trial that includes Fiscal, because a trial covers
  what the business needs and the owner cannot add it themselves. Operators adding a client do not
  enter VAT details, so the rule applies when the owner turns VAT on.
- The Fiscal module itself is Stage 9. Until then it is an entitlement and a price.

### In grace and suspended

- **Grace:** a banner in the back office counts the days of grace left. Everything works.
- **Suspended:** a banner says the back office is read-only. Pages open; any change (any non-GET
  request in the back-office group) goes back with a message (`licence.writable` middleware).
  Signing out, personal settings and switching business still work.
- **Tills:** `POST /api/v1/sync/token` answers 403 with problem type `licence-suspended`
  (ADR 0007), so PowerSync stops downloading. No new device can be registered (same 403).
  **Uploads are still accepted**: a completed sale is never refused (ADR 0006). A sale whose device
  time is at or after the start of the suspension is stored with the flag `licence_suspended` and the
  moment the suspension began.

### Offline, delayed sync and two devices

- **Offline:** a till never asks the server before selling, so it sells as before. When it next
  asks for a sync token after the suspension began, the token is refused; a token already issued
  works until it expires (10 minutes at most). Its uploads still go through.
- **Sync delayed by days:** a sale is judged by the time the device recorded, not by when it
  arrives. A sale made before the suspension and uploaded a week later is stored without a flag; one
  made after it is stored and flagged. A device with a wrong clock can be flagged wrongly; clock-skew
  flags come with Stage 4. A renewal takes effect at the next token request, with no job.
- **Two devices:** both read the same licence, so both lose their token from the same moment. One
  that is offline keeps selling until it reconnects; its sales arrive and are judged by their own
  times. Two operators changing the same licence at once: one wins, the other is asked to reload.
- The Expo app must keep uploading when the token is refused and show the `licence-suspended`
  message. This is checked in the Stage 2.5 run on a phone.

### The console

- **Plans:** each plan's modules, limits, price and number of clients; add, edit, archive; the add-on
  prices. Prices are typed as decimal strings (`12.50`) and stored in cents; never a float.
- **Adding a client:** plan, add-ons, start, end, grace days and trial, filled in with the defaults.
- **A client's page:** the licence (status, plan, modules, dates, grace, monthly charge), limits used,
  health, and the changes: change plan, add or remove add-ons, renew (new end date, grace, note),
  suspend now, reactivate; and the licence history with who did what. The monthly charge is
  `SubscriptionCharge::monthly`: the licence's plan price per active shop, Fiscal per active device,
  other add-ons once.
- **Clients list:** plan, status, days left (or grace days left) and filters for "ending within 14
  days" (`ending_soon_days`), "in grace" and "suspended", with counts.
- **Basic health** on the list and the client page: active devices, staff count, last sync (the most
  recent `devices.last_sync_at`) and last back-office visit. The visit is `memberships.last_seen_at`,
  written by `SetTenantContext` at most every 15 minutes.
- Every change is in `platform_audit_log`: `licence.<change>`, `plan.created`, `plan.updated`,
  `plan.archived`, `add_on.price_changed`. Only operators reach these routes; anyone else gets 404.

### The back office

A read-only **Plan** page for owners (`billing.manage`): the plan and its price, each module and
whether it is included, limits used, licence dates, grace and status. It opens while suspended.

### Money

`SubscriptionCharge::monthly` lives in `app/Domain/Money` with the other money rules: whole minor
units times whole numbers, so nothing is rounded. Its cases are in `test-vectors/subscription.json`,
which only PHP reads: `@pos/core` does not bill.

## Consequences

- Every new tenant table that limits or depends on a module checks `Entitlements`, never the plan
  directly.
- A plan price change reaches existing clients only when their licence is next written. Invoices
  (phase 3) must use the prices copied on the licence.
- Mutation testing for the new money function runs in CI; this machine has no coverage driver.
- `businesses.plan` is to be dropped in a later migration.
- Still to come: invoices and recorded payments (console phase 3), automatic expiry reminders
  (Stage 8), renewals by EcoCash through Paynow (Stage 7), the till's suspended message (Stage 2.5).

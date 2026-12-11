# 0014. Back-office shell and settings: translations, policies, shops, currencies, staff, roles, devices

- Status: Accepted
- Date: 2026-11-27
- Refines: [ADR 0010](0010-tenancy-devices-and-pins-implementation.md),
  [ADR 0011](0011-back-office-access.md); supersedes the `pos:set-pin` stop-gap in
  [ADR 0013](0013-sync-spike-device.md)
- Spec: ONB-02, ONB-04, ONB-07, CUR-01, CUR-02, EMP-01 to EMP-03, EMP-05, DEV-02, DEV-03, LOC-01
- Code: `apps/platform/app/Policies`, `app/Http/Controllers/Business`, `app/Http/Requests/Business`,
  `app/Domain/{Tenancy,Identity}/Actions`, `lang/en/backoffice.php`, `resources/js/hooks/use-trans.ts`,
  `resources/js/pages/business`

## Context

Stage 2 built the data and the access gates. This session made the back office usable in a browser:
ZimOrbit navigation, a dashboard, and settings pages for the Stage 2 data. Three questions were
settled by the product owner on 2026-11-27: how React strings are translated, whether a shop code
may change, and when shop exchange rates get a page.

## Decision

### Translations in React

- React strings live in Laravel's `lang/<locale>/*.php` files, the same files PHP uses. The
  `backoffice` group is shared with every Inertia page as the `translations` prop, sent once per
  visit (`Inertia::once`), not on every navigation.
- Pages call `t('backoffice.<key>', { name })` from `useTrans()`. Placeholders follow Laravel
  (`:name`, `:Name`, `:NAME`); a line with `|` is a choice picked by `count`, as in `trans_choice`.
  A missing key shows the key itself.
- Page layouts are declared outside components, so breadcrumb titles may be keys; the breadcrumbs
  component translates them.
- A Pest test fails when a key used in `resources/js` (a `t('…')` call or a `'backoffice.…'`
  string) has no English line. Keys built at run time (`` `backoffice.dashboard.counts.${key}` ``)
  are not checked by it.
- Labels the server builds (the permission matrix) come from the same file through `trans()`.

### Policies

- One policy per model in `app/Policies`, registered in `AppServiceProvider` because the models live
  under `app/Domain`. Each decides with the person's membership in the current business: its role's
  `Permission` values, and whether it is the owner role.
- Form Requests call the policy in `authorize()`; index pages call `Gate::authorize`. The actions
  keep the domain rules (the last owner, locked shop codes, PIN rules), so they hold whatever calls
  them.
- `SetTenantContext` now runs before `SubstituteBindings` (middleware priority). Route-model
  binding therefore reads inside the current business: another business's id is "not found", and a
  bound model never comes from the wrong tenant.

| Page | Permission |
| --- | --- |
| Business details, shops and counters, currencies | `settings.manage` (owners) |
| Employees and PINs | `employees.manage` (owners, managers); only an owner may change an owner |
| Roles | see: `employees.manage`; create and change: owners only |
| Devices | `devices.manage` (owners, managers) |

### Business details (ONB-02)

- Name, trading name, address, type, VAT registration, TIN and VAT number, with the same checks as
  onboarding (one shared set of rules). Turning VAT registration off clears the TIN and VAT number.
- The base currency is shown but cannot change: every stored sale and rate refers to it.
- The audit entry holds only the fields that changed; a save that changes nothing is not audited.
- The back office names the current business by its trading name when it has one.

### Shops and counters (ONB-04, LOC-01)

- **A shop's code is locked once any device has been registered to the shop, even a deactivated
  one** (product owner, 2026-11-27). The receipt prefix is shop code + device code (ADR 0010), so a
  change would make new receipt numbers differ from old ones. Before the first device it may change.
- Codes are unique in the business, archived shops included.
- A new shop gets a first counter, "Till 1", as at onboarding.
- Archiving keeps the history. The last active shop cannot be archived, nor a shop or counter with
  an active device; deactivate the device first. Device registration offers neither archived shops
  nor archived counters, and refuses them.

### Currencies (CUR-01, CUR-02)

- The currencies on offer are the onboarding list (USD, ZWG, ZAR). For each: accepted or not,
  prices in it or not, and the smallest cash denomination, as a decimal string in that currency
  (stored in minor units; empty means no cash is handled in it).
- The base currency is always accepted and priced in. Disabling a currency archives its row, so its
  settings return when it is enabled again.
- **Shop exchange rates (CUR-02) wait for Stage 3**, with the catalogue and prices that use them
  (product owner, 2026-11-27).

### Employees and PINs (ONB-07, EMP-01, EMP-03)

- Add by phone with a role (the existing `AddEmployee`), set or reset the PIN through `SetPin`,
  change the role, deactivate. The `pos:set-pin` command is removed; the Employees page replaces it.
- A person may give only active roles, and Owner only if they are an owner. The business always
  keeps an active owner, and nobody deactivates themselves.
- A PIN may be given while adding the person; if `SetPin` refuses it, nobody is added. The PIN
  boxes take digits only and offer a suggested PIN: the server draws random PINs until one passes
  the rules and is free in the business (only the server can tell, since PINs are stored as keyed
  lookups). A suggestion saves nothing and is sent with `Cache-Control: no-store`.
- Deactivating clears the PIN at once: no till accepts it after the next sync, and the PIN can be
  given to someone else. A deactivated person gets no new PIN or role.

### Roles (EMP-02, EMP-05)

- **System roles never change.** An owner who wants a different cashier makes a custom role and
  gives it to the people concerned. This replaces the earlier note that owners may edit every role
  except Owner: changing a built-in role would silently change every business's meaning of
  "Cashier", and a custom role keeps the change visible and audited.
- Custom roles: a name, any permissions except the owner-only ones (billing), a maximum discount
  (0 to 100%, up to two decimals) and a refund limit in the base currency (empty means no limit).
  Permissions are stored in the order of the `Permission` enum.
- A custom role still held by an active person cannot be archived.

### Devices (DEV-02, DEV-03)

- The list shows each device's receipt prefix, shop, counter, app version, last sync and who
  registered it. Deactivation uses the same `DeactivateDevice` action as the API: tokens revoked
  at once, audited, idempotent.
- The number of unsynced records (DEV-03) needs the device to report it; it comes with sync
  ingestion in Stage 4.

### The shell

- The sidebar shows the current business and role, with "Switch business" (the chooser) and "Add a
  business" (onboarding). Navigation lists only the pages the person may open; the server checks
  again on every request.
- The dashboard shows the business summary and a setup checklist: business details (an address),
  a shop, a PIN for every active person, a registered device, and 2FA for the person.
- `/` redirects to the dashboard or to sign-in; the starter kit's welcome page and its links are
  gone. The public website is `apps/website`.

### Offline and sync

- Every settings table here is already synced to devices (`infra/powersync/sync-config.yaml`),
  archived and deactivated rows included. A change reaches a till at its next sync; until then the
  till works with what it has. A PIN reset or a deactivated person's PIN therefore still works on a
  till that has been offline since the change. Deactivating the device is the immediate stop.
- Two people editing the same setting: the last save wins, and both saves are in the audit log.

## Consequences

- Every change to settings, staff, PINs, roles and devices writes an audit entry: `business.updated`,
  `store.*`, `counter.*`, `currency.*`, `employee.*`, `role.*`, `device.deactivated`.
- The sign-in, sign-up, onboarding, business chooser and personal settings pages still have
  hard-coded English; they move to `lang/en` the next time they are touched.
- The `backoffice` translation group grows with every page and is sent once per visit. If it gets
  large, split it into groups per area and share only the ones a page needs.
- Changing the base currency would need its own design (conversion of history is not allowed under
  ADR 0002); it is not offered.

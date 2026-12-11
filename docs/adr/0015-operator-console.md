# 0015. Operator console, demo-led onboarding and first passwords

- Status: Accepted (phase 1 built; plans, suspension and invoices follow)
- Date: 2026-11-27
- Refines: [ADR 0003](0003-tenancy.md), [ADR 0010](0010-tenancy-devices-and-pins-implementation.md),
  [ADR 0011](0011-back-office-access.md); changes spec ONB-01 (self sign-up)
- Code: `apps/platform/app/Domain/Platform`, `app/Http/Controllers/Admin`,
  `app/Http/Middleware/{EnsurePlatformOperator,EnsurePasswordIsChosen}.php`,
  `app/Console/Commands/PlatformOperatorCommand.php`, `routes/admin.php`,
  `database/migrations/2026_11_29_000001_create_platform_operator_tables.php`

## Context

Most shops book a demo before they buy. The product owner wants ZimOrbit staff to add clients
themselves and run the platform from one console: clients, packages, payments and invoices. Tills
are usually Wi-Fi tablets without a SIM, so cashiers have no phone number to give. Decided with the
product owner on 2026-11-27 (see [IDEAS.md](../IDEAS.md)).

## Decision

### Operators

- A ZimOrbit operator is an ordinary account with `users.is_platform_operator`, like Django's
  `is_superuser`. It is set only by `php artisan pos:platform-operator <phone>` (`--revoke` to
  remove), never through a web page, so a stolen back-office session cannot make an operator.
- The console lives at `/admin`. Anyone who is not an operator gets "not found". Operators must have
  2FA on before it opens.
- Every operator action, and every grant or revoke, is written to `platform_audit_log`: global,
  append-only (trigger), and never containing a password.

### Reading across businesses

- Inside the console the request belongs to no business. A new row-level security policy lets it
  **read** every row of `businesses` when the session setting `app.platform_operator` is on; it is
  `FOR SELECT` only, so writes still need the business to be the current one. The setting is turned
  on only by the operator middleware and is cleared with the rest of the tenant context.
- Anything inside a business (its owner, shops, devices) is read with `TenantContext::runAs` for
  that business, exactly as a normal request would.
- `platform_audit_log` has a `business_id` but is deliberately not row-level secured: it is the
  operators' record across businesses and no business-facing page reads it. It is listed, with this
  reason, in the guard test's exemptions.

### Adding a client

- The operator enters the business (name, trading name, type), its first shop and the owner (name,
  phone). The business is created by the same `CreateBusiness` as onboarding. The owner's phone is
  marked verified, because the operator vouches for it at the demo. A phone that already has an
  account is refused.
- **Public sign-up is off** (`POS_SIGN_UP_OPEN=false` by default). The code stays, for the Free
  plan later. The login page offers "book a demo" instead of "sign up".

### First passwords

- The owner gets a first password in the fixed format `@ZimOrbit#` + **4 random digits** (product
  owner's choice, 2026-11-27). The digits are not taken from the phone number: the phone is the
  login and is public, and whoever signs in first sets up 2FA and owns the account.
- The password is shown to the operator once, right after it is issued, to give to the client.
- It must be replaced at first sign-in, before anything else (the `password.chosen` gate), and
  cannot be reused as the new one. Choosing it counts as confirming the password, so the 2FA set-up
  that follows does not ask again.
- It stops working after 7 days (`POS_FIRST_PASSWORD_DAYS`) if unused. The operator can issue a new
  one at any time; that never turns off 2FA.

### Staff without a phone

- A phone number is optional for staff who only use a PIN on a tablet. Anyone whose role opens the
  back office needs one, because they sign in with it. A person added without a phone is always a
  new person; they cannot be found again to add to another business.

### Still to come

- Plans and modules: core always on; Selling (POS), Inventory, and add-ons (Fiscal, messaging);
  plans are named bundles that can be priced, built as per-business switches. A VAT-registered
  business that sells through ZimOrbit must fiscalise, so its POS package includes fiscal.
- Staged suspension for non-payment (trial, payment due, grace, suspended); sales made before it
  are never rejected and data is never deleted.
- Recording payments, numbered invoices with PDFs, then Paynow (Stage 7).

## Consequences

- `CreateBusiness` records `business.created` in the client's own audit log with the owner as the
  actor; the operator is recorded in `platform_audit_log`.
- The operator flag is a powerful credential: operators need 2FA, and the flag is granted only from
  the server's command line.
- Spec ONB-01 (self sign-up with a one-time code) is kept in code but switched off; turning it on
  is a config change.

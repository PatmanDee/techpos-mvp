# Ideas

Ideas from the product owner, kept so they are not lost. An idea moves into
[ROADMAP.md](ROADMAP.md) and an ADR once it is decided and scheduled. Newest first.

## 2026-11-27: Operator console, demo-led onboarding, plans and invoices

**Status: accepted.** Phase 1 (console, adding clients, first passwords, sign-up off) is built:
[ADR 0015](adr/0015-operator-console.md). Plans and modules, suspension and invoices follow.

Techpos staff need their own console to run the platform:

- **Clients are added by us, not by sign-up.** Most shops book a demo first. In the console we
  create the business, its first shop and its owner, and hand over the sign-in details. Public
  self sign-up (ONB-01) is switched off for now, not deleted, so it can return with the Free plan.
- **First password.** The owner gets an automatic first password, `@Techpos#` + 4 random
  digits, and must change it at first sign-in.
- **Manage tenants.** List all businesses with plan, status, last activity, shops and devices;
  activate, suspend and reactivate; see who the owner is.
- **Plans and modules.** Granular packages so pricing fits the client: for example stock and
  inventory only, POS (sales) only, or the full system, plus add-ons (fiscal, messaging bundles).
  The back office and the tills show only what the package includes. Note: a VAT-registered
  business that sells through Techpos must fiscalise (spec 13), so its POS package includes
  fiscal.
- **Payments and suspension.** Record payments, and suspend a business that has not paid.
  Because tills work offline, suspension is staged (trial, payment due, grace period, suspended)
  rather than an instant switch, sales made before it are never rejected, and data is never
  deleted.
- **Invoices.** The console issues professional invoices to clients: when a client is set up, and
  for each billing period. Numbered, with our business details, the plan and its price, and a PDF.

Background: Django's built-in admin with an `is_superuser` flag was attractive. Laravel has no
admin built in, but the console can be built in the same Inertia back office (or with an admin
package such as Filament). The harder part is the same in both: the console must work across
businesses without weakening the per-business data isolation (ADR 0003).

### Decided on 2026-11-27

1. First password: `@Techpos#` + 4 random digits (not the phone's last 4, which are public).
2. Operators: a flag on the existing accounts, set only from the command line.
3. Packages: modules plus named plans that bundle them.

## 2026-11-27: Tablets and staff without phone numbers

**Status: done** (ADR 0015): the phone is optional for till-only staff.

Tills are usually Wi-Fi tablets with no SIM. The owner signs the tablet in once; after that
cashiers unlock it with their 4-digit PIN, with shift management (Stage 6). Cashiers therefore
must not need a phone number: today the Employees page requires one. Change: a phone number
is optional for staff who only use a PIN; it is needed only for people who sign in to the back
office.

## 2026-11-27: Receipt settings page

**Status: proposed for the next back-office work.**

A Receipt page in the back office (ONB-08, RCP-03): logo, business details, VAT number, footer
text, returns policy, WhatsApp number, with a live preview of a sample split-currency receipt at
58 mm and 80 mm. The till apps print from the same settings later.

## 2026-11-27: Start Stage 3 back-office work before the phone spike

**Status: waiting for a decision.**

The roadmap holds Stages 3 to 8 until the phone sync spike passes. Since the phone is delayed,
the back-office side of Stage 3 (products, prices, tax set-up) could start now, holding anything
that changes device sync until the spike is done.

# Build roadmap

Source of truth for scope: [POS_SaaS_Specification_v3.0.docx](POS_SaaS_Specification_v3.0.docx).
Decisions that refine or override the spec are recorded in [docs/adr](adr/README.md).

Launch target: **1 June 2027**. We build the server side (API and data) first, test first (red, green, refactor), on
short-lived branches that are reviewed before merging to `main`.

Every stage ends with: all tests green on PostgreSQL, Larastan clean, Pint clean, and the ADRs and
this file updated if a decision changed.

---

## Stage 0: Foundations

- Monorepo: Laravel in `apps/platform/`, pnpm workspaces (`apps/*`, `packages/*`). **Done.**
- Pest replaces PHPUnit; tests run against real PostgreSQL (`techpos_test`), never SQLite. **Done.**
- CI: PostgreSQL service, Pint, Larastan, `vp check`, `tsc`, Pest, `composer audit`, `pnpm audit`. **Done.**
- Larastan: level max for new code (`phpstan-strict.neon`), level 7 for starter-kit code. **Done.**
- Mutation testing on `app/Domain/Money` only. **Done**; Infection was replaced by Pest's
  mutation plugin (covered-only score >= 95) on 2026-12-10, see the ADR 0008 amendment.
- Pest architecture tests: no debug calls, strict PHP, security preset, money kernel free of
  Laravel. **Done.**
- `/api/v1` with RFC 9457 problem details, OpenAPI 3.1 generated from code (Scramble). **Done.**
- App version headers and minimum-version gate (426 Upgrade Required). **Done.**
- Feature flags: Laravel Pennant installed with the database store. **Done**; flags are scoped to
  the business in Stage 2.
- Structured log context: `request_id`, `app_platform`, `app_version`. **Done**; `business_id`
  and `device_id` are added in Stage 2.
- `CLAUDE.md`, ADRs, issue template with the three offline questions, PR checklist. **Done.**

## Stage 1: Money kernel (pure PHP, no database)

Everything in `app/Domain/Money`, with no Laravel dependency. Rules from [ADR 0002](adr/0002-money-and-currencies.md)
and [ADR 0009](adr/0009-money-kernel-rules.md).

**Status: built and passing**, all acceptance tests (a) to (i) included. Mutation testing runs
in CI (PCOV); it has not yet been run locally because this machine's PHP has no coverage driver.

- `Money` and `Currency` built on `brick/money`; integer minor units, never floats.
- `ExchangeRate` (shop rate per currency against the base currency, 6 decimals), cross rates.
- One function each for: rounding, tax, currency conversion, cash denomination rounding,
  method surcharge or discount, payment fee, weighted average cost, receipt number.
- Cart totals: lines, line and cart discounts, price levels, VAT-inclusive tax per category on
  the receipt total, allocated to lines.
- Tender and change engine: any mix of enabled currencies and methods, change in any enabled
  currency or split, or credited to the wallet; rounding lines; per-currency drawer effects.
- Shared JSON test vectors in `test-vectors/`, later reused by `@pos/core`.
- Property-based tests (thousands of random carts and tenders always reconcile).
- Mutation testing with a minimum score.

**Acceptance tests.** Shop rates: 1 USD = 40 ZWG, 1 USD = 20 ZAR.

| # | Scenario | Expected |
|---|---|---|
| a | Cart USD 9.50, pays USD 10 note, change USD 0.50 given as ZWG | Change ZWG 20.00; sale balances to zero |
| b | Same sale, change given as ZAR | Change R10.00; sale balances to zero |
| c | Cart USD 12.00, pays USD 10 cash + R40 cash | Balances exactly, no change |
| d | Cart USD 12.00, pays USD 10 + R50 (= USD 2.50) | Change USD 0.50 = ZWG 10 + USD 0.25 to wallet |
| e | Change in a currency whose smallest denomination forces rounding | Rounding line stored; drawer totals per currency correct |
| f | Refund of a mixed-currency sale | Uses the rates stored on the original sale and tenders |
| g | Spec A.2: USD 10.00 paid USD 5 cash + ZWG 130 EcoCash at 26 | Zero balance, both tenders in their own currency totals |
| h | Spec A.2: USD 2.00 item, 3% EcoCash surcharge | Payment screen total USD 2.06; surcharge stored as a line |
| i | Spec A.2: 2% fee on USD electronic tenders, USD 50 EcoCash sale | Tender fee USD 1.00 |

## Stage 2: Tenancy, identity and devices

Rules from [ADR 0003](adr/0003-tenancy.md), [ADR 0005](adr/0005-authentication.md),
[ADR 0010](adr/0010-tenancy-devices-and-pins-implementation.md),
[ADR 0011](adr/0011-back-office-access.md) and [ADR 0014](adr/0014-back-office-settings.md).

**Status: built and passing.** Teams removed, phone sign-in, tenancy with forced row-level
security, roles and permissions, append-only audit log, one-time codes, employees and PINs,
device registration and remote deactivation, phone verification at sign-up, password reset by
one-time code, mandatory owner 2FA (authenticator app), choosing the current business, and
the onboarding form with TIN and VAT validation.

**Back office usable end to end** (ADR 0014). Every sign-up, sign-in, 2FA, password reset and
business-switch flow was walked in a real browser on 2026-11-27. ZimOrbit navigation with the
business switcher; a dashboard with the business summary and a setup checklist; settings pages,
each behind a policy and audited: business details (ONB-02), shops and counters (ONB-04, shop
codes locked once a device uses them), currencies (CUR-01), employees with PINs, role changes and
deactivation (ONB-07, EMP-01, EMP-03; replaces `pos:set-pin`), custom roles with limits (EMP-02,
EMP-05) and devices with remote deactivation (DEV-02). React strings go through
`lang/en/backoffice.php`.

**Operator console, phase 1** ([ADR 0015](adr/0015-operator-console.md)): ZimOrbit staff add
clients after a demo at `/admin` (business, first shop, owner with an `@ZimOrbit#` first password
that must be changed), public sign-up switched off, an operators' audit log, and staff without a
phone for till-only tablets.

**Operator console, phase 2: plans, modules and licences** ([ADR 0016](adr/0016-plans-modules-and-licences.md)).
**Status: built and passing.** Global `plans` and `modules`; an append-only, row-level secured
licence per business (plan, add-ons, dates, grace days) with a price copy on every version. The
status follows the dates in Harare (trial or active, grace, suspended) with no daily job. One
`Entitlements` service: modules through Pennant scoped to the business, and the shop, device and
staff limits enforced when adding a shop, registering a device or adding an employee. A
VAT-registered business that sells must have Fiscal. In grace, a banner counts the days left;
suspended, the back office is read-only, sync tokens and new devices are refused, and uploads are
still stored, flagged when made after the suspension. Console: manage plans and add-on prices;
choose the licence when adding a client; change plan, add-ons, renew, suspend and reactivate on the
client's page, with the licence history; the clients list with plan, status, days left, filters and
basic health (devices, staff, last sync, last back-office visit). Back office: a read-only Plan page
for owners. Next: invoices and recording payments (console phase 3, see [IDEAS.md](IDEAS.md)).

Carried forward, not blocking Stage 2.5:

- 2FA by WhatsApp or SMS code at sign-in, once a messaging provider exists (ADR 0011).
- `device_id` in the log context for web requests (promised in Stage 0). Pennant scoped to the
  business is done for modules (ADR 0016).
- Drop the unused `businesses.plan` column (contract step after ADR 0016).
- The till's handling of a refused sync token (`licence-suspended`): keep uploading, show the
  message. Part of the Stage 2.5 phone run.
- An account-level security log for password resets and phone verification (ADR 0011).
- The sign-in, sign-up, onboarding, business chooser and personal settings pages still have
  hard-coded English; they move to `lang/en` when next touched (ADR 0014).
- Assigning employees to stores and counters (EMP-04), reactivating a deactivated employee, and
  the unsynced-records count on the devices page (DEV-03, needs Stage 4).
- Shop exchange rates (CUR-02): done in Stage 3c (ADR 0018).

- Remove the starter kit's Teams.
- Businesses, stores, counters; users with memberships in many businesses; roles, custom roles,
  permission matrix and permission limits (EMP-01 to EMP-05).
- `BelongsToBusiness` global scope plus PostgreSQL row-level security; tests that try to read and
  write another business's data and must fail.
- Back office: phone number + password; mandatory 2FA for owners (authenticator app or OTP) with
  recovery codes. OTP by WhatsApp with SMS fallback, only for sign-up, password reset and new device.
  Messaging behind an interface with a fake.
- Device registration: owner signs the POS app in once (password + 2FA on a new device), binds it
  to a store and counter, receives a device token and device prefix.
- 4-digit PINs: unique per business, obvious PINs blocked, set and reset by owner or manager,
  delivered to devices only as salted hashes. Failed-PIN events are audited; repeated failures
  alert the owner.
- Remote deactivation (DEV-02). Signing a till out, and sending a retired till's unsent sales: built 2026-12-16
  (ADR 0025 slice 19).
- Append-only audit log, protected by a database trigger.
- Onboarding basics: business details with TIN and VAT validation, enabled currencies, first store.

## Stage 2.5: End-to-end offline sync spike

Proves the riskiest path before we build the rest on top of it.

**Status: passed on 2026-12-09** on a 3 GB Android 10 tablet: offline PIN unlock, offline
split-currency sales and idempotent upload, results in ADR 0013. Carried forward, not blocking
Stage 4: the sale arriving on a second device, and PIN time and memory on a 2 GB phone.

Server side built and passing ([ADR 0012](adr/0012-sync-spike-server-side.md)):
append-only sale tables, idempotent `POST /api/v1/sync/upload` with server recompute and
flags, `POST /api/v1/sync/token` and the JWKS, and the PowerSync Docker setup in
`infra/powersync`. Device side built ([ADR 0013](adr/0013-sync-spike-device.md)):
`@pos/core` passing every shared test vector, and the Expo app in `apps/pos-mobile`
(register, PIN unlock offline, split-currency sale, sync). Local PowerSync runs in Docker
(`infra/powersync`). While waiting for a device, the
back-office pages for Stage 2 data were built (see Stage 2); PINs for the spike are now set on the
Employees page.

- Minimal Expo screen: owner signs the device in once; cashier unlocks with a 4-digit PIN offline.
- Sells one item offline with a split-currency payment.
- Syncs through PowerSync (self-hosted locally) and `POST /api/v1/sync/upload`.
- The sale appears on a second device.
- Measured on a low-end (2 GB RAM) Android phone: sale time, memory, sync time, payload size.
- Outcome recorded as an ADR. Stages 3 to 8 start only after this passes.

## Stage 3: Catalogue and pricing data

Built in slices, back office first; nothing goes to the tills until the phone spike passes.

- **3a Products: built and passing** ([ADR 0017](adr/0017-catalogue-products-prices-and-vat-rates.md)).
  National VAT rates kept by ZimOrbit (scheduled from the console), categories, Retail, Wholesale and
  custom price levels, products with variants, SKUs and barcodes (GS1 check digits), prices per
  level and currency, cost price per variant, margin and below-cost warning, price history.
- **3b Units, packs, open prices, tiles and images: built and passing** ([ADR 0020](adr/0020-units-packs-open-prices-tiles-and-images.md)).
  A base unit per variant from a fixed list (each, kg, g, litre, ml, metre; decimals only for
  measures); packs on the variant (a name and factor, sold or bought, own barcodes and optional
  prices, else the single price times the factor, with a below-cost warning); open-price items
  typed at the till; a till button per product (12 colours, square or round, or the first image);
  up to 5 images per product re-encoded to WebP with thumbnails on a private disk. The pack price
  rule is shared with `@pos/core` through `pack-prices.json`. Scale barcodes (PRD-05) and bundles
  (PRD-07) are P2; stock in packs and units on sale lines come with Stage 5.
- **3c Exchange rates and derived prices: built and passing** ([ADR 0018](adr/0018-exchange-rates-and-derived-prices.md)).
  Shop exchange rates per currency for the business, with optional per-shop rates, starting now or
  at a later Harare time, never edited; a second confirmation for a change of more than 20%; the
  `rates.manage` permission; the pricing mode (typed, or worked out from the main currency with typed
  prices overriding); a price step and direction per currency; worked-out prices shown on the
  product form; the setup checklist step. The lookup rule is shared with `@pos/core` through new
  test vectors. Still to come: the RBZ reference rate (fetched daily, adopted with one tap,
  optional margin) behind an interface; prices per shop moved to 3e.
- **3d Payment methods, fees and prices per method: built and passing** ([ADR 0019](adr/0019-payment-methods-fees-and-method-prices.md)).
  Built-in methods (cash, card, bank transfer, EcoCash, OneMoney, account, store credit) turned on or
  off with their currencies and reference; custom methods added, renamed and archived; only cash gives
  change. A surcharge or discount per method and sale currency (CUR-09) and fee rules per method and
  tender currency (PAY-12), both dated like exchange rates and never edited. Fee rules record only
  what the business pays: the provider's fee, and IMTT at the national rate ZimOrbit keeps (console
  IMTT rates page) when the business bears it, each rounded on its own. The `payments.manage`
  permission (owners), the Selling module, the setup checklist step (ONB-09). New shared vectors
  `payment-fees.json` and `method-prices.json` pass in PHP and `@pos/core`. Wiring into sales and
  tenders comes with Stage 5; Paynow and EcoCash with Stage 7.
- **3e part 1: prices per shop, bulk edit and list pages: built and passing** ([ADR 0021](adr/0021-shop-prices-bulk-edit-and-product-pages.md)).
  A shop's own price per level and currency (LOC-01), on singles and packs, laid over the business
  price before the usual lookup (`withShopPrices`, shared through `shop-prices.json`), entered on the
  product form when the business has two or more shops and kept in the price history with the shop.
  The products list has pages of 50 with the filters kept. Bulk edit (PRD-14): tick products or take
  every product listed, then set or clear the category and change one price (level, currency,
  business or one shop) by a percentage or amount rounded to a chosen step, or to an exact price,
  packs' own prices too when asked; a preview first, then one transaction of up to 5,000 variants,
  every price in the history and one audit entry. `price-adjustments.json` (server only).
- **3e part 2: CSV import: built and passing** ([ADR 0022](adr/0022-csv-product-import.md)). A template
  with a column per price level and currency and optional pack columns; up to 500 rows and 1 MB a file
  (measured at about 11 ms a row a step); rows matched by SKU, else barcode, update only their filled
  cells, other rows create products; every product saved through `SaveProduct`, each in its own
  savepoint; a preview that saves nothing, then the good rows imported and the bad ones downloadable
  as a CSV with the error; one `product.imported` audit entry; previews not imported expire after a
  week. The shared barcode catalogue's rules are decided in the same ADR.
- **3e part 3: the shared barcode catalogue: built and passing** ([ADR 0023](adr/0023-shared-barcode-catalogue.md)).
  A global `catalogue_products` table (identity only) and row-level secured suggestions. Every manufacturer's GS1
  barcode a business saves on the form or in an import is its suggestion (restricted-circulation and shop codes, and
  pack barcodes, never are); published once 3 businesses give the same name by key, counted in the database without
  revealing who; an operator's entry always wins. Console: entries, suggestions with who suggested what, publish, edit
  or reject, and a CSV upload of up to 5,000 rows. The product form prefills the name (brand, name, size) and the
  category of the same name for a new product's barcode, or names the product that already has it. Owners may opt
  out in Business details, which removes their suggestions. No images; Q8 (partnerships) still open.

Stage 3 back-office slices are done. Still to come in Stage 3: the RBZ reference rate (3c).

Items, variants, barcodes, units and conversions, price levels, prices per currency, level and
store, tax categories and dated rates, payment methods, fee rules and surcharge rules (dated),
currencies and shop exchange rates, RBZ reference rate, price history, shared barcode catalogue,
CSV import.

## Stage 4: Sync ingestion

`POST /api/v1/sync/upload` per spec 9.3 and [ADR 0006](adr/0006-sync-and-conflicts.md):
idempotency store, ordered batches, PUT-only on append-only tables, per-field last-write-wins on
device time, server recompute and mismatch flags, clock-skew flags, deactivated-device rules,
`POST /sync/token`, PowerSync sync rules. Offline scenario tests from spec 15.2.

The till app is built in this stage too, by [ADR 0025](adr/0025-till-app-design.md), in slices:

- **Slice 1: catalogue on the till, Unlock and Sell: built, tests passing, tablet check pending.**
  - PowerSync streams for the device's business: the business row (base currency, pricing mode,
    tax setting), categories, products, variants, barcodes, packs, price levels, tax rates, payment
    methods, method prices, fee rules and image metadata. Variant prices and exchange rates come in
    two streams each: the business's rows and the till's own shop's, never another shop's. Columns
    are listed and archived rows left off. No cost price goes to a till (`SyncStreamsTest` runs
    every stream against PostgreSQL and checks this).
  - `infra/powersync/publication.sql` holds the published tables and grants, kept in step with the
    streams by the same test.
  - `memberships.display_name` gives the till staff names for the initials tiles without syncing
    `users`.
  - One price function for the till: `Pricing::forTill` and `tillPrice` in `@pos/core`, with
    `till-prices.json`.
  - `ratesInForce` in `@pos/core` picks the dated rate as `CurrentRates` does, with
    `rates-in-force.json`, which PHP runs through `CurrentRates`.
  - `packages/tokens`: Sneat colours, radius, shadows, spacing, tile colours and the five initials
    tints, with a test against `app.css`, `lib/tint.ts` and the tile picker.
  - `apps/pos-mobile` on Expo Router, Public Sans and lucide icons:
    - bottom tabs under 840 dp and a rail from 840 dp, with the cart pane from 600 dp;
    - a calm sync pill that counts sales, with PowerSync logging at debug level;
    - an Unlock screen with initials tiles and a PIN pad;
    - a Sell screen with FTS5 search by name, SKU and barcode, Favourites (this till's most sold
      items) and category chips, priced tiles, and a cart bar or pane with steppers;
    - an idle lock after 2 minutes, and after 30 seconds in the background;
    - Sales grouped by day, and More (sync, lock, appearance, about, spike measurements).
  - Pay is still the spike's cash screen, now charging the real cart.
- **Slice 2: Pay and Done: built, tests passing, emulator and tablet check pending.**
  - Pay (POS-08, CUR-05 to CUR-09): the amount due large, with the balance in the other
    currencies; currency and method chips from the synced payment methods, cash first; the
    method surcharge and the fee the shop pays shown before tender; quick-cash buttons (the exact
    amount, then the next notes up) and a keypad; each tender a removable line; "Still to pay" or
    "Change" live; change in any currency with cash, split across currencies, rounded to the
    smallest cash; one filled button, Complete sale.
  - Done (RCP-04): tick, receipt number, change to give in large type, tenders with their rate;
    New sale; Print and Send shown, waiting for their stages.
  - Sales rows show the icons of the methods paid by.
  - Money kernel, both sides with shared vectors: `QuickCash` and `quickCash` with the notes per
    currency (`quick-cash.json`); `MethodPrice::portionPaidBy` and `methodPortion`, the portion
    of the balance a tender pays with its method price (`method-portions.json`);
    `Settlement::remainingIn`, the balance in another currency rounded up (`settlement.json`).
  - A method surcharge is stored as its own tax-inclusive, standard-rated sale line:
    `sale_lines.price_includes_tax` (expand only), read by `CheckSale`. `sale_tenders` gains
    `payment_method_id` for custom methods. The national IMTT rates stream to tills.
  - Not in slice 2: method discounts (applied in slice 3), tender references, the receipt view.
- **Slice 3: the line sheet, "+ Amount", cart discount, price level and method discounts: built,
  tests passing, emulator and tablet check pending.**
  - Line sheet (POS-04, POS-05, POS-10), from a cart line or a long-pressed tile: quantity with a
    stepper and keypad (decimals only for measured units), single or pack priced by `tillPrice`,
    a note, a line discount as a percentage or an amount, a price override, remove.
  - "+ Amount" (POS-06): a named custom amount on the keypad, standard-rated unless the cashier
    picks another VAT category.
  - Cart discount (POS-05) and price level chips (POS-12, repricing with `tillPrice`).
  - Role limits on the till: a discount above the role's maximum, an override without "Override
    prices" or a level without "Change price level" needs a manager's PIN, checked offline.
    `CheckApprovals` checks the same on arrival and flags `approval_missing`;
    `AuditSaleApprovals` writes `sale.price_overridden`, `sale.discount_approved`,
    `sale.cart_discount_approved` and `sale.price_level_approved` (Activity, under Sales).
  - Method discounts applied (CUR-09): one negative, tax-inclusive line per VAT category.
  - Money kernel, both sides with shared vectors: signed allocation weights
    (`allocation.json`); adjustment lines that may be negative and take no cart discount
    (`cart.json`); `Discount::withinLimit` and `discountWithinLimit` (`discount-limits.json`);
    `MethodPrice::discountLines` and `methodDiscountLines` (`method-discount-lines.json`); a
    method discount in `settlement.json`.
  - Expand-only columns: `sale_lines.kind`, `note`, `list_price_minor`,
    `approved_by_membership_id`; `sales.price_level_id`, `price_level_approved_by_membership_id`,
    `cart_discount_approved_by_membership_id`.
- **Slice 4: payment method tiles and tender references: built, tests passing, emulator and
  tablet check pending.**
  - Pay (PAY-01, PAY-05 to PAY-08): method tiles in a wrapping grid, 2 columns on a phone and 4
    where they fit, never scrolling sideways; Cash, EcoCash, Card and Bank transfer first; a logo
    or lucide icon over the name and the price change (CUR-09) small underneath; disabled when the
    method does not take the currency. Currency and change chips wrap.
  - One logo map (`src/till/method-logos.ts`) for tiles, tender lines and Sales rows. The EcoCash
    logo ships at 1x, 2x and 3x (`assets/methods/`); no brand mark is drawn.
  - Tender references (PAY-10): a field on the tender line for electronic methods whose
    `needs_reference` is on; Complete sale waits for it. Stored in `sale_tenders.reference`
    (expand only); a missing one flags `reference_missing` on arrival (`CheckReferences`), never
    refuses the sale.
- **Slice 5: every category on Sell, the keypads and the ZimOrbit logo: built, tests passing,
  checked on the emulator at 360 × 640 dp and font scale 1.3 (Unlock); a native build, the
  tablet and dark mode pending.**
  - Category chips (POS-03): every synced category gets a chip, in the back office's order (by
    name), even with no product on the till yet; an empty one says so above the "+ Amount" tile.
    `buildCatalogue` (`src/catalogue/build.ts`) is pure and tested. The missing chips came from a
    dev database without the slice 3 and 4 migrations: every upload failed, so PowerSync held
    back the catalogue download, and the till hid the category it thought was empty.
  - Keypads in the Sneat look: 56 dp amount keys and 64 dp round PIN keys with a soft primary
    pressed state, the point or 00, 0 and a lucide Delete key; a right-aligned amount display with
    the code muted, a caret and a soft underline; a short haptic tap (`expo-haptics`). `typeKey`
    and the other typing rules are unchanged; "00" is two presses of "0".
  - The ZimOrbit logo on Unlock and in More → About, light and dark copies at 1x, 2x and 3x; the
    app icon, adaptive icon, themed icon and splash (`expo-splash-screen`) made from the logo mark.
  - Needs a new EAS development build: `expo-haptics` and `expo-splash-screen`, and the icons.
- **Slice 6: the logo centred on Unlock, the boot screen and the splash: built, checked on the
  emulator at 1080 × 2400 and at 360 × 640 dp with font scale 1.3; the new splash shows after
  the slice 5 native build.**
  - A stacked launch logo centred above "Who's selling?"; the horizontal logo centred above the
    PIN dots and keys; the header back to names and sync pill.
  - The boot screen shows the launch logo centred on the page colour, light or dark.
  - Splash images sized for Android 12+'s circle, with a dark splash.
- **Slice 7: barcode scanning, Sell tile thumbnails and the receipt view: built, tests passing,
  checked on the emulator (360 × 640 dp at 1.3, light and dark, tablet width); the camera needs
  the native build.**
  - Scanning (POS-02): a hidden scanner input for keyboard-wedge, Bluetooth, USB and built-in
    scanners that never opens the soft keyboard; a camera scanner (`expo-camera`) that stays open
    for a basket; one offline lookup (barcode, its UPC-A or EAN-13 twin, then an exact SKU) where a
    pack adds its pack, an open price asks for the price, an unknown code says so and offers search,
    and a picker opens only when the till briefly has two matches.
  - Thumbnails (PRD-15): `GET /api/v1/catalogue/images/{image}/thumb` for active devices, scoped to
    the business, with an ETag (Pest: `TillThumbnailsTest`, including a cross-tenant 404); the till
    keeps each tile's first image in its own files and falls back to the plain tile.
  - Sales and receipts (RCP-05): this till's sales, 100 at a time; a receipt read only from the
    stored rows, in the Sneat look, full screen on phones and beside the list from 840 dp; flag
    reasons in plain words on the receipt and More → Sync.
  - Needs a new EAS development build for `expo-camera` (the same build as slice 5).
- Later slices: reprint and resend (RCP-01, RCP-02) and reference verification with providers
  (Stage 7).

## Stage 5: Sales and stock

Sales, lines, tenders and change; refunds and exchanges at stored rates; voids with manager
approval; open tickets; stock ledger; adjustments; stock takes with several devices; suppliers;
goods received with weighted average cost; WhatsApp supplier order.

- **Slice 1: refunds and voids: built, tests passing, emulator and tablet check pending**
  ([ADR 0026](adr/0026-refunds-voids-and-ledgers.md), till slice 8 in
  [ADR 0025](adr/0025-till-app-design.md)).
  - Refund kernel (RET-02, RET-03): `Refund::lines` and `refundLines` share each line by
    cumulative quantity, and surcharges and method discounts in proportion.
    `Refund::withinLimit` applies role limits (EMP-05) at the sale's stored rate.
    `Balance::isPaidOut` and `Drawer` were added. New vectors: `refunds.json`,
    `refund-limits.json`, `refund-payouts.json`. Mutation score 98.98%.
  - Server: `refunds`, `refund_lines`, `refund_payouts`, `sale_voids` and `reversal_flags` come
    in through sync upload.
    - Uploads are idempotent; mismatches are flagged, never rejected.
    - A refund or void that arrives before its sale is flagged `original_missing`, then checked
      again when the sale arrives.
    - Movements: stock ledger (`stock_movements`) and cash ledger (`cash_movements`) for sales,
      refunds and voids. Sale lines carry `pack_id` and `pack_factor`.
    - Audit entries are shown under Sales in Activity.
    - Pest: `RefundsAndVoidsUploadTest`, `RefundRulesTest`.
  - Wallet refunds are behind the Pennant flag `RefundToWallet` (off until Stage 6); the till
    reads it from `GET /api/v1/device`.
  - Void (RET-06): on the till that made the sale, the same Harare day (until Stage 6 shifts),
    always with a manager's PIN. It is a reversing record.
  - Till:
    - Refund from the receipt: pick quantities, mark items damaged, pay back in cash,
      electronic (with references) or wallet at the stored rates, with approval above the limit.
    - The void sheet.
    - Refunds and the void shown on the receipt.
- **Slice 2a: stock levels and adjustments in the back office: built, tests passing**
  ([ADR 0027](adr/0027-stock-levels-and-adjustments.md)).
  - Ledger (INV-01, INV-02): `StockLedger::move()` is the only writer of `stock_movements`. In
    the same statement it adds each movement to `stock_levels`, a running total per shop and
    variant. `stock:rebuild-levels` rebuilds the levels from the movements, and the migration
    backfills them. Sales, refunds and voids now go through the ledger. Movements carry the
    person (`membership_id`) and the unit cost.
  - Adjustments (INV-03, INV-04): `stock_adjustments` and `stock_adjustment_lines` are
    append-only. There are 7 reasons, opening stock included. Each line is add, remove or "set
    the count to"; only opening stock and corrections may set the count, and the server works
    out the difference under a row lock. The form makes the id (UUIDv7), so saving twice saves
    once. Every adjustment writes a `stock.adjusted` audit entry, shown under Stock in Activity.
  - Valuation: `StockValue` (in `app/Domain/Money`) values quantities at unit cost. New vectors:
    `stock-values.json`.
  - Products (INV-05): each variant has "Track stock" and "Low stock at". A variant's unit is
    locked once its stock has moved (ADR 0020).
  - Back office, in a new Stock sidebar group (Inventory module):
    - Stock levels: figures, stock value at cost, filters, sort.
    - Each item's stock: by shop, with every movement, filtered by shop, type, person and dates.
    - Adjust stock: review first, then save.
    - The adjustments list and each adjustment.
    - The bell and the sidebar badge count items below zero or running low (INV-06).
    - Values show only to people who may see costs.
  - Pest: `StockLedgerTest`, `StockAdjustmentsTest`, `StockLevelsPageTest`, `StockSettingsTest`,
    `StockValueTest`.
- **Slice 2b: stock on the till: built, tests passing, emulator check pending**
  ([ADR 0027](adr/0027-stock-levels-and-adjustments.md) part 8, [ADR 0025](adr/0025-till-app-design.md) slice 9).
  - Levels on the till (INV-01): `stock_levels` syncs for the till's own shop, with no cost. The
    till shows the synced level less its own waiting sales, refunds, voids and adjustments,
    labelled "as of last sync".
  - Selling below zero (POS-09): a business setting, `negative_stock` (allow, warn, block,
    default warn), on Business details. The till warns or blocks before Complete sale; block has
    no override (a manager adds stock first). The server never refuses the sale: in block mode it
    flags it `stock_below_zero`.
  - Stock tab (INV-03), behind the `TillStock` Pennant flag and the Inventory module: search or
    scan, filter by status, and add or remove one item with a reason. People without
    `stock.adjust` need a manager's PIN (offline).
  - Upload: `stock_adjustments` and `stock_adjustment_lines` go through sync upload, idempotent by
    the till's UUIDv7, through `AdjustStock::fromTill` and the ledger, carrying `device_id` and
    `approved_by_membership_id`. Problems are flagged in the new append-only
    `stock_adjustment_flags`, never refused; the back office shows "Needs attention".
  - Tidy-up from 2a: "Choose a shop" and "Choose a reason" placeholders on Adjust stock.
  - Pest: `TillStockAdjustmentsUploadTest`, `NegativeStockTest`, `SyncStreamsTest`. Vitest:
    `stock.test.ts`, `rights.test.ts`, `upload-items.test.ts`.
- **Slice 3: suppliers and goods received with weighted average cost: built, tests passing**
  ([ADR 0028](adr/0028-suppliers-goods-received-and-weighted-average-cost.md)).
  - Money (SUP-04, INV-07): `WeightedAverageCost::afterReceipt` and `afterReversal`, and
    `PurchaseCost` (line total, total in base, cost per base unit, sum). New server-only vectors:
    `weighted-average-cost.json`, `purchase-costs.json`. Mutation score 99.21%.
  - Suppliers (SUP-01): name, contact, WhatsApp (E.164), terms, currency, VAT number; archive and
    restore; audited, under a new Suppliers area in Activity.
  - What a supplier sells (SUP-02): `supplier_items` learns the supplier's code and the pack last
    bought from each receipt.
  - Goods received (SUP-03): `goods_receipts` and `goods_receipt_lines`, append-only, numbered
    GRV-000001 per business, idempotent by the form's UUIDv7. One shop, optional supplier, invoice
    number and date, a currency with an editable rate prefilled from the shop. Lines in single
    units or bought packs, converted to base units. Review first, then save. Each line writes a
    `received` movement with its base unit cost and updates the variant's cost (business-wide
    average across shops) with a `PriceChange`.
  - Reversals: chosen lines come out in full through a new numbered receipt
    (`receipt_reversed` movements); the cost comes back out of the average. Never edited.
  - Sales, refunds and voids now record the variant's cost on their movements (ADR 0027 part 2).
  - Back office: Receive stock (with "Add a supplier"), Goods received list and detail with Reverse
    lines, Suppliers list and form; item history shows goods received and links to the receipt.
  - Pest: `GoodsReceivedTest`, `SuppliersTest`, the cost tests in `RefundsAndVoidsUploadTest`.
- **Slice 4a: stock takes in the back office: built, tests passing, browser check with real items pending**
  ([ADR 0029](adr/0029-stock-takes.md)).
  - Counts (CNT-01): full, partial (categories, suppliers, chosen items) or cycle (the N items longest without a count),
    numbered CNT-000001 per business, idempotent by the form's UUIDv7. Draft, counting, review, posted, cancelled. No
    item may be in two open counts in one shop.
  - Counting (CNT-02, CNT-03): append-only `stock_count_entries` that add up across people; a scan adds 1, a typed amount
    adds that, "Your count" is changed by saving the difference. Keyboard-wedge scanners add an exact barcode or SKU at
    once; the page refreshes every 10 seconds. Items found outside the scope are added.
  - Expected as of counting (CNT-05): `StockLedger::levelsAsOf` sums the movements up to each item's last entry, so
    sales go on and late syncs land on the right side. Review names tills not synced since.
  - Blind counts (CNT-04): no expected quantities or differences while counting; in review only for `stock.adjust`.
  - Variances (CNT-06): per item at weighted average cost, and found, missing and net shrinkage.
    `StockValue::variances` with new server-only vectors `stock-variances.json`.
  - Recounts (CNT-07): quantity and value thresholds mark items "Over the limit"; chosen items start their next round.
  - Posting (CNT-08, `stock.adjust`): append-only `stock_count_lines` and `count_correction` movements dated when each item
    was counted; items not counted are left as they are. Audited under Stock in Activity; item history shows the count.
  - Back office: Stock counts list, New count / Change, and one count (counting, review, posted) in the Stock group.
  - Pest: `StockCountsTest`, the variance vectors in `TestVectorsTest`.
- **Slice 4b: counting on the till: built, tests passing, emulator and tablet check pending**
  ([ADR 0029](adr/0029-stock-takes.md) part 4b, [ADR 0025](adr/0025-till-app-design.md) slice 10).
  - Streams (CNT-04): the till's own shop's counts that are counting or in review, their items and their entries. No
    expected quantity, threshold or cost goes to a till. Entries come back so "your count" survives the upload.
    `infra/powersync/publication.sql` and `SyncStreamsTest` updated.
  - Upload (CNT-02, CNT-03, CNT-05): `stock_count_entries` through sync upload into `RunStockCount::fromTill`,
    idempotent by the till's UUIDv7, with `device_id`, `membership_id` and the till's time as `occurred_at`. Never
    refused: an entry that cannot count is stored with a flag (`late`, `cancelled`, `old_round`, `other_shop`,
    `unknown_item`, `not_tracked`, `other_count`, `invalid_quantity`, `below_zero`, and the defects `not_started`,
    `unknown_round`) and does not count. An item outside the list is added. An entry arriving while the count is in
    review counts. Only a count the business does not have is refused (`unknown_count`).
  - Till: a Count tab, shown while the shop has an open count, to people with `stock.count` (no manager's PIN), behind
    the `TillStockCount` Pennant flag (`features.till_stock_count` on `GET /api/v1/device`) and the Inventory module.
    Open counts, items with "your count" and everyone's total, filters and search, keyboard-wedge and camera scans (a
    pack adds its units), Add or "Set my count to" (saved as the difference), offline. Entries upload up to 100 to a
    request. A count in review takes no more counts.
  - Blind counts on the till (CNT-04): while a blind count is open, people without `stock.adjust` do not see the levels
    of its items on the Stock tab, the cart or the shortage sheet.
  - Back office: a count's page lists till entries that did not count, by reason.
  - Pest: `TillStockCountEntriesUploadTest`, `SyncStreamsTest`. Vitest: `count.test.ts`.
- **Slice 5: exchanges: built, tests passing, emulator and tablet check pending**
  ([ADR 0026](adr/0026-refunds-voids-and-ledgers.md) part 9, [ADR 0025](adr/0025-till-app-design.md) slice 11).
  - An exchange (RET-04) is a refund of what came back plus a new sale, saved by the till in one local transaction and
    linked by an exchange credit: a payout of kind `exchange` naming the sale and a tender of kind `exchange` naming
    the refund, equal and in the sale currency. The returned part uses the original sale's stored terms (RET-03); a
    damaged item stays out of stock (RET-05). Each half has its own receipt number (RCP-06).
  - Money kernel: `Exchange::split` and `exchangeSplit` in `@pos/core` over `test-vectors/exchanges.json`;
    `TenderKind::Exchange` and `PayoutKind::Exchange` (sale currency only, exact, no fee, never change). Mutation
    score 99.23%.
  - Approval (EMP-05): the cashier's refund limit covers the value returned. When the new goods cost less, the rest is
    paid back at the stored rates.
  - Server: `LinkExchanges` at the end of each upload; never refused, flagged `exchange_unmatched`,
    `exchange_matched`, `exchange_mismatch`, `exchange_reused` and `void_of_exchange`. Stock moves both ways through
    `StockLedger`; only real cash moves; one `exchange.made` audit entry, shown under Sales in Activity.
    Expand-only migration adds `sale_tenders.refund_id` and `refund_payouts.exchange_sale_id`.
  - Till: Exchange on the receipt, the refund screen in exchange mode, a banner on Sell, the credit locked on Pay and
    the Pay back card, behind the `TillExchange` Pennant flag (`features.till_exchange` on `GET /api/v1/device`).
  - Pest: `ExchangesUploadTest`, `ExchangeRulesTest`, `TestVectorsTest`, `ActivityTest`. Vitest: `exchange.test.ts`,
    `receipt.test.ts`, `upload-items.test.ts`; `@pos/core` `vectors.test.ts` and `rules.test.ts`.
- **Slice 6a: open tickets: built, tests passing, emulator and tablet check pending**
  ([ADR 0030](adr/0030-open-tickets.md), [ADR 0025](adr/0025-till-app-design.md) slice 12).
  - Save an unpaid cart as a ticket with an optional name and a per-till number (TKT-01); list and filter by status,
    day and cashier (TKT-03); reopen, edit and save again; delete (TKT-02; merge and split are slice 6b).
  - Server: `open_tickets` and append-only `open_ticket_versions` (row-level security, expand-only migration), uploaded
    PUT-only through sync, applied by `RecordTicket`. Never refused except `unknown_ticket`; flagged `ticket_closed`,
    `ticket_two_tills`, `ticket_approval_missing`, and a second sale of one ticket flagged `ticket_closed`. A paid
    ticket is closed by a `paid` version naming the sale, written in the sale's local transaction; `sales` is
    unchanged. `tickets:archive` (daily) drops closed tickets from the streams after 7 days.
  - Deleting needs a reason and `sales.void` or a manager's PIN, except an empty ticket or the cashier's own within
    10 minutes (EMP-05). Every delete is audited as `ticket.deleted` and shown under Sales in Activity.
  - No stock is held (POS-09 runs at Charge; the list shows Short). Reopening reprices item lines (LPV-01) and lists
    what changed; custom amounts, typed prices and overrides keep their price.
  - Till: Tickets on Sell with a count, Save ticket above Charge, the list, the delete sheet and the ticket banner,
    hidden during an exchange, behind the `TillOpenTickets` Pennant flag (`features.till_open_tickets` on
    `GET /api/v1/device`).
  - Pest: `OpenTicketsUploadTest`, `SyncStreamsTest`, `ActivityTest`. Vitest: `tickets.test.ts`,
    `upload-items.test.ts`.
- **Slice 6b: merge and split open tickets: built, tests passing, emulator and tablet check pending**
  ([ADR 0030](adr/0030-open-tickets.md) section 10, [ADR 0025](adr/0025-till-app-design.md) slice 13).
  - Merge (TKT-02): another open ticket's lines are added to the cart's ticket, repriced as on reopening; saving or
    charging closes each added ticket with a `merged` version naming the ticket that keeps the lines, in the same
    local transaction. Only at the same price level with the same cart discount (none, or the same percentage).
  - Split (TKT-02): whole lines or part quantities move to a new ticket whose first version is `split`, naming the
    ticket they came from; that ticket saves what is left in the same transaction and stays in the cart to charge. A
    measured line or one with a fixed discount moves whole; a fixed cart discount stays behind. No money rule added.
  - Server: expand-only migration adds `open_ticket_versions.related_ticket_id` and widens the kind (`merged`, `split`)
    and status (`merged`) checks. Never refused except `unknown_ticket`; flagged `ticket_closed` (a source, or the
    ticket merged into or split from, already closed) and the new `ticket_merge_stale` (merged from an older save).
    Audited as `ticket.merged` and `ticket.split`, shown under Sales in Activity. No approval needed.
  - Till: Add to the cart and Copy to a new ticket in the list, a Merged chip, Split beside Save ticket, warnings for
    merges and splits that went wrong offline, behind a new Pennant flag `TillTicketMerge`
    (`features.till_ticket_merge`), shown only with `TillOpenTickets` on. Transfer (TKT-04) stays phase 2 and needs
    nothing now.
  - Pest: `OpenTicketsUploadTest`, `SyncStreamsTest`, `ActivityTest`. Vitest: `ticket-merge.test.ts`,
    `tickets.test.ts`, `upload-items.test.ts`.
- **Slice 7: WhatsApp supplier order: built, tests passing, browser check with real items pending**
  ([ADR 0028](adr/0028-suppliers-goods-received-and-weighted-average-cost.md) part 10).
  - Order (SUP-09): from Stock levels, "Order from a supplier": choose the supplier and the shop; what the supplier
    has delivered (SUP-02) that is low, out or below zero there (INV-05) comes ticked, in the pack and quantity last
    received from them, with their code and the item's other suppliers. Untick, change or add any item that keeps
    stock. No prices, no money rule. At most 100 lines.
  - Sending: the order is saved, then opened in the owner's own WhatsApp through a `wa.me` link (or a chat the owner
    picks when the supplier has no number), with Copy the text. ZimOrbit sends nothing, so no provider, consent or
    message log; a `Contracts/` sender can reuse `SupplierOrderMessage` in Stage 8. The text is in
    `lang/en/backoffice.php` (`orders.message`).
  - Server: `purchase_orders` (numbered PO-000001, status `sent`, idempotent by the form's UUIDv7) and append-only
    `purchase_order_lines` with the level and low-stock level at the time; row-level security; named for SUP-05 so
    phase 2 builds on them. Expand-only migration, which also adds `goods_receipts.purchase_order_id`. Audited as
    `supplier.order_sent`, shown under Suppliers in Activity.
  - Receiving an order: "Receive this order" starts Receive stock with its shop, supplier and lines; the receipt
    records the order (same shop and supplier only) and each page links the other.
  - Back office only, no Pennant flag, nothing new syncs to tills; `stock.receive` and the Inventory module.
  - Pest: `SupplierOrdersTest`.

## Stage 6: Customers, credit, wallet, cash-up, expenses

Customers and consent, credit book ledger, store credit wallet, shifts with per-currency floats,
cash drops and blind counts (including ZAR), expenses, simple profit.

Built in five slices, each on the one before:

1. Customers and consent (CUS-01 to CUS-05).
2. Store credit wallet (WAL-01 to WAL-05). Turns on `RefundToWallet`. The business-message contract and message log
   (NOT-01, NOT-05) land here; until then messages are `wa.me` links. Erasing a customer is refused while the wallet
   is not zero.
3. Credit book (CRD-01 to CRD-04, CRD-06, CRD-07). Erasing is refused while credit is owed.
4. Shifts and cash-up (SHF-01 to SHF-10), with ZAR and blind counts. The void window moves from the day to the shift.
5. Expenses and simple profit (EXP-01, EXP-03, SHF-03).

- **Slice 1: customers and consent: built, tests passing, browser and emulator checks pending**
  ([ADR 0031](adr/0031-customers-and-consent.md), [ADR 0025](adr/0025-till-app-design.md) slice 14).
  - Record (CUS-01): name and mobile number required (E.164, mobile only), optional email, address, TIN, VAT number
    (ONB-02 digits; VAT needs a TIN), notes, group and own price level. One number, one customer, archived included.
    Archive and restore; never deleted.
  - Consent (CUS-02): `details` and `messages`, each change a row in the append-only `customer_consents` log with who,
    where, when and the wording version; the customer row caches the one in force.
  - History and spend (CUS-03): `sales.customer_id`, set once. Spend in the base currency at each sale's stored rate,
    refunds off, voids out, plus per currency: the new money rule `Money\CustomerSpend` / `customerSpend`, with
    `test-vectors/customer-spend.json`; `composer mutate` 99.25%.
  - Groups and levels (CUS-04, POS-12): groups with an optional level; a customer buys at their own level, else their
    group's, else Retail. Attaching switches the cart with no approval; the server accepts the customer's level.
  - Export and erase (CUS-05): a JSON download, audited; erase is owner only (`customers.erase`), with the password and
    the name typed, clears the personal fields and keeps the row. Audit entries hold no personal data.
  - Back office: Customers ▸ All customers · Add a customer · Groups; a customer's page with spend, purchases,
    consent history and the actions. `customers.manage`. Activity has a Customers area.
  - Till: a Customer chip and sheet (search, quick-add with the consent words, spend and last five purchases), the
    level switch, the receipt (name, masked phone, TIN and VAT), tickets keep the customer and refuse merging two.
    Behind the Pennant flag `TillCustomers` (`features.till_customers`).
  - Sync: streams `customers` (no email, address or notes; erased rows not sent) and `customer_groups`. Tills only add
    customers and consents. Same number on two tills: the first keeps it, the later is merged into it and flagged
    `duplicate_phone`. A sale whose customer is missing is kept and flagged `customer_missing`.
  - Pest: `CustomersTest`, `CustomersUploadTest`, `SyncStreamsTest`, `OpenTicketsUploadTest`, `TestVectorsTest`.
    Vitest: `customers.test.ts`, `receipt.test.ts`, `tickets.test.ts`, `ticket-merge.test.ts`,
    `upload-items.test.ts`, and `@pos/core`'s `vectors.test.ts`.
- **Slice 2: store credit wallet and business messages: built, tests passing, browser and emulator checks pending**
  ([ADR 0032](adr/0032-store-credit-wallet-and-business-messages.md), [ADR 0025](adr/0025-till-app-design.md)
  slice 15). Built as 2a (server and back office), 2b (till) and 2c (messages).
  - Ledger (WAL-01): append-only `wallet_entries`, one balance per customer and currency in `wallet_balances`, never
    converted; `wallet:rebuild-balances`. Only the server writes entries: from wallet change, wallet tenders, refunds
    to the wallet and voids, posted to the customer who survived any merge. The money rule `Money\Wallet` /
    `wallet.ts` (`balances`, `spendable`, `refundToWallet`) with `test-vectors/wallet.json`; `composer mutate` 99.26%.
  - Change and paying (WAL-02): "Put the change on store credit" and the Store credit method on Pay, with a customer
    attached, capped at what the till knows they may spend. No new consent, no cap on change.
  - Refunds (WAL-03, RET-03): `RefundToWallet` on. What the wallet paid goes back to the wallet first; the till puts
    it in and asks whose wallet when the sale had no customer (`refunds.customer_id`).
  - Flags, never refusals: `wallet_without_customer`, `wallet_overdrawn` (two tills offline, no per-till limit),
    `wallet_customer_erased`, `wallet_not_returned`. Erasing a customer is refused while any balance is not zero.
  - Back office: the Store credit card on a customer's page (balances, latest entries, Adjust with a note, needs the
    new `wallets.adjust`, Owner and Manager; audited `wallet.adjusted`); Customers ▸ Store credit (WAL-05), the
    liability per currency as at any Harare day end, with CSV.
  - Messages (NOT-01, NOT-05, WAL-04): `Messaging\Contracts\SendsBusinessMessages` with `WaLinkMessageSender` bound
    (wa.me links, nothing sent by ZimOrbit) and `FakeBusinessMessageSender` in tests; append-only `business_messages`
    log with no number or text. Send the balance from a customer's page; Send on WhatsApp on a till receipt;
    Customers ▸ Messages counts them per month by kind and way. Only to customers who agreed to messages.
  - Till: balances on the customer sheet and receipt "as of" the last sync. Behind the Pennant flag `TillWallet`
    (`features.till_wallet`), off. The Store credit payment method is seeded disabled.
  - Sync: stream `wallet_balances` (never entries); tills upload `refunds.customer_id` and insert-only
    `business_messages`.
  - WAL-06 (expiry, P2) not built: a new entry kind later, nothing else changes.
  - Pest: `WalletUploadTest`, `WalletTest`, `BusinessMessagesTest`, `RefundsAndVoidsUploadTest`, `SyncStreamsTest`,
    `TestVectorsTest`. Vitest: `wallet.test.ts`, `payments.test.ts`, `settle.test.ts`, `refund.test.ts`,
    `receipt.test.ts`, `messages.test.ts`, and `@pos/core`'s `vectors.test.ts`.

- **Slice 3: credit book: built, tests passing, browser and emulator checks pending**
  ([ADR 0033](adr/0033-credit-book.md), [ADR 0025](adr/0025-till-app-design.md) slice 16). Built as 3a (ledger and
  the customer's page), 3b (report, statements, messages, import) and 3c (till).
  - Ledger (CRD-01): append-only `account_entries` (sale charges, payments, refund credits, void reversals, opening
    balances, adjustments), `account_balances` per customer and currency, append-only `account_payments`;
    `credit:rebuild-balances`. One account currency per customer; other currencies converted once at the stored rate,
    both amounts kept. The money rule `Money\CreditBook` / `credit-book.ts` with `test-vectors/credit-book.json`;
    refunds to the account and to the wallet share `ReturnFirst`; `composer mutate` 99.16%.
  - Selling on account (CRD-02, PAY-07): the Account payment kind. Flags, never refusals: `account_without_customer`,
    `account_not_enabled`, `account_customer_erased`, `account_not_allowed`, `account_currency_mismatch`,
    `account_over_limit` (unless approved by someone with `credit.override`, audited `sale.credit_limit_approved`).
  - Payments and corrections (CRD-03, CRD-07): payments in any currency at today's rate, with a reference when the
    method asks; adjustments with a note; one opening balance per customer. Refunds go back to the account first
    (`account_not_returned` otherwise); voids reverse each charge. Erasing is refused while credit is owed or held.
  - Rights: `credit.sell` (Owner, Manager, Cashier), `credit.override` and `credit.manage` (Owner, Manager). Every
    change audited with currency and amount only, shown in Activity.
  - Back office: the Credit card on a customer's page (settings, payment, adjust, opening balance, statement);
    Customers ▸ Credit book (CRD-06): aging as at any Harare day (0 to 30, 31 to 60, 61 to 90 and over 90 days,
    and overdue), oldest charges cleared first, CSV; the statement page (CRD-04) for any period, printed or saved
    as PDF from the browser; Send statement and Send reminder on WhatsApp (NOT-01, through the slice 2 message
    contract); Import opening balances from CSV (CRD-07, MIG-07), all or nothing, with a template.
  - Till: the Account method, what can still go on account, the manager's PIN over the limit, refunds back to the
    account, the balance on the sheet and receipt. Behind the Pennant flag `TillCredit` (`features.till_credit`),
    off.
  - Sync: stream `account_balances` (never entries or payments); the customers stream carries the credit columns;
    tills upload `sales.credit_approved_by_membership_id`.
  - Taking account payments on the till came with slice 4 (below). CRD-05 stays out of this stage, as planned.
  - Pest: `CreditBookTest`, `CreditUploadTest`, `CreditAgingTest`, `CreditStatementTest`, `CreditImportTest`,
    `SyncStreamsTest`, `RolesTest`, `TestVectorsTest`. Vitest: `credit.test.ts`, `credit-sql.test.ts`, `receipt.test.ts`,
    `messages.test.ts`, and `@pos/core`'s credit book and `vectors.test.ts`.

- **Slice 4: shifts and cash-up: built, tests passing, browser and emulator checks pending**
  ([ADR 0034](adr/0034-shifts-and-cash-up.md), [ADR 0025](adr/0025-till-app-design.md) slice 17). Built as 4a
  (server and sync), 4b (back office) and 4c (the till, and account payments on the till).
  - Records (SHF-01): append-only `shifts`, `shift_counts` and `shift_count_lines` (open, mid, close and the office's
    `office_close`), `cash_events`, and the server's `shift_results` and `shift_flags`. Sales, refunds, voids and
    account payments carry `shift_id`; the till takes the open shift in the same insert. Notes and coins counted and
    the variance threshold per currency under Settings ▸ Currencies (defaults in `Shifts\CashDefaults`).
  - The money rule `Money\CashUp` / `cash-up.ts` (counted, expected, variance, over the threshold, by method) with
    `test-vectors/cash-up.json`. Every amount stays in its own currency.
  - Counting (SHF-04 to SHF-07): float by note and coin, blind close unless `shifts.see_expected` (Owner), a
    manager's PIN and a reason over the threshold. Flags, never refusals: `shift_overlap`, `shift_missing`,
    `already_closed`, `variance_unapproved`, `expected_differs`, `cash_not_allowed`, and `no_shift` on a sale while
    `TillShifts` is on.
  - Cash in and out (SHF-02, SHF-10): pay-in and pay-out with a reason (`cash.pay_in_out`, Owner and Manager), drops
    (`shifts.run`), no-sale (`drawer.no_sale`); a cashier without the right uses a manager's PIN. Each writes its
    cash movement into the shift and is audited.
  - Voids (RET-06): the window is now the sale's shift while it is open, with no 24-hour cap; sales from before
    shifts keep the same day.
  - Account payments on the till (CRD-03): any accepted currency and method, converted once into the account
    currency. Cash goes into the shift. Flags `account_customer_missing`, `account_customer_erased`,
    `account_not_enabled`, `account_currency_mismatch`, `account_payment_not_allowed`.
  - Back office (SHF-08, SHF-09): Sales ▸ Shifts with filters, "over the threshold" and CSV; one shift laid out to
    print with each currency's cash, other methods marked unverified, counts and events, Send on WhatsApp (wa.me to
    the owner's number) and the office close with a reason. The bell warns about shifts open over a day. Activity has a
    Shifts area.
  - Till: More → Shift and cash, the Sell banner, and "Take a payment" on the customer sheet. Behind the Pennant
    flag `TillShifts` (`features.till_shifts`), off; payments behind `TillCredit`.
  - Sync: streams `shifts`, `shift_counts`, `shift_count_lines`, `cash_events` and `account_payments` (own shop;
    payments without the customer, account amount or reference), and the counting columns on
    `business_currencies`. Never `shift_results` or `shift_flags`.
  - The OpenAPI export reads `ProcessUpload` by signature only; walking the whole upload had taken it past 1 GB.
  - Pest: `ShiftsUploadTest`, `ShiftsTest`, `CreditUploadTest`, `CurrenciesTest`,
    `SyncStreamsTest`, `RolesTest`, `TestVectorsTest`, `OpenApiTest`. Vitest: `shift.test.ts`, `shift-sql.test.ts`,
    `account-payment.test.ts`, `credit.test.ts`, `credit-sql.test.ts`, `refund.test.ts`, `refund-rows.test.ts`,
    `upload-items.test.ts`, and `@pos/core`'s `vectors.test.ts`.

Added to slice 4 after reading Loyverse's shift pages (2026-12-14), and built in it. Loyverse counts cash only, in one currency, with
no denominations, no variance threshold or approval and no reasons on pay in and out; SHF-01 to SHF-10 already go
further. Two things it has that we did not plan:

- **Shifts list in the back office.** Every shift with its till, cashier, open and close times, and per currency the
  expected, counted and difference; filters by shop, till, cashier and period, and "over the threshold" (SHF-07);
  CSV export. One shift opens its summary (SHF-08). This is how an owner finds the cashier who is often short.
- **A "See expected cash" right.** The count stays blind by default (SHF-05); a manager closing a till may be given
  the right to see expected cash before submitting. Audited like any permission change.

- **Slice 5: expenses and simple profit: built, tests passing, browser checks with real rows and emulator checks
  pending** ([ADR 0035](adr/0035-expenses-and-simple-profit.md), [ADR 0025](adr/0025-till-app-design.md) slice 18).
  The last slice of Stage 6.
  - Expenses (EXP-01): append-only `expenses` with a fixed category, a shop or the whole business, any enabled
    currency at the rate of the day it was paid, and an optional private receipt photo. Corrected by a reversing row.
    A likely duplicate is a warning.
  - From the till (SHF-03): "Expense" is a pay-out reason with a category; the server makes the linked expense and
    moves no more cash. "Stock bought" is its own reason and not an expense. Flags, never refusals:
    `expense_category_missing`, `expense_rate_missing`. Older pay-outs: "Record as expense", once each.
  - Profit (EXP-03): sales and refunds without VAT, cost of goods, payment fees, expenses and stock losses, on Harare
    days, for a shop or all, in the base currency at stored rates and costs. The money rule `Money\SimpleProfit` with
    `test-vectors/simple-profit.json`, in PHP only. Sales with no known cost are left out, with the percentage
    covered and the items named. Tills that have not synced since the period ended are named.
  - Rights and plan: new `expenses.manage` (Owner, Manager); profit needs `reports.view` and `costs.view`. New module
    Insights on Shop and Business. Till expenses are kept on every plan.
  - Back office: an Insights group with Profit and Expenses. Activity has an Expenses area.
  - Till: the two reasons and the category on Pay out, behind `TillExpenses` (`features.till_expenses`), off.
  - Sync: `cash_events.expense_category` and `rate`. Expenses and profit never go to a till.
  - Not in this slice: profit by item, category or cashier, charts, other reporting currencies, cash differences and bad
    debts (Stage 10); recurring expenses (EXP-02, phase 2); receipt photos from the till (needs an offline file queue).
  - Pest: `TillExpensesUploadTest`, `OfficeExpensesTest`, `ProfitTest`, `SyncStreamsTest`, `LicenceTest`,
    `TestVectorsTest`. Vitest: `shift.test.ts`, `shift-sql.test.ts`. `composer mutate` 99.22%.

## Stage 7: Payments

Paynow and EcoCash adapters (fakes until credentials exist), signed and idempotent webhooks,
unverified tenders, reconciliation by provider confirmation or CSV statement.

Slices, by [ADR 0036](adr/0036-payment-checks-prompts-and-reconciliation.md) (accepted 2026-12-16):

1. **Checks by hand: built, tests passing, browser check pending** (PAY-10, PAY-11, LPV-06, SHF-09). Behind the
   `PaymentChecks` flag, off.
   - Sales ▸ Payment checks: totals by result per method and currency, unverified amounts by cashier, filters, CSV.
   - Accept, not received and undo, each with a reason; the sale never changes. Nobody but an Owner accepts their own.
   - References used more than once; two notices in the bell; the split on the shift summary.
   - `payment_methods.checked`, the right `payments.reconcile` (Owner, Manager, Accountant), and the `payments` module
     (Shop and Business plans).
2. Statement import and matching (PAY-11).
3. Provider core: contracts, fakes, connections, requests and webhooks, on the server only.
4. Paynow in test mode, and requests at the till (PAY-02, PAY-03).
5. EcoCash direct, after its written answers (PAY-02).

## Stage 8: Messaging and owner control

Alert rules, daily WhatsApp summary, Reverb live dashboard, and a WhatsApp Business provider (with SMS fallback,
NOT-02) behind `SendsBusinessMessages`. The message log and usage page landed in Stage 6, slice 2.

## Stage 9: Fiscal module (parallel track)

Starts when `docs/fdms/` holds the FDMS API documentation. Adapter interface (own FDMS client or
certified middleware fallback), every request and response stored and versioned, fiscal days,
receipts, credit notes, device certificates, tender mapping to FDMS money types, replayable test
suite.

## Stage 10: Reporting

Materialised views, reports in any reporting currency at stored rates, cash by currency, exports.

- **Sales summary** (added 2026-12-14, after Loyverse's sales summary): one strip of gross sales, refunds,
  discounts, net sales, cost of goods (weighted average cost, ADR 0028), gross profit and margin, then a chart by
  hour, day, week, month or year, filtered by shop, till and cashier, in the reporting currency at stored rates.
  Sales by hour of day shows when to put more staff on. Where Loyverse stops: no tax breakdown, no margin, one
  currency, and cost of goods it does not explain; ours adds VAT per rate and per-currency tenders. A simple version
  came with the Stage 6 slice 5 profit page (ADR 0035): one period, no chart, no split by item or cashier.
- To decide: how far back Free may report and whether exports are paid only (Loyverse allows 31 days and exports
  only on paid plans). A plans question for ADR 0016, not built yet.

**Inventory additions** (2026-12-14, after Loyverse's Advanced Inventory; built with or after the inventory
items they extend, behind the Inventory module):

- **Incoming stock.** Stock levels and "Order from a supplier" show what is on order and not yet received (ordered
  minus received on each order's lines; orders and receipts are already linked, ADR 0028 part 10), so nobody
  orders twice. Small; first. Transfers in transit (LOC-02) count as incoming too once they exist.
- **Expected date on a supplier order.** An optional "Expected on" when ordering, shown on the order and the list,
  late orders marked. It is the start of lead times for reorder suggestions (SUP-08).
- **Order up to a level.** Next to "Low stock at", an optional "Order up to" per item and shop; the order
  suggestion becomes order up to minus on hand minus incoming, in the supplier's pack, instead of the last quantity
  received.
- **Landed cost.** Transport, duty and clearing on a goods receipt, in any currency at its stored rate, shared over
  the lines by value (or by quantity) into weighted average cost. Matters for shops that bring stock from South
  Africa or Harare wholesalers. A cost can be negative (a supplier's discount or rebate). On a part delivery only
  the costs chosen apply to what arrived. A new money rule with shared vectors and `composer mutate`. (Loyverse
  shares additional costs by value only, does not say how it rounds, and shows no per-line breakdown; ours shows
  each line's share on the receipt.)
- **Lines from a spreadsheet.** Import lines into a goods receipt, a supplier order and a stock adjustment from CSV
  (SKU or barcode, quantity, cost), checked before saving, for wholesalers who send a spreadsheet. Uses the product
  import's matching.
- **Stock value report.** Besides the value at cost we show today (ADR 0027 part 5): the value at selling prices,
  the potential profit and margin, by shop and category, and the value at the end of any past day (the ledger
  allows it; Loyverse offers only yesterday). Say plainly that items below zero and open-price items are left
  out. CSV export.
- **Documents as PDF and CSV.** Download a goods receipt, a supplier order, an adjustment and a count as PDF or CSV,
  and a supplier order PDF to send by WhatsApp or email (SUP-05).

Already in the spec as phase 2 or 3, where Loyverse has them today: transfers between shops (LOC-02, ours adds
discrepancy recording), purchase orders with partial receiving and closing (SUP-05), composite items and bundles
(PRD-07), production (INV-10) and labels (PRD-13). When labels come, print them from a goods receipt with the
quantities received filled in, as Loyverse does from its documents. Loyverse buys by the box and sells by the piece
through a composite item and a "disassembly" step; our packs (PRD-03) already do that at the till and on receipts
with no extra step. Where we already go further: adjustments need a reason and are
corrected by reversal; counts are blind if wanted, shared by several devices, offline on the till, take sales during
the count into account, ask for recounts over a threshold and need a manager's approval; receipts convert supplier
packs; costs are a tested money rule; suppliers have a currency and WhatsApp ordering; every change is audited.

## Stage 11: Operations hardening

Sync health metrics, backup restore drill, runbooks ("a device lost sales", "FDMS is down"),
single-tenant restore, full data export, ASVS review.

## After the server side

`@pos/core` in TypeScript (passing the same test vectors), back-office pages in Inertia
(`apps/platform`), browser POS (`apps/pos-web`), Expo mobile POS (`apps/pos-mobile`) and the
public website (`apps/website`).

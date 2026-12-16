# Architecture decision records

Short records of decisions that shape the system. Add a new numbered file for each decision;
never rewrite an accepted one, supersede it with a new record instead.

| # | Decision |
|---|---|
| [0001](0001-repository-and-code-layout.md) | Repository and code layout |
| [0002](0002-money-and-currencies.md) | Money, currencies, tender and change |
| [0003](0003-tenancy.md) | Tenancy and data isolation |
| [0004](0004-identifiers-and-append-only-records.md) | Identifiers and append-only records |
| [0005](0005-authentication.md) | Back office accounts, registered devices and PINs |
| [0006](0006-sync-and-conflicts.md) | Sync upload and conflict resolution |
| [0007](0007-api-versioning-and-old-apps.md) | API versioning and old app versions |
| [0008](0008-testing-and-quality-gates.md) | Testing and quality gates |
| [0009](0009-money-kernel-rules.md) | Money kernel rules settled during Stage 1 |
| [0010](0010-tenancy-devices-and-pins-implementation.md) | Tenancy, devices and PINs: implementation decisions |
| [0011](0011-back-office-access.md) | Back office access: phone verification, password reset, owner 2FA, current business, onboarding |
| [0012](0012-sync-spike-server-side.md) | Sync spike, server side: sale tables, upload, PowerSync tokens |
| [0013](0013-sync-spike-device.md) | Sync spike, device side: @pos/core, the Expo app, registration options |
| [0014](0014-back-office-settings.md) | Back-office shell and settings: translations, policies, shops, currencies, staff, roles, devices |
| [0015](0015-operator-console.md) | Operator console, demo-led onboarding and first passwords |
| [0016](0016-plans-modules-and-licences.md) | Plans, modules and licences: entitlements, limits, grace and suspension |
| [0017](0017-catalogue-products-prices-and-vat-rates.md) | Catalogue: products, variants, prices, cost and national VAT rates (Stage 3a) |
| [0018](0018-exchange-rates-and-derived-prices.md) | Exchange rates, derived prices and price steps (Stage 3c) |
| [0019](0019-payment-methods-fees-and-method-prices.md) | Payment methods, fee rules and prices per method (Stage 3d) |
| [0020](0020-units-packs-open-prices-tiles-and-images.md) | Units, packs, open prices, tiles and images (Stage 3b) |
| [0021](0021-shop-prices-bulk-edit-and-product-pages.md) | Prices per shop, bulk edit and products list pages (Stage 3e, part 1) |
| [0022](0022-csv-product-import.md) | CSV product import, and the shared barcode catalogue's rules (Stage 3e, part 2) |
| [0023](0023-shared-barcode-catalogue.md) | The shared barcode catalogue: suggestions, agreement, console review, prefill (Stage 3e, part 3) |
| [0024](0024-back-office-design-navigation-and-lists.md) | Back-office design: the Sneat look, navigation, Settings as one page, lists and error pages |
| [0025](0025-till-app-design.md) | Till app design: mobile first, the Sneat look, screens and offline catalogue (proposed) |
| [0026](0026-refunds-voids-and-ledgers.md) | Refunds, voids and the first stock and cash ledgers (Stage 5, slice 1) |
| [0027](0027-stock-levels-and-adjustments.md) | Stock levels and adjustments (Stage 5, slice 2) |
| [0028](0028-suppliers-goods-received-and-weighted-average-cost.md) | Suppliers, goods received and weighted average cost (Stage 5, slice 3) |
| [0029](0029-stock-takes.md) | Stock takes: counts by several people, expected as of counting, variances and posting (Stage 5, slice 4) |
| [0030](0030-open-tickets.md) | Open tickets: a shared version log, repricing on reopen, deleting and two tills (Stage 5, slice 6) |
| [0031](0031-customers-and-consent.md) | Customers and consent: the record, consent log, groups and levels, spend, erasure, tills (Stage 6, slice 1) |
| [0032](0032-store-credit-wallet-and-business-messages.md) | Store credit wallet and business messages: the ledger, flags not refusals, liability report, tills, wa.me messages and their log (Stage 6, slice 2) |
| [0033](0033-credit-book.md) | Credit book: the ledger, one account currency, flags not refusals, aging, statements, reminders, import, tills (Stage 6, slice 3) |
| [0034](0034-shifts-and-cash-up.md) | Shifts and cash-up: floats, blind counts per currency, approvals, the office close, till account payments (Stage 6, slice 4) |
| [0035](0035-expenses-and-simple-profit.md) | Expenses and simple profit: one ledger, till pay-outs as expenses, stored rates and costs, unknown costs left out and named, the Insights module (Stage 6, slice 5) |
| [0036](0036-payment-checks-prompts-and-reconciliation.md) | Payments: checking tenders, statements, and prompts through Paynow and EcoCash (Stage 7, proposed) |

Template: Title, Status, Date, Spec references, Context (optional), Decision, Consequences.

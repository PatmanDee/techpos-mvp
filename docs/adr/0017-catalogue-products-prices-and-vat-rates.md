# 0017. Catalogue: products, variants, prices, cost and VAT rates (Stage 3a)

- Status: Accepted
- Date: 2026-11-27
- Refines: [ADR 0002](0002-money-and-currencies.md), [ADR 0003](0003-tenancy.md),
  [ADR 0016](0016-plans-modules-and-licences.md); first part of Stage 3 in [ROADMAP.md](../ROADMAP.md)
- Spec: PRD-01, PRD-02, PRD-09, PRD-10, CUR-04, TAX-01 to TAX-03, TAX-06, section 6.10
- Code: `apps/platform/app/Domain/{Catalogue,Tax}`, `app/Domain/Money/Margin.php`,
  `app/Http/Controllers/Business/{ProductController,CategoryController,PriceLevelController}.php`,
  `app/Http/Controllers/Admin/TaxRateController.php`, `app/Policies/CataloguePolicy.php`,
  `database/migrations/2026_12_01_000001_create_catalogue_tables.php`, `test-vectors/margin.json`

## Context

Stage 3 is split into slices; the product owner chose products first (2026-11-27). This slice also
starts the profit idea in [IDEAS.md](../IDEAS.md): a cost price per variant, the margin and a
below-cost warning. The product owner decided that VAT rates are national and kept by ZimOrbit.
Nothing here is synced to devices until the phone spike (Stage 2.5) passes.

## Decision

### Tables

| Table | Kind | Notes |
| --- | --- | --- |
| `tax_rates` | Global, append-only | Standard 15.5%, zero-rated 0%, exempt 0%, each from 1 January 2026 |
| `categories` | Tenant | Names unique whatever the case; archived, never deleted |
| `price_levels` | Tenant | Retail and Wholesale built in (`key`), custom ones added |
| `products` | Tenant | Name, category, description, VAT category, available for sale |
| `product_variants` | Tenant | SKU, cost per unit in the base currency, order |
| `variant_barcodes` | Tenant | Unique in the business |
| `variant_prices` | Tenant | One price per variant, price level and currency |
| `price_changes` | Tenant, append-only | PRD-10: every price and cost change, old and new, by whom |

Every tenant table has forced row-level security, composite foreign keys with `business_id`, and a
cross-tenant test that expects failure. Existing businesses got Retail and Wholesale in the migration.

### Products and variants

- **Every product has one or more variants**, and the variant is what is sold and counted. A
  simple product has one variant without a name; with several, each needs a name. This keeps one
  model for the till and stock (PRD-02) instead of two.
- **SKU:** unique in the business whatever the case, up to 32 letters, digits, dots, dashes or
  underscores. Left empty, it becomes the next `SKU-00001`. SKUs of archived variants stay taken.
- **Barcodes:** up to 10 per variant, unique in the business. A code of 8, 12, 13 or 14 digits is a
  GS1 number and must have the right check digit, because a scanner would never read a mistyped
  one. Other codes (a shop's own) are taken as typed.
- A variant left out of the form is archived and its barcodes are freed. Products are archived and
  restored, never deleted: sales will refer to them.

### Prices

- Prices are integer minor units per variant, price level and currency, entered as decimal strings
  with the currency's decimals.
- **Every variant needs a Retail price in the base currency.** Other levels and currencies are
  optional; an empty Wholesale price means Retail applies (the till uses this in Stage 5).
- **Currencies (CUR-04):** with fixed pricing, every enabled currency the business may sell in
  (`is_transaction_currency`, so ZAR, which is cash-only, has no prices). With derived pricing, the
  base currency only; the other currencies come from the shop rate in slice 3c.
- **Price levels (PRD-09):** Retail is never archived. Custom levels may be added, renamed and
  archived; archived levels keep their prices.
- **Price history (PRD-10):** each change of a price (added, changed, removed) and of a cost is a
  `price_changes` row. The product page shows the latest 50. A save that changes nothing writes
  nothing.

### Cost price and margin (the start of profit)

- A cost price per variant, per unit, in the base currency. **Empty means "cost unknown", never
  zero**, and no margin is shown.
- Only people with `costs.view` see costs, margins and below-cost warnings, and only they can change
  a cost: for anyone else the cost in the form is ignored. Costs never go to the tills.
- **Margin** (`App\Domain\Money\Margin`, cases in `test-vectors/margin.json`): the Retail price
  less the VAT it contains (VAT is not revenue; a business that is not VAT-registered uses 0%),
  less the cost, as a share of the net price, to one decimal place, rounded half up. A price below
  cost is flagged on the list and the form, never refused. Worked out on the server only.
- When stock is received (Stage 5), the cost becomes the weighted average cost, and sales store the
  cost at the time of the sale ([IDEAS.md](../IDEAS.md)).

### VAT

- **National rates kept by ZimOrbit** (product owner, 2026-11-27): one `tax_rates` table for every
  business, readable without a business. Operators see the rates and schedule a change in the
  console (VAT rates page); a new rate starts tomorrow or later, so no sale already made changes. A
  rate row is never edited. Changes are in `platform_audit_log` (`tax_rate.scheduled`).
- Each product has a category: standard, zero-rated or exempt (TAX-02). A business that is not
  VAT-registered sees no tax setting and its products keep the standard category (TAX-01), so they
  are ready if it registers. The till sells them at 0% VAT until then (fixed 2026-12-16: it used
  the category's rate whether or not the business was registered).
- Days are in Harare. The fiscal device's configuration takes precedence later (TAX-07, Stage 9).

### Access

- Products, categories and price levels need `catalogue.manage` (owners and managers) and a plan
  with Selling or Inventory (ADR 0016); the Catalogue navigation group follows the same rules.
- Every change is audited: `product.created`, `product.updated` (changed fields and counts of
  price, cost and variant changes), `product.archived`, `product.restored`, `category.*`,
  `price_level.*`.

### Offline, delayed sync and two people

- Not synced yet. When the catalogue streams are added after the spike, a till sells with the
  prices it last received; a price change reaches it at its next sync. Sales already store their
  own price copy (ADR 0012), so a later change never alters a stored sale.
- Two people editing the same product: the last save wins, and both are in the price history and
  the audit log. SKU numbering and the SKU and barcode checks run with the business row locked.

## Consequences

- `sale_lines.item_id` still has no foreign key; it is linked to `product_variants` with sales in
  Stage 5, when the till sends real variant ids.
- The products list shows up to 500 products, without pages; pagination comes with CSV import
  (slice 3e), when catalogues grow.
- Still to come in Stage 3: units and conversions, weight and variable-price items, POS tiles and
  images (3b); shop exchange rates and the RBZ reference rate, derived prices, rounding per
  currency, shop prices (3c); payment methods, fee and surcharge rules (3d); bulk edit, CSV import,
  the shared barcode catalogue (3e).
- Mutation testing for `Margin` runs in CI; this machine has no coverage driver.

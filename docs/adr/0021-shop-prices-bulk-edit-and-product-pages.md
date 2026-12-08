# 0021. Prices per shop, bulk edit and products list pages (Stage 3e, part 1)

- Status: Accepted
- Date: 2026-12-08
- Refines: [ADR 0017](0017-catalogue-products-prices-and-vat-rates.md), [ADR 0018](0018-exchange-rates-and-derived-prices.md),
  [ADR 0020](0020-units-packs-open-prices-tiles-and-images.md); first part of slice 3e in [ROADMAP.md](../ROADMAP.md)
- Spec: LOC-01, PRD-14, PRD-10, CUR-04, CUR-05, data model (section 11: `item_prices.store_id`)
- Code: `apps/platform/app/Domain/Money/{Pricing,PriceAdjustment}.php`, `app/Domain/Catalogue/Actions/{SaveProduct,BulkEditProducts}.php`,
  `app/Domain/Catalogue/ProductSearch.php`, `app/Domain/Catalogue/Data/{BulkEdit,BulkPriceChange,BulkEditResult}.php`,
  `app/Http/Controllers/Business/{ProductController,ProductBulkController}.php`, `app/Http/Requests/Business/{ProductRequest,BulkEditRequest}.php`,
  `database/migrations/2026_12_08_000001_add_shop_prices.php`, `packages/core/src/pricing.ts`,
  `test-vectors/{shop-prices,price-adjustments}.json`, `resources/js/pages/business/products/{index,bulk}.tsx`,
  `resources/js/components/products/shop-prices.tsx`

## Context

Slice 3e holds bulk edit, CSV import, the shared barcode catalogue and prices per shop (moved from 3c
by ADR 0018). It is too much for one session, so the product owner split it on 2026-12-08: this part
builds the products list pages, prices per shop and bulk edit; CSV import (MIG-03) and the shared
barcode catalogue (MIG-01) follow, each starting with its own decisions. The product owner decided:

1. **A shop price overlays the business price for the same level and currency.** Then the usual
   lookup rule runs unchanged.
2. **Bulk price changes round to a step chosen in the form** (0.01, 0.05, 0.10 and so on, nearest,
   up or down), defaulting to the currency's price step, else one minor unit.
3. **Bulk edit changes the category and prices**, and packs' own typed prices when asked. Not
   availability or the VAT category.

## Decision

### Tables

| Table | Kind | Change |
| --- | --- | --- |
| `variant_prices` | Tenant (expanded) | `store_id`: null for the business price, else a shop's own; unique per variant, pack, level, currency and shop (`NULLS NOT DISTINCT`) |
| `price_changes` | Tenant, append-only (expanded) | `store_id`: the shop a price change was for (PRD-10) |

Expand only: every existing price stays a business price. A composite foreign key
`(business_id, store_id)` keeps a price on a shop of its own business; both tables already have
forced row-level security, and a cross-tenant test expects a price naming another business's shop
to fail. No new table.

### Prices per shop (LOC-01)

- **The rule** (`Pricing::withShopPrices`, mirrored by `withShopPrices` in `@pos/core`, cases in
  `test-vectors/shop-prices.json`): a shop's typed price for a level and currency replaces the
  business's for that same level and currency; every other business price stays. The result goes to
  `Pricing::lookup` or `lookupPack`, whose rules are unchanged. So:
  - with derived pricing, a shop's USD price is the base its ZiG price is worked out from, at the
    shop's rate;
  - a ZiG price typed for the business still wins over one worked out from the shop's USD price,
    unless the shop types its own ZiG price;
  - a shop's Retail price does not become its Wholesale price while the business has a Wholesale
    price; with none anywhere, Wholesale falls back to the shop's Retail;
  - a pack without prices sells at the shop's single price times the factor; a pack's own price
    (business or shop) wins over that.
- **Entered on the product form**, folded away under each variant and each pack ("Prices in
  particular shops"), only when the business has two or more active shops, with the business price
  in grey. A shop price is optional; clearing it removes it, so the shop sells at the business price
  again.
- **Only active shops.** The form takes prices for the business's active shops; the prices of an
  archived shop are kept, untouched by saves, and come back if the shop is restored.
- **History and audit:** each shop price change is a `price_changes` row with the shop, shown in the
  product's price history; `product.updated` counts `shop_price_changes` apart from `price_changes`.
- `ProductVariant::prices` and `VariantPack::prices` are the business prices only; `shopPrices` are
  the shops'. Everything that already read `prices` (worked-out prices, margins, the list) still
  reads the business price.

### Products list pages (ADR 0017's promise)

- Pages of 50 in name order (then id, so pages never overlap), with the search, category and
  archived filters kept from page to page, and the total shown. `ProductSearch` is the one query for
  the list and for a bulk edit of "every product listed", so both choose the same products.

### Bulk edit (PRD-14)

- **Choosing products:** tick products on a page, or choose "every product listed" (all pages,
  with the current search and category; archived products never). The bulk page names the first
  ten and the count.
- **What changes:** the category (set or cleared; archived categories are refused), and one price:
  a price level, a currency, and either the business price or one shop's price.
- **How (`PriceAdjustment`, cases in `test-vectors/price-adjustments.json`):** raise or lower by a
  percentage (up to 2 decimals) or by an amount, then round once to the chosen step in the chosen
  direction; or set an exact price.
  - Only **typed** prices change by a percentage or amount. A variant without a typed price at that
    level and currency (an empty Wholesale price, or a ZiG price worked out under derived pricing) is
    skipped and counted.
  - A change that would take a price to zero or below leaves it as it is, counted. A result above
    zero never rounds to free (at least one step). A free item stays free under a percentage.
  - An exact price is set on every chosen variant and added where there was none, as typed (no
    rounding). Packs are not changed by an exact price.
  - Packs' own typed prices change by the same percentage or amount when "also change packs" is
    ticked; packs without their own price already follow the single price times the factor.
- **Business or shop:** a business-wide change leaves shop prices alone and says how many it kept.
  A change for one shop starts from that shop's price, else the business price, and is saved as the
  shop's price; the business price is not touched.
- **Preview first:** "Preview" works everything out and changes nothing: counts (prices and
  categories that will change, skipped for no price, skipped for zero, already at the new price,
  shop prices kept, and for people who see costs, new prices below cost) and the first 100 changes.
  Saving is offered only when the preview matches the current choices; the server works it all out
  again when saving.
- **Size:** up to 5,000 variants at once, synchronously in one transaction with the business row
  locked (the product form takes the same lock). More is refused with a message to narrow the list;
  no queued job.
- **Access:** the same as the product form: `catalogue.manage` and a plan with Selling or Inventory,
  read-only while suspended. No new permission or module.
- **History and audit:** every price change is a `price_changes` row (with the shop for a shop
  price) by the person who saved. One `product.bulk_updated` entry: the number of products, the
  category set or cleared and the ids of the products whose category changed, the level, currency,
  shop code, how (mode, direction, value, step, rounding, packs) and the counts. Nothing is written
  when nothing changed.
- **The money rule is server only** (like `margin.json`): tills never bulk edit, so
  `price-adjustments.json` is not run by `@pos/core`.

### Offline, delayed sync and two devices

The catalogue is not synced to tills yet (Stage 2.5 is paused). When the streams are added:

- **Offline:** a till keeps selling at the prices it last received for its shop: the business prices
  with its own shop's prices laid over them by `withShopPrices`, then worked out with `@pos/core` as
  today. Each till receives only its own shop's prices. Every sale line stores the price it used
  (ADR 0012), so a later change, bulk or not, never alters a stored sale.
- **Sync delayed by days:** a till that has not synced since a bulk price rise keeps selling at the
  old price; the sale is stored as made, never refused. Stage 4 may flag a line whose price differs
  from the price in force at its device time, for the owner to review, as for rates (ADR 0018).
- **Two people, two devices:** prices are last-save-wins, as on the product form (ADR 0017). A bulk
  edit and a product save take the same business row lock, so they never interleave; each records
  its changes in the price history and the audit log. A bulk edit applies to the prices as they are
  when it is saved, not as they were at the preview.

## Consequences

- The till's catalogue stream (after the spike) must carry `store_id` on prices and send each till
  only its own shop's, and the till must apply `withShopPrices` before `lookupPrice`.
- Slice 3e continues with CSV import (MIG-03: the template, Excel or not, create or update, matching
  rows, packs and units, size limits, queued or not) and the shared barcode catalogue (MIG-01: first
  data, confirmation, operator review), each decided with the product owner first.
- Bulk changes of availability, the VAT category and costs are not built; a cost change by bulk
  would need `costs.view` and its own history kind.
- Mutation testing for `PriceAdjustment` and `Pricing::withShopPrices` runs in CI; this machine has
  no coverage driver.

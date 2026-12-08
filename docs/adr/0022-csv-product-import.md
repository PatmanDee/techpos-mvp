# 0022. CSV product import, and the shared barcode catalogue's rules (Stage 3e, part 2)

- Status: Accepted
- Date: 2026-12-09
- Refines: [ADR 0017](0017-catalogue-products-prices-and-vat-rates.md), [ADR 0020](0020-units-packs-open-prices-tiles-and-images.md),
  [ADR 0021](0021-shop-prices-bulk-edit-and-product-pages.md); slice 3e of Stage 3 in [ROADMAP.md](../ROADMAP.md)
- Spec: MIG-03, PRD-10, MIG-01 (decided here, built in part 3), open question Q8
- Code: `apps/platform/app/Domain/Catalogue/Import`, `app/Domain/Catalogue/Actions/{ImportProducts,SaveProduct,SavedProduct}.php`,
  `app/Domain/Catalogue/Models/ProductImport.php`, `app/Http/Controllers/Business/ProductImportController.php`,
  `app/Http/Requests/Business/ProductImportRequest.php`, `app/Console/Commands/PruneProductImports.php`,
  `database/migrations/2026_12_09_000001_create_product_imports_table.php`,
  `resources/js/pages/business/products/{import,import-show}.tsx`

## Context

ADR 0021 split slice 3e. This part builds CSV import (MIG-03); the shared barcode catalogue (MIG-01)
is decided here and built in part 3. The product owner decided on 2026-12-09:

1. **CSV only.** No new Composer dependency; Excel and Google Sheets save as CSV.
2. **Create and update**, matching a row by SKU, else by barcode.
3. **Up to 500 rows a file, 1 MB, processed in the request.** The owner first chose 2,000 rows; a
   measurement showed about 11 ms a row per step on the development machine (2,000 rows: 23 s for
   the preview and 23 s again to import), so the limit became 500 (about 6 s a step). A queued
   import can come later if merchants need bigger files.
4. **One optional pack per row**, in pack columns.
5. **Good rows are imported, bad rows reported** and downloadable as a CSV to fix and upload again.
6. Barcode catalogue: **operators load the first data from a CSV**; a merchant's barcode is
   **published automatically once 3 businesses agree** on it, and operators can approve, edit or
   reject entries in the console.

## Decision

### Tables

| Table | Kind | Notes |
| --- | --- | --- |
| `product_imports` | Tenant | File name, path on the private disk (until imported or expired), rows, status (previewed, imported, expired), results (JSON), who, when imported |

Forced row-level security and a cross-tenant test that expects failure. The same migration adds
`product_variants_auto_sku`, a partial expression index that finds the highest automatic SKU without
reading every variant. Files live on `pos.imports.disk` (`local` by default) under
`product-imports/{business}/{import}.csv`.

### The template (MIG-03)

- One row per variant. Columns: `Name`, `Variant`, `Category`, `SKU`, `Barcodes` (several, separated
  by spaces), `Unit` (each, kg, g, l, ml, m), `Cost`, `Price at till` (yes or no), `VAT` (only for a
  VAT-registered business: standard, zero_rated, exempt), one `<level> <currency>` column per active
  price level and priced-in currency (`Retail USD`, `Wholesale ZWG`), then `Pack name`, `Pack size`,
  `Pack barcode` and the pack's own price columns (`Pack Retail USD`).
- Headers are matched whatever the case and spacing, and stay in English. Any column may be left out
  except `Name`; an unknown or repeated column refuses the file with a message.
- Read as Excel and Sheets save it: UTF-8 with or without a byte order mark, else Windows-1252;
  commas, or semicolons where Excel uses the comma as the decimal sign. Amounts need a point (`2.50`);
  `2,50` is refused with that message rather than guessed.

### Matching and saving

- **A row whose SKU (whatever the case), else one of its barcodes (single or pack), the business has
  on an active variant updates that item.** Only filled cells change: an empty price, cost or unit
  leaves it as it is; barcodes are added, never removed; a pack is matched by name (whatever the
  case) and updated, or added. Shop prices, other variants and other packs are untouched. A row on an
  archived product is refused.
- **Other rows create products.** Rows with the same name (whatever the case) are one product, and
  then each needs its own variant name. A new product needs a Retail price in the main currency,
  unless it is priced at the till. A category is matched by name (whatever the case) or created; an
  archived one is refused.
- Two rows may not change the same item or use the same SKU or barcode; the second is refused,
  naming the first row.
- **Every product is saved by `SaveProduct`**, so the product form's rules hold: SKU and barcode
  uniqueness across the business, automatic SKUs, units and pack sizes, price and cost history.
  `SaveProduct::save` (new) does the work without an audit entry and reports what changed;
  `handle` adds the `product.created` or `product.updated` entry as before. Barcode changes are now
  counted (`barcodes_changed`), so a save that only adds a barcode is audited.
- Each product is saved in its own plain SQL savepoint: a bad product is rolled back and never stops
  the good ones. Laravel's nested `DB::transaction` was not used: it keeps every committed nested
  transaction until the outer commit and walks that list on each one, which made 800 rows take 25
  seconds. For the same reason `SaveProduct::save` runs inside its caller's transaction and opens
  none of its own.
- Costs are changed only by people who may see costs; for others the Cost column is ignored, and the
  preview says so.

### Preview, import and the error file

- **Upload** stores the file and runs the whole import in a transaction that is rolled back: the
  preview shows exactly what importing would do, row by row (add, change, no change, or the error
  with its column), with the counts and the categories it would create. Nothing is saved.
- **Import** runs it again for real, with the business row locked like the product form, so anything
  that changed since the preview is checked again. It saves the good rows, deletes the uploaded file,
  and writes one `product.imported` audit entry (file, rows, added, changed, unchanged, errors,
  categories created); none when nothing was saved. An import cannot be run twice.
- **The error file** has the bad rows as they were uploaded, with their row number and the error
  first, to fix and upload again.
- A preview not imported within 7 days loses its file (`catalogue:prune-imports`, daily at 02:30);
  the record stays, marked expired.
- **Access:** adding and changing products (`catalogue.manage`) and a plan with Selling or
  Inventory, read-only while suspended, like the product form.

### The shared barcode catalogue (MIG-01): decided, built in part 3

- A **global** table of barcoded products common in Zimbabwe with identity only (barcode, name,
  brand, size, maybe an image), never prices, stock or which business sells it.
- **First data:** operators upload a CSV in the console, gathered from demos, distributors or their
  own scanning. Open Food Facts is not used until its licence (ODbL, share-alike) is checked.
- **Growth:** every GS1 barcode a business saves (not shop-made codes) becomes a suggestion. When 3
  different businesses saved it with a matching name, it is published. Operators can approve, edit
  or reject any entry in the console, and see who suggested it.
- **Use:** typing or scanning a barcode on the product form prefills the name, size, brand and a
  category of the same name, when the business does not already have that barcode.
- Open questions for part 3: how names are compared ("matching"), whether a business may opt out of
  suggesting, and whether merchants' images are ever shared.

### Offline, delayed sync and two devices

Imports are back-office only and the catalogue is not synced to tills yet (Stage 2.5 is paused).
When the streams are added:

- **Offline:** an imported product reaches a till at its next sync, like any product saved on the
  form; a till offline during an import keeps selling what it had.
- **Sync delayed by days:** sales made at old prices are stored as made, never refused (ADR 0021).
- **Two people:** an import and a product save take the same business lock, so they never
  interleave; each change is in the price history. Two people importing at once run one after the
  other. An item changed on the form after a preview is checked again at import, and the import's
  filled cells win, as the last save always does (ADR 0017).

## Consequences

- MIG-09 (one-click importers for Loyverse and SalesIntellect exports) can map their files to this
  template and reuse `ImportProducts`.
- A queued import for files over 500 rows, or batch inserts instead of `SaveProduct`, if merchants
  need bigger files.
- Part 3 builds the shared barcode catalogue as decided above.

# 0023. The shared barcode catalogue (Stage 3e, part 3)

- Status: Accepted
- Date: 2026-12-10
- Refines: [ADR 0022](0022-csv-product-import.md) (which decided the catalogue's rules), [ADR 0003](0003-tenancy.md),
  [ADR 0015](0015-operator-console.md), [ADR 0017](0017-catalogue-products-prices-and-vat-rates.md); slice 3e of Stage 3 in
  [ROADMAP.md](../ROADMAP.md)
- Spec: MIG-01, the "shared product catalogue" paragraph before section 6.2, `catalogue_products` in the section 8 data
  model, section 5.1 (shared catalogue moderation), open question Q8
- Code: `apps/platform/app/Domain/Catalogue/Shared`, `app/Domain/Catalogue/Barcode.php` (`isShareable`),
  `app/Domain/Catalogue/Actions/SaveProduct.php`, `app/Http/Controllers/Admin/SharedCatalogueController.php`,
  `app/Http/Controllers/Business/{BarcodeLookupController,BusinessDetailsController}.php`,
  `app/Http/Requests/Admin/{SharedProductRequest,SharedCatalogueImportRequest}.php`, `app/Http/Requests/Business/BarcodeSharingRequest.php`,
  `database/migrations/2026_12_10_000001_create_shared_catalogue_tables.php`, `resources/js/pages/admin/catalogue/*`,
  `resources/js/components/products/{barcode-lookup,barcodes}.tsx`, `resources/js/pages/business/{details,products/form}.tsx`

## Context

ADR 0022 decided the catalogue's shape: a global table with identity only, a first load by operators from a CSV,
suggestions from every manufacturer's barcode a business saves, publication once 3 businesses agree, operator review,
and a prefill on the product form. It left open how names are compared, opting out, images, where suggestions come
from, and how a suggestion records its business without other businesses seeing it. The product owner decided on
2026-12-10:

1. **Names agree by normalised text**, and names that differ wait for an operator.
2. **Suggesting is on by default; the owner may opt out.** The terms of service say so (draft clause below).
3. **No images in this slice**; merchants' images are never shared.
4. **Suggestions come from the product form and the CSV import**, both through `SaveProduct`.
5. **A global catalogue table and a row-level secured suggestions table**, with agreement counted in the database.
6. **The prefill has the product form's access**: no new permission or module.

Back office and console only: nothing goes to the tills until the phone spike (Stage 2.5) passes.

## Decision

### Tables

| Table | Kind | Notes |
| --- | --- | --- |
| `catalogue_products` | Global | One entry per GS1 barcode: name, brand, size, category name, status (published, rejected), source (operator, agreement), the operator and time of the last review. Never prices, stock or a business. |
| `catalogue_suggestions` | Tenant | One row per business and barcode: the name given, its key, the category name. Forced row-level security; a second policy, `FOR SELECT` only, lets operators read every row (as for `businesses`, ADR 0015). |
| `businesses.shares_barcodes` | Tenant (expanded) | True by default: the business suggests. Expand only. |

- Barcodes are checked in the database (8, 12, 13 or 14 digits) as well as in PHP.
- A cross-tenant test reads, writes and counts suggestions as another business and expects failure; the guard test
  covers the forced row-level security.

### Which barcodes are shared

`Barcode::isShareable`: a valid GS1 number (EAN-8, UPC-A, EAN-13, GTIN-14) that is **not restricted circulation**.
Restricted numbers are a shop's own or a scale's and mean different things in different shops: EAN-13 (and GTIN-14
after its indicator digit) starting with 2, UPC-A starting with 2 or 4, EAN-8 starting with 0 or 2. Shop-made codes
that are not GS1 numbers are never shared. Only a single's barcodes are suggested: a pack's barcode names a case or a
tray, not the product.

### Suggestions

- `SaveProduct::save` calls `SuggestBarcodes` after the barcodes are saved, inside the caller's transaction, so the
  product form and the CSV import both suggest, and a save or an import row that is rolled back (including the
  import's preview) suggests nothing.
- The name suggested is the product name, then the variant's name when it has one; with the category's name.
- One suggestion per business and barcode (an upsert); a later save that changes the name or category replaces it.
  A business therefore counts once per barcode, however many times it saves or imports it.
- A business that opted out suggests nothing.

### Agreement and publishing

- **Names are compared by key** (`SharedName::key`): lower case, every character that is not a letter or digit made a
  space, spaces collapsed, and a number joined to the unit after it, so "Coca-Cola 2 L" and "coca cola (2l)" agree.
  Nothing fuzzier: a near miss waits for an operator rather than publishing a guess.
- After a new or changed suggestion, `catalogue_publish_agreed(id, barcode, needed)` runs in PostgreSQL. It reads every
  business's suggestions for that one barcode as an operator would (setting `app.platform_operator` for the
  transaction and restoring it), and **returns only the published name and the count**: a business's request never
  receives another business's id or name.
- With **3** businesses (`pos.shared_catalogue.agreement`) on the same key, and no entry for the barcode yet, it inserts
  a published entry: the most recently given name of that group, and its most common category name. Brand and size
  stay empty until an operator adds them.
- `catalogue.agreed` goes to the operators' audit log with the barcode, name and count, without a business.
- **An operator's entry always wins**: a barcode with any entry, published or rejected, is never published or changed by
  agreement.
- Two businesses reaching agreement at the same moment: the insert is `ON CONFLICT (barcode) DO NOTHING`, so it is
  published once. If neither sees the other's uncommitted suggestion, it is published at the next suggestion, or by an
  operator from the suggestions list.
- The function trusts its caller as the operator setting does: only server code calls it, with the configured number.

### Operators (console, spec 5.1)

- **Barcode catalogue** page: the entries, searched by barcode, name or brand and filtered by status, each with how many
  businesses suggested it; the CSV upload; a link to the suggestions.
- **Suggestions**: barcodes with suggestions but no entry, most businesses first, with the names given and how many gave
  each; "names differ" when enough businesses suggested it but they disagree.
- **A barcode's page**: the entry, and every business's suggestion with the business (operators only). Operators
  publish (create or edit name, brand, size and category) or reject any barcode. Rejecting a barcode with no entry
  keeps the most suggested name. Each is `catalogue.published` or `catalogue.rejected` in the operators' audit log,
  with the entry as it was before. An entry keeps its source.
- **CSV upload**: columns `Barcode` and `Name`, optionally `Brand`, `Size` and `Category`, any case and order (an
  unknown or repeated column refuses the file); up to 5,000 rows and 2 MB, in the request, in one transaction. A new
  barcode is added and published; an existing entry takes the row's name and every filled cell. Refused rows: not a
  shareable barcode, no name, a cell too long, a barcode on an earlier row, or a rejected barcode (publish it on its
  page first). The result and the bad rows are shown on the page. One `catalogue.imported` entry; none when nothing
  was saved.

### The prefill on the product form (MIG-01)

- For a new product, a barcode left or ended with Enter (as scanners do; Enter then no longer submits the form) that is
  a GS1 number asks `GET /business/catalogue/barcodes/{barcode}`:
  - **taken**: the business already has the barcode; the form names that product, with a link.
  - **found**: a published entry; the form fills an empty name with the brand, name and size (each once:
    `SharedName::prefill`) and an empty category with the business's active category of the same name, whatever the
    case. When it has none, the form names the catalogue's category without creating one.
  - **unknown**: nothing is shown. Rejected entries and codes that are not shared are unknown.
- **Access:** `catalogue.manage` and a plan with Selling or Inventory, like the product form.

### Opting out and the terms of service

- Business details has a "Shared barcode catalogue" section for the owner (`ManageSettings`). Turning it off removes
  the business's suggestions; published entries stay, as they no longer say which businesses agreed. Turning it on
  again suggests products as they are next saved; nothing is back-filled. Audited as `business.barcode_sharing`.
- A business that opted out still gets the prefill.
- **Draft clause for legal review** (not final text):

  > *Shared barcode catalogue.* When you save a product with a manufacturer's barcode, ZimOrbit may use that barcode,
  > the product name and the category name you gave it to build a catalogue of product names that helps other
  > businesses add the same product. We never share your prices, stock, sales, customers or your business's name or
  > details with other businesses. ZimOrbit staff can see which businesses suggested a barcode, to check the catalogue.
  > The owner can turn this off at any time in Business details; your suggestions are then removed. Names already
  > published, which no longer identify any business, remain in the catalogue.

### Not in this slice

Images (operator images may come later; merchants' images are never shared), quick-add scanning on the phone (MIG-02),
AI import from photos (MIG-04), Open Food Facts (its ODbL share-alike licence is not checked), and seeding through
manufacturer or distributor partnerships (spec Q8, still open; the CSV upload is how such data would arrive).

### Offline, delayed sync and two devices

- **Offline:** the prefill is a back-office lookup and needs a connection; when it fails the form works as before.
  Nothing reaches the tills in this slice. When the till's quick-add (MIG-02) comes, it may carry a read-only copy of
  published entries.
- **Sync delayed by days:** suggestions come from server-side saves. A product created on a till later becomes a
  suggestion when it syncs; agreement counts businesses, not time, so a delay changes nothing.
- **Two devices or people:** one suggestion per business and barcode, written under the business row lock
  `SaveProduct` already takes, so the last save wins. Publishing is idempotent on the barcode. Operators editing the
  same entry: the last save wins and both are in the operators' audit log.

## Consequences

- Operators should seed the catalogue before the first clients onboard, so the prefill is useful from day one.
- Q8 (partnerships for seeding) stays open; the CSV upload is ready for whatever data they bring.
- If agreement on 3 proves too slow or too loose, it is one config value; the key rules are in `SharedName` with unit
  tests.
- The tills' catalogue stream (after the spike) can include published entries for quick-add; they are global and
  identity-only, so no business filter is needed.

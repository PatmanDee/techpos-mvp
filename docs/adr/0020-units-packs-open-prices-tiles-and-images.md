# 0020. Units, packs, open prices, tiles and images (Stage 3b)

- Status: Accepted
- Date: 2026-12-07
- Refines: [ADR 0017](0017-catalogue-products-prices-and-vat-rates.md), [ADR 0018](0018-exchange-rates-and-derived-prices.md);
  slice 3b of Stage 3 in [ROADMAP.md](../ROADMAP.md)
- Spec: PRD-01, PRD-03, PRD-04, PRD-06, PRD-15 (PRD-05 weight-embedded barcodes and PRD-07 bundles are P2)
- Code: `apps/platform/app/Domain/Catalogue/{Unit,Tile}.php`, `app/Domain/Catalogue/Models/{VariantPack,ProductImage}.php`,
  `app/Domain/Catalogue/Actions/{SaveProduct,ManageProductImages}.php`, `app/Domain/Catalogue/Images`,
  `app/Domain/Money/Pricing.php` (`forPack`, `lookupPack`), `app/Http/Controllers/Business/ProductImageController.php`,
  `database/migrations/2026_12_04_000001_create_units_packs_and_images.php`, `packages/core/src/pricing.ts`,
  `test-vectors/pack-prices.json`, `resources/js/components/products`

## Context

ADR 0017 made the variant what is sold and counted, with a price per unit. Shops also buy by the
case and sell singles, sell by weight, sell services at a price typed at the till, and need
buttons on the till. The product owner decided on 2026-12-07:

1. **Packs live on the variant.** Each variant has one base unit; packs are a name and a factor,
   sold, bought or both, with their own barcodes and prices. Stock stays in the base unit.
2. **A pack's price is typed, else worked out** from the single price.
3. **A fixed list of base units, decimals by unit.**
4. **Open price is a flag per variant, for anyone who may sell.**
5. **Images are built now, back office only.**
6. **Tiles are per product**: a colour and shape, or the first image.

## Decision

### Tables

| Table | Kind | Notes |
| --- | --- | --- |
| `product_variants` | Tenant (expanded) | `unit` (default `each`), `open_price` (default false) |
| `products` | Tenant (expanded) | `tile_colour` (null: plain), `tile_shape` (square or round), `tile_image` |
| `variant_packs` | Tenant | Variant, name, factor `numeric(12,3)`, sold, bought, order; archived, never deleted |
| `variant_barcodes`, `variant_prices`, `price_changes` | (expanded) | `pack_id`, null for the single unit |
| `product_images` | Tenant | Product, order, WebP paths, size, who uploaded |

New tenant tables have forced row-level security, composite foreign keys with `business_id`, and a
cross-tenant test. A composite key `(business_id, variant_id, pack_id)` keeps a barcode, price or
history row on a pack of its own variant. Prices are unique per variant, pack, level and currency
(`NULLS NOT DISTINCT`). Every existing product keeps working unchanged: sold each, no packs, a
plain square tile.

### Base units (PRD-04)

- `each`, `kg`, `g`, `l`, `ml`, `m`. Stock, cost and the main price are per base unit ("USD 4.50
  per kg"). Items sold each take whole quantities at the till; the others take up to 3 decimals,
  as sale lines already do (ADR 0009). `App\Domain\Catalogue\Unit::accepts` is the rule; the till
  gets it with the catalogue streams.
- The unit may change until the variant's stock first moves. After that the unit is locked, because
  a change would reinterpret its stock. Built in Stage 5, slice 2a (ADR 0027): `SaveProduct` refuses
  the change and the product form disables the unit.

### Packs (PRD-03)

- A pack is `factor` base units: a whole number for items sold each, up to 3 decimals for measured
  units (a 2.5 kg bag), never 1 and never zero. Up to 10 per variant, names unique per variant
  whatever the case. Each is sold at the till, bought from suppliers (Stage 5 receiving), or both.
- A pack has its own barcodes, unique in the business with every other barcode. Scanning a case's
  barcode will sell one line of one case: stock goes down by the factor (Stage 5).
- **Price rule** (`Pricing::lookupPack`, mirrored by `lookupPackPrice` in `@pos/core`, cases in
  `test-vectors/pack-prices.json`): the pack's own prices by the same rule as any item (that
  level, then Retail; worked out from the base currency under derived pricing). Only when the pack
  has no price in that currency does it sell at the single's price for the level and currency
  times the factor, rounded half up once (`Pricing::forPack`). So a case with a typed Retail price
  keeps it at Wholesale, as any item does, and a case with no prices always agrees with its singles
  in every currency.
- **Cost and margin:** a pack's cost is the variant's cost times the factor (`Pricing::forPack`).
  The form shows the pack's Retail margin, and the list flags a product whose pack is priced
  below the cost of its units.
- A pack left out of the form is archived and its barcodes freed; prices and history are kept.
  Every pack price change is in the price history with the pack named, and the product's audit
  entry counts packs added, changed and archived.

### Open price (PRD-06)

- A variant marked "price typed at the till" needs no Retail price; a typed price is only a
  suggestion. Anyone who may sell (`sales.sell`) types it; this is not the price override
  (`sales.price_override`), which changes a fixed price. Such a variant has no packs.

### Tiles and images (PRD-01, PRD-15)

- Tile: one of 12 palette colours (`App\Domain\Catalogue\Tile`), or plain; square or round; or the
  first image, allowed only once the product has one. Removing the last image turns the image
  tile off. Variants share their product's tile; the till asks which variant after the tap.
- Images: up to 5 per product, added on the saved product's page. JPEG, PNG or WebP up to 5 MB,
  re-encoded with GD to WebP at most 800 px and a 200 px thumbnail, turned upright from the
  camera's orientation tag, never enlarged. Re-encoding drops all camera metadata, location
  included. Files are on the private disk `pos.images.disk` (`local` by default; S3 later is a
  configuration change) under `product-images/{business}/{product}`, served only through
  `business.products.images.show` to people who manage the catalogue in that business. Reordered
  and removed at once, apart from the product form; removing deletes the files after the
  transaction. Audited: `product.image_added`, `product.image_removed`, `product.images_reordered`.
- Image processing is local (GD), not an external service, so it is not behind a `Contracts/`
  interface.

### Offline, delayed sync and two devices

Not synced to tills yet (Stage 2.5 is paused). When the catalogue streams are added:

- **Offline:** a till sells with the units, packs, pack prices and tiles it last received, and
  works out pack prices itself with `@pos/core`. Each sale line will store its unit, pack and
  factor with its price (Stage 5), so a later change never alters a stored sale. Thumbnails are
  downloaded on Wi-Fi; a till without them shows the colour tile.
- **Sync delayed by days:** a sale of a pack that was renamed, repriced or archived since is stored
  as it was made, never refused. Stock is deducted by the factor stored on the line, not today's.
- **Two people editing the same product:** the last save wins, as for the rest of the product
  (ADR 0017); every price change of both saves is in the history. Two uploads at once cannot both
  take the fifth image place (the product row is locked).

## Consequences

- Stage 5: `sale_lines` gains the unit, pack id and factor; stock movements are in base units;
  goods received can be entered in a bought pack; `sale_lines.item_id` gets its foreign key.
- The till's units, tiles and thumbnails come with the catalogue streams after the spike.
- PHP's upload limit must allow 5 MB files (`upload_max_filesize` and `post_max_size` of at least
  8M) in every environment; a larger photo is refused with the same message.
- Weight-embedded scale barcodes (PRD-05) and bundles (PRD-07) are P2.
- Mutation testing for `Pricing::forPack` and `lookupPack` runs in CI; this machine has no
  coverage driver.

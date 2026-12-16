# 0025. Till app design: mobile first, the Sneat look, screens and offline catalogue

- Status: Accepted. Slices 1 to 13 (the catalogue streams, Unlock and Sell; Pay and Done; the line
  sheet and discounts; method tiles and tender references; categories, keypads and the logo; the
  centred logo; scanning, thumbnails and receipts; refunds and voids; stock; counting stock;
  exchanges; open tickets; merging and splitting tickets) are built and tests pass. Slice 7 was
  checked at emulator tablet width; the real tablet is still pending, and slices 9 to 13 still need
  their emulator and tablet checks. Slices 5 and 7 need one new native build; slices 8 to 13 need
  none.
- Date: 2026-12-09
- Refines: [ADR 0013](0013-sync-spike-device.md) (replaces the spike screens), [ADR 0024](0024-back-office-design-navigation-and-lists.md)
  (the same look on the till), [ADR 0006](0006-sync-and-conflicts.md), [ADR 0020](0020-units-packs-open-prices-tiles-and-images.md) (tiles)
- Spec: 11 (hardware), 12.1 and 12.3 (UI), POS-01 to POS-12, CUR-05 to CUR-09, PAY-01, PAY-05 to PAY-08, PAY-10, PRD-15, RCP-04 to RCP-06, DEV-02 (slice 7: POS-02, PRD-15, RCP-05)
- Code: `apps/pos-mobile`, a new `packages/tokens`, `packages/core` (pricing), `infra/powersync/sync-config.yaml`,
  `infra/powersync/publication.sql`, `apps/platform/app/Domain/Money/Pricing.php` (`forTill`),
  `apps/platform/app/Http/Controllers/Api/V1/Catalogue/ThumbnailController.php`,
  `test-vectors/{till-prices,rates-in-force,quick-cash,method-portions}.json`

## Context

The Stage 2.5 spike passed on a 3 GB Android 10 tablet (ADR 0013), but its screens were built to
prove sync, not to sell: one free-text item, typed prices, raw ISO dates, a phone layout stretched
across a tablet, and red PowerSync errors while offline. Products entered in the back office never
reach the device.

Shops will run the till on whatever they have: a shop tablet, an all-in-one terminal, or **the
owner's or cashier's personal phone**. The smallest supported device is an Android 8 phone with
2 GB RAM and a 360 × 640 dp screen (spec 11). The owner wants the clean, minimal Sneat look of the
back office on the till as well.

## Decision

### 1. Mobile first, then wider

Every screen is designed for a **360 dp wide portrait phone first**, then gains columns as space
allows. Layout follows the window width, not the device type, so a phone in landscape, a
foldable or a split screen all work.

| Width | Name | Layout |
|---|---|---|
| < 600 dp | Compact (phones) | One pane. Bottom tab bar. Cart is a bar at the bottom that opens full screen. |
| 600–839 dp | Medium (small tablets, phones in landscape) | Product grid plus a cart pane on the right (320 dp). Bottom tab bar. |
| ≥ 840 dp | Expanded (tablets, terminals) | Navigation rail on the left, product grid, cart pane on the right (360 dp). |

- Portrait and landscape both work (spec 12.1); nothing is locked to one orientation.
- Touch targets are at least 48 × 48 dp; primary buttons are 52 dp tall and full width on phones,
  within reach of a thumb.
- The system font size is respected up to 1.3×; layouts are checked at that size.
- No screen needs horizontal scrolling at 360 dp, except chip rows that scroll on purpose.

### 2. Personal phones

A personal phone is registered exactly like a shop device (owner sign-in with 2FA, bound to a
shop and counter) and counts against the plan's device limit (ADR 0016). Because the phone also
holds the person's own apps:

- The local database stays encrypted (SQLCipher, ADR 0013); nothing about sales goes into
  notifications, the share sheet or the gallery unless the cashier sends a receipt.
- The till **locks to the PIN screen** after the business's idle time (default 2 minutes) and
  whenever the app goes to the background for more than 30 seconds.
- Remote deactivation (DEV-02) stops the app selling. Its data is cleared only once nothing is
  waiting to upload (slice 19).
- The app does not need camera, Bluetooth or storage permissions until a feature uses them, and
  asks for each at that moment with a one-line reason.

### 3. The look: Sneat, rebuilt for React Native

- **Shared tokens.** Colours, radius, shadows and spacing move into `packages/tokens` (TypeScript),
  with the values ADR 0024 put in `app.css`. Primary `#696cff`, page `#f5f5f9`, cards white with an
  8 dp radius and the soft card shadow, text `#384551`, muted `#646e78`, borders `#e4e6e8`, and the
  dark palette. A test fails if `app.css` and the tokens drift apart.
- **Public Sans** is bundled with the app (OFL licence) through `expo-font`.
- **Icons** come from `lucide-react-native`, the same family as the back office.
- Content sits on **white cards on the soft grey page**. There is one primary (filled) button per
  screen, and secondary actions are outlined or text buttons.
- **Light and dark** follow the system, with an override in Settings. Text meets WCAG AA contrast
  in both. A bright-shop check: every primary label stays readable at full screen brightness
  outdoors.
- Staff without a photo get initials on one of the five tints from the back office
  (`lib/tint.ts` moves to `packages/tokens`). Product tiles use their colour, shape or image
  (PRD-15, ADR 0020).
- The same rule as ADR 0024: only MIT Sneat material, no Pro code, images or icons.

### 4. Navigation

Expo Router replaces the spike's state switching (ADR 0013 shortcut).

- **Phone:** bottom tabs **Sell · Sales · More**. Customers, Stock and Cash-up join as their
  stages land (5 and 6), behind Pennant flags until done. Stock joined in slice 9, between Sales
  and More, behind `TillStock` and the Inventory module. Count joined in slice 10, before More, only while the shop
  has an open count, behind `TillStockCount`.
- **Tablet:** the same items in a left rail.
- **Header:** the shop and till name, the signed-in cashier's initials (tap to lock or switch
  cashier), and the **sync status pill**.

### 5. Sync status: calm, never alarming

| State | Pill | Detail screen (More → Sync) |
|---|---|---|
| Online, nothing waiting | Green dot, "Online" | Last upload time |
| Offline or server unreachable | Grey dot, "Offline · 3 sales to upload" | "Sales are saved on this phone and upload when you're back online." |
| Uploading | Blue dot, "Uploading 3…" | Progress |
| A sale was flagged or a batch refused | Amber dot, "Needs attention" | The reason, in plain words, and who to tell |

Connection failures are expected offline and are never shown as errors. PowerSync's logger goes
to the debug level in the app. The count shows **sales**, not database rows.

### 6. Screens, in build order

**Unlock (PIN).** The staff list as initials tiles, then a large PIN pad. The business and shop
name are on top. A wrong PIN shakes the dots and says how many tries are left.

**Sell** (POS-01, 02, 03, 06):

```
Phone (360 dp)                         Tablet (≥ 840 dp)
┌────────────────────────────┐        ┌────┬──────────────────────────┬────────────────┐
│ Mbare · Till 1   ● Online  │        │ ☰  │ [Search or scan …]  [⌗]  │ Cart (3)       │
│ [Search or scan …]   [⌗]   │        │Sell│ (Favourites)(Drinks)(…) →│ Bread     2.00 │
│ (Favourites)(Drinks)(…)  → │        │Sale│ ┌────┐┌────┐┌────┐┌────┐ │ Milk 2L   3.50 │
│ ┌──────┐┌──────┐           │        │More│ │Bread││Milk││Sugar││ + │ │  − 1 +         │
│ │Bread ││Milk  │           │        │    │ │2.00 ││3.50││1.80 ││Amt│ │ ────────────── │
│ │ 2.00 ││ 3.50 │           │        │    │ └────┘└────┘└────┘└────┘ │ Total USD 7.30 │
│ └──────┘└──────┘           │        │    │ …                        │ ZWG 292.00     │
│ …                          │        │    │                          │ [  Charge   ]  │
├────────────────────────────┤        └────┴──────────────────────────┴────────────────┘
│ 3 items · USD 7.30 [Charge]│
├────────────────────────────┤
│  Sell     Sales     More   │
└────────────────────────────┘
```

- **Search** matches name, SKU and barcode as you type, under 1 second, from the local database
  (POS-01). Exact barcode matches add the item straight to the cart.
- **Scanning:** the camera button opens a scanner (`expo-camera`). Bluetooth and USB scanners type
  into a hidden input that the Sell screen keeps focused (POS-02).
- **Category chips** start with Favourites (POS-03). Tiles show the name, price and tile colour or
  image: 2 columns on a 360 dp phone, 3 at 480 dp, and more as width allows.
- A **"+ Amount"** tile opens a keypad for a custom amount (POS-06).
- Tapping a tile adds one. Long-press opens the line sheet.

**Cart** (POS-04, 05, 10, 12): a full-screen sheet on phones, a side pane on tablets.
- Lines have a − / + stepper; swipe left to remove.
- Tapping a line opens a sheet for quantity, single or pack (POS-04), a note, a line discount
  (POS-05, up to the role's maximum), and a price override (POS-10, needs permission or a manager
  PIN).
- Cart actions: customer (POS-07, Stage 6), price level (POS-12), cart discount.
- The total shows in the sale currency with the other enabled currencies underneath (CUR-06).

**Pay** (POS-08, CUR-07, CUR-08, CUR-09):
- The amount due is large at the top.
- Currency chips: USD · ZWG · ZAR. Method chips: Cash, plus card, EcoCash and the others as Stage 7
  lands. The method price change (CUR-09) shows before the cashier takes the money.
- **Quick-cash buttons:** exact amount, then the next notes up in the chosen currency (for USD
  12.30: 12.30 · 15 · 20 · 50), and a keypad for anything else.
- Each tender becomes a line: "USD 10.00", "ZWG 80.00 = USD 2.00". "Still to pay" or "Change"
  updates live.
- Change can be given in any enabled currency, split across currencies, with denomination
  rounding (CUR-05, CUR-08).
- **Complete sale** is the only filled button. It finishes in under 2 seconds, online or offline
  (POS-11).

**Done:**
- A large tick, the receipt number, the change due in large type, and the currencies tendered
  with their rate (RCP-04).
- "New sale" is the primary button. Print and Send (WhatsApp) are secondary and come with their
  stages (RCP-01, RCP-02).

**Sales:**
- Today's sales first, grouped by day, times in local time ("Today, 14:02"; no ISO strings).
- Each row shows the receipt number, total, method icons and an "Uploading" or "Needs attention"
  tag when relevant.
- Tapping a row opens the receipt view, with reprint and resend (RCP-05).

**More:** Sync status, Lock, Switch cashier, Appearance (light/dark), About (version, device
code). It also holds the spike measurements screen for as long as the 2 GB check is open.

### 7. The catalogue on the device (Stage 4)

PowerSync streams send the device what it needs to sell offline, for its own business and shop
only. Columns are listed explicitly, as in `sync-config.yaml` today:

- categories, products, product variants, variant barcodes, variant packs;
- the shop's variant prices and price levels;
- tax rates;
- exchange rates (current and future-dated);
- payment methods, method prices and fee rules;
- product image metadata.

- **Cost prices never go to a till.**
- Images download as small thumbnails into the app cache, after the data.
- Prices the till shows and charges come from **one function in `@pos/core`** (shop price, price
  level, derived currency price, method price, rounding), checked against new shared test vectors
  that the PHP side also passes (ADR 0002, ADR 0018).
- Search uses an SQLite FTS table built from the synced products; barcode lookup uses an index.

### 8. Words and numbers

- Every string is in `src/i18n` (English now; Shona and Ndebele in P2).
- Use words shopkeepers use: "Charge", "Change", "Still to pay", "Cash-up".
- Money is always shown as "USD 12.00" with the currency's minor units, never as a float.
- Dates are relative and local ("Today, 14:02", "Yesterday", "Mon 7 Dec").

### 9. Performance on a 2 GB phone

- Lists and grids use `@shopify/flash-list`.
- There are no heavy animations: only short fades and the PIN shake.
- Images are thumbnails only.
- Sale completion, search and app start are measured on the tablet now, and on a 2 GB phone when
  one is available (ADR 0013 carry-forward).

## Consequences

- The spike screens are replaced screen by screen. The spike's sync, PIN and sale-writing code
  stays and moves behind the new screens.
- New packages: `packages/tokens`, plus the Expo libraries `expo-router`, `expo-font`,
  `expo-camera`, `lucide-react-native`, `@shopify/flash-list`, `react-native-svg`. Native
  additions need a new EAS development build.
- Stage 4 grows the PowerSync streams and adds pricing test vectors; Stage 5 then builds on the
  real Sell, Cart and Pay screens.
- A personal phone is a full device for licensing and security. Owners who share a personal
  phone accept the idle lock.

## Slice 1 as built (2026-12-09)

These decisions were made while building slice 1, within the decision above:

- **Staff names.** `memberships.display_name` (expand only) is copied from the person's name when
  they join a business and backfilled for existing memberships. The `users` table still never
  syncs (ADR 0012). A rename after joining does not reach the till yet; the employee pages will
  update it.
- **Shop scope without `OR`.** The business's prices and rates and the shop's own each have their
  own stream into the same local table. This avoids relying on `OR` in a stream filter.
- **Rates on the till.** Every dated exchange-rate row of the business and the shop is synced,
  and `ratesInForce` in `@pos/core` picks the rate in force each minute, so a scheduled rate
  starts on time offline. It agrees with `CurrentRates` on `rates-in-force.json`.
- **One till price.** `tillPrice` in `@pos/core`, with `Pricing::forTill` on the server, runs
  `withShopPrices`, then the single or pack lookup. Rounding uses the currency's price step.
  Both sides pass `till-prices.json`.
- **Money text.** `format` in `@pos/core` now reads "USD 12.00" (it was "12.00 USD").
- **Favourites** are the 24 items this till sells most often, so they need no setting up. A
  chosen-favourites list can follow if shops ask for one.
- **Search** is an FTS5 table outside PowerSync's schema, rebuilt in one statement when the
  catalogue changes. If the SQLite build has no FTS5, it falls back to a plain table searched
  with `LIKE`. `"fts5": true` is set for op-sqlite.
- **Not in slice 1:** the camera scanner (`expo-camera`) and the always-focused scanner input.
  Scanners that type into the search field and press Enter work. Also not in slice 1: product
  images on tiles (image tiles show plain), the line sheet, "+ Amount" and the Done screen's
  print and send.
- A tile is disabled until the till has the product's VAT rate and a price in the sale currency
  (or the item has an open price), so the till never guesses tax.

## Slice 2 as built (2026-12-10)

These decisions were made while building Pay and Done, within the decision above:

- **The screen replays the kernel.** `src/pay/settle.ts` replays every tender and change part into a
  `Settlement` from `@pos/core` on each tap, so "Still to pay", "Change" and the completed sale are
  the kernel's own numbers. A tender or change part the kernel would refuse is not added; the
  cashier sees why in plain words.
- **What is large.** The top card shows what matters now: the amount due, then "Still to pay" after
  a part payment, then the change. Under it, the balance in the other currencies (CUR-06), each
  rounded up to its minor unit so that paying it settles the sale (`Settlement::remainingIn` and
  `remainingIn`, new in both kernels, in `settlement.json`).
- **Notes live in the money kernel.** Banknotes are national facts, the same for every shop, so the
  notes per currency (USD, ZWG, ZAR) are a table in `QuickCash` and `@pos/core`, not a business
  setting. Quick cash shows the exact amount, then the amount rounded up to a whole number of each
  note that could pay it five or fewer at a time (adding the next smaller notes when fewer than
  three qualify), up to three: USD 12.30 gives 12.30, 15, 20, 50. Shared in `quick-cash.json`.
  A currency without notes in the table gets the exact amount and the keypad. A business setting
  can follow if shops ask to hide a note.
- **Methods.** Cash first, then the enabled methods in the business's order, each in the currencies
  it takes and the till accepts. Account and store credit wait for customers (Stage 6). Changing
  the currency keeps the method if it takes that currency, otherwise picks the first that does.
- **Method price on a part payment (CUR-09).** A tender pays the largest portion of the balance
  whose price, with the method's surcharge, fits what was tendered; cash over the full price pays all
  of it and the rest is change (`MethodPrice::portionPaidBy` and `methodPortion`, in
  `method-portions.json`). The surcharge on the balance shows on the Pay screen before the money is
  taken, and a non-cash method's exact button includes it.
- **A surcharge is its own sale line**: standard-rated at the VAT rate the till has, and always
  tax-inclusive (ADR 0009, ADR 0019). `sale_lines.price_includes_tax` (expand only) marks it, and
  `CheckSale` passes it to the cart calculator, so the server's recompute agrees when prices
  exclude tax. A sale with a surcharge cannot complete until the till has the standard VAT rate.
- **Method discounts are not applied yet.** A discount line is a negative sale line, which neither
  kernel allows (allocation weights must not be negative). The Pay screen says the discount is not
  applied, and the sale is charged at the shown price. Applying them is a money-kernel change of its
  own, with vectors.
- **Fees (PAY-12)** are shown before tender as "paid by the shop" and stored as the total on
  `sale_tenders.fee_minor`. The national IMTT rates now stream to tills (global, like VAT rates),
  so IMTT is included when the business bears it. The separate IMTT and provider columns wait for
  Stage 5, as ADR 0019 planned.
- **Which method.** `sale_tenders.method` keeps a built-in key, or `custom` for the business's own
  method, and the new `sale_tenders.payment_method_id` (expand only, no foreign key, so a sale is
  never refused) names the method.
- **Change** is offered in every accepted currency that has a smallest cash denomination. The
  suggestion in the chosen currency is given when the sale completes; "Split change" keys a part in
  one currency and suggests the rest in another (CUR-08), each rounded to the smallest cash in the
  business's rounding direction (CUR-05).
- **Keypad, not the system keyboard.** A 3 × 4 keypad (digits, point, delete) is lighter than the
  system keyboard on a 3 GB tablet and never covers the buttons. Phones open it with "Other amount";
  from 600 dp it sits beside the tenders, always open while money is owed.
- **Done** reads the sale back from the local database, so it shows what was saved: the change parts
  in large type, and each tender with "1 USD = 26.5 ZWG" when it was not in the main currency.
  Print and Send are shown disabled until their stages.
- **Sales rows** show the icon of each method paid by (cash, card, mobile money, bank). The
  "Uploading" and "Needs attention" tags were already there.
- **Not in slice 2:** method discounts (above), tender references and verification (PAY-10, Stage
  5 and 7), and the receipt view with reprint (RCP-05). A non-cash tender in a currency with a
  larger minor unit than the sale currency (a USD card payment on a ZWG sale) can round a cent over
  the balance; the till refuses it, and the cashier keys a cent less and takes the rest in cash.
- **No new native build.** Slice 2 adds no native package; the local schema change (an `imtt_rates`
  table and two columns) is JavaScript and reaches the app through Metro.


## Slice 3 as built (2026-12-10)

These decisions were made while building the line sheet, "+ Amount", the cart discount, the price
level and method discounts, within the decision above:

- **Adjustment lines.** A method surcharge or method discount line is an *adjustment* in both
  kernels (`CartLine::of(adjustment: true)`, `adjustment` in `@pos/core`): it may have a negative
  price, takes no line discount and **no share of the cart discount**. The cart discount is shared
  only across the item lines, on their amounts after line discounts. On the server the line's new
  `sale_lines.kind` (`item`, `custom`, `surcharge`, `method_discount`; expand only) says which
  lines are adjustments. Slice 2 sales have no kind and no cart discount, so they still check.
  Shared in `cart.json`.
- **Signed allocation.** Largest remainder now takes negative weights, as long as they do not add
  up to zero: a negative weight gets a negative share, by the same floor-then-largest-remainder
  rule. Results for non-negative weights are unchanged. This is what lets a negative line sit in a
  tax group: VAT is still worked out once on the group total and allocated back. Shared in
  `allocation.json`; ADR 0009's cart rules otherwise stand.
- **A method discount follows the goods' VAT.** It becomes one negative, tax-inclusive line per
  VAT category of the cart, split in proportion to what the customer pays in each
  (`MethodPrice::discountLines`, `methodDiscountLines`, `method-discount-lines.json`). A discount
  lowers the price of what was sold, so a basket of zero-rated bread never earns negative
  standard-rate VAT. A surcharge stays one standard-rated line (ADR 0019). The Pay screen shows
  "EcoCash takes off USD 0.62" before the money is taken, and the "not applied" note is gone.
- **Role limits.** A discount is within a role's limit when discount × 100 ≤ base × maximum
  percentage, compared exactly (`Discount::withinLimit`, `discountWithinLimit`,
  `discount-limits.json`). The base is the line before its discount, or for the cart discount the
  items after their line discounts. A line or cart discount above the cashier's limit, any
  discount without "Apply discounts", a price override without "Override prices" and a level
  other than Retail without "Change price level" need an approver. Roles and PIN hashes already
  sync, so the approver picks their name and types their PIN offline, as at Unlock (5 tries, then
  a doubling wait). Only people whose role has "Give approvals", and for a discount a limit that
  covers it, are offered.
- **The audit trail.** A line keeps `list_price_minor` (the till price before an override) and
  `approved_by_membership_id`; a sale keeps `price_level_id`, `price_level_approved_by_membership_id`
  and `cart_discount_approved_by_membership_id`. All expand only, with no foreign keys, so a sale
  is never refused. On arrival, `CheckApprovals` flags `approval_missing` when the cashier's role
  (as it is now) did not allow the change and no approver who may approve it is named, and
  `AuditSaleApprovals` writes one audit entry per override and per approved discount or level,
  with the receipt and the approver's name. Activity shows them under a new Sales area.
- **Line sheet.** Opened by tapping a cart line, or by long-pressing a tile (the line is added
  only on "Add to cart", and never merged into a line already there). Quantity has a stepper and
  the keypad; decimals only for measured units (ADR 0020), and packs are counted whole. Single or
  pack chips show each price from `tillPrice` at the cart's level. A line with a note, a discount
  or an overridden price is kept apart: tapping the tile again starts a new line. A custom amount
  or a typed open price can be retyped without counting as an override. An approval stands while
  the line's price and discount stay as approved; changing either asks again.
- **"+ Amount"** is the last tile of every category (not in search results). It takes a name
  (default "Custom amount"), the amount on the keypad in the sale currency, and a VAT category
  from those the till has a rate for, standard first. It is priced like any item, so the
  business's tax-inclusive setting applies. Disabled until the till has the standard VAT rate.
- **Price level.** Chips above the cart lines when the business has more than one level. Switching
  reprices catalogue lines with `tillPrice` at that level and changes the tile prices; custom
  amounts, typed open prices and overridden prices stay. A line the level cannot price keeps its
  price. A new sale starts at Retail.
- **Approval** is a step inside the same dialog rather than a second dialog, so no modal opens on
  top of another (light on the 3 GB tablet).
- **Not in slice 3:** customers (POS-07, Stage 6); the unit, pack id and factor on sale lines
  (Stage 5, ADR 0020); FDMS treatment of negative lines (Stage 9, to be checked against
  `docs/fdms/`).
- **No new native build.** Slice 3 adds no native package; the new local columns are JavaScript
  and reach the app through Metro.

## Slice 4 as built (2026-12-10)

These decisions were made while building the payment method tiles and tender references (PAY-01,
PAY-05 to PAY-08, PAY-10), within the decision above:

- **Method tiles, not chips.** Pay shows the methods as a grid that wraps and never scrolls sideways:
  2 columns on a 360 dp phone, 4 once four 88 dp tiles fit (`methodColumns`), never 3, which would
  leave the fourth default method alone on a row. A fifth method starts a new row. The side pane
  on Pay grows from 380 dp to 472 dp from 840 dp (`payPaneWidth`) so a tablet gets four across.
  Each tile is at least 72 dp tall, with the logo or icon above the name (two lines at most, so a
  long custom name fits a narrow tile) and the method's price change small underneath
  (`methodPriceText`: "+2%", "−USD 0.50", "+1.5% + USD 0.10"). The selected tile has the primary
  border and tint. Every method the till offers is shown; one that does not take the chosen
  currency is disabled and says which currencies it takes to a screen reader.
- **Order.** Cash, EcoCash, Card and Bank transfer lead, then the rest in the business's order
  (`tillMethods`). Owners cannot reorder built-in methods, whose positions follow the enum
  (Cash, Card, Bank transfer, EcoCash…), so the till applies this order itself; the back office
  list is unchanged. Account and store credit still wait for customers (Stage 6).
- **One logo map.** `src/till/method-logos.ts` maps a method key to a brand image or a lucide icon:
  Cash `Banknote`, Card `CreditCard`, Bank transfer `Landmark`, OneMoney `Smartphone`, Account
  `BookUser`, Store credit `Wallet`, the business's own methods `CircleDollarSign`, and EcoCash
  its logo. `MethodIcon` draws it on tiles, tender lines and Sales rows. No brand mark is drawn or
  copied: a brand image is used only when its PNG ships with the app. Card and OneMoney already
  name the image they would use; adding `assets/methods/card.png` (with @2x and @3x), its name in
  `METHOD_IMAGES` and its import in `components/method-images.ts` shows it, and `types:check` fails
  if the import is missing.
- **The EcoCash logo** is `assets/Ecocash-Logo.png` (1471 × 420, the source) resized to
  `assets/methods/ecocash.png` at 96, 192 and 288 px wide (about 3.6, 9 and 14 KB); only the small
  copies are bundled. It is drawn with React Native's `Image` and `resizeMode="contain"` at a fixed
  ratio, never stretched. `expo-image` (`contentFit`) was not added: it is a native module and
  would need a new build for no visible gain on a 22 dp logo. The logo is transparent with a dark
  blue "Eco", so in dark mode it sits on a small white plate.
- **Currency and change chips wrap** in a row instead of scrolling sideways. The Sell category chips
  are unchanged (they scroll on purpose, section 1).
- **Tender references (PAY-10).** Nothing new was needed in the method settings:
  `payment_methods.needs_reference` (ADR 0019) already synced to the till. A tender by an
  electronic method whose setting is on shows a field on its tender line, named for the method:
  "EcoCash transaction ID", "OneMoney transaction ID", "Card slip or approval code", "Transfer
  reference", or "Reference" for the business's own methods. Cash, account and store credit never
  ask. Complete sale stays disabled, with "Type the EcoCash reference before completing the sale.",
  until each one is filled. The reference is trimmed, at most 64 characters, typed with the system
  keyboard (letters and dots), and works offline like the rest of the sale.
- **Stored on the tender.** `sale_tenders.reference` (string 64, nullable, expand only) is written
  in the sale's local transaction and uploads with it; the stream sends `sale_tenders` with
  `SELECT *`, so the column reaches other tills of the business without a sync-config change.
  The upload accepts it (`max:64`).
- **Checked on arrival, never refused.** `CheckReferences` (run by `CheckSale`) finds the tender's
  method by `payment_method_id`, then by its built-in key, and flags the new
  `reference_missing` when the method takes a reference, its setting (as it is now) asks for one
  and the tender has none or only spaces. The flag names each tender and its method. A method the
  server does not know is not checked. Sales from slice 2 and 3 apps carry no reference, so their
  electronic tenders are flagged: none have been used in a shop yet.
- **Not in slice 4:** verifying a reference with the provider and reconciliation (PAY-10, PAY-11,
  Stage 7), showing the reference on Done and the receipt view (RCP-05), the plain-words text for
  flag reasons on More → Sync (they show their code today), and the camera scanner.
- **No new native build.** Slice 4 adds no native package. The new PNGs and the local column reach
  the app through Metro; restart Metro with `--clear` so it picks up the new asset folder.

## Slice 5 as built (2026-12-10)

These decisions were made while fixing the missing category chips, redesigning the keypads and
adding the ZimOrbit logo, within the decision above:

- **Why categories went missing.** Two things together. The dev database lacked the slice 3 and 4
  migrations, so every sale upload failed on `sale_lines.kind` from 12:13 that day, and the till
  kept saying "Uploading 5…". PowerSync does not apply a downloaded checkpoint while local uploads
  are waiting, so the till's catalogue stayed as it was. A product moved into Grocery afterwards
  never reached it, and `useCatalogue` hid every category with no product on the till, so the
  Grocery chip disappeared. Price and VAT were not the cause: a product without them is a
  disabled tile but still counts. Running the migrations let the five sales upload (three are
  flagged `reference_missing`, as slice 4 expected) and the catalogue apply.
- **Every category gets a chip (POS-03).** Each synced, non-archived category shows, whether or
  not a product on this till is in it, so a sync delay or products switched off show as an empty
  category, never as a chip that disappears. An empty category says "No items in Grocery on this
  till yet…" above the "+ Amount" tile, which every category keeps. The assembly moved out of the
  hook into `buildCatalogue` (`src/catalogue/build.ts`), which is pure and tested on Node.
- **Chip order.** Categories have no position and no parents; the back office lists them by name
  (archived last, and the till never has archived ones). The till sorts the same way, ignoring
  case and accents (`Intl.Collator`, base sensitivity), which matches PostgreSQL's language
  collation (checked on the dev database: apples, Bread, Électrique, zinc paint). A database
  created with the `C` collation would put capitals first in the back office. Names that differ
  only in case cannot both exist (`categories_name_unique` on `lower(name)`); the id still breaks
  any tie so the row never reorders. If owners ask for their own order, a `position` column (expand only) and a stream
  column would follow; subcategories would be a separate decision.
- **Keypads in the Sneat look.** One `KeypadKey` for both pads: a white card key with a hairline
  border and the navbar shadow that turns the soft primary tint, with primary text and border,
  while pressed. Amount keys are 56 dp tall in a 3 × 4 grid that fills its width (from a 360 dp
  phone to the Pay side pane); PIN keys are 76 × 64 dp circles. The bottom row is the point, 0 and
  a lucide `Delete` key; where the field takes no decimals (a whole-unit quantity, a currency
  without minor units) the point becomes 00. `typeKey`, `typeQuantity` and `typePercent` are
  unchanged: `pressKey` sends "00" as two "0" presses through them (`src/keypad.ts`, tested).
- **The amount display.** `AmountDisplay` shows the typed amount right-aligned in display type
  with the code muted before it ("USD 12.30"; "12 %" for a percentage), a static primary caret
  (no blinking, section 9) and a soft primary underline, read out as one phrase and announced
  as it changes. Used on Pay, "+ Amount" and the cart discount; the line sheet keeps its small
  field boxes above the pad. Never the system keyboard.
- **Haptics.** `expo-haptics` gives each key Android's own "virtual key" feedback, which the
  system Touch feedback setting turns off. It is loaded lazily and any failure is ignored, so a
  build from before slice 5 still runs the new keypads through Metro. It adds the `VIBRATE`
  permission, a normal one that Android grants at install without asking.
- **Font scale and small phones.** Digits scale with the system font up to 1.3×. On Unlock the
  logo sits above the business name, with the sync pill beside the logo; on a phone shorter than
  720 dp it hides while the PIN pad is open, so the pad, the message and "Someone else" fit on a
  360 × 640 dp phone at 1.3×. Checked on the emulator at that size.
- **The ZimOrbit logo.** Built from the transparent masters in the back office's `public/logo/`
  (`zimorbit-pos-light.png` for light themes, `zimorbit-pos-dark.png` for dark), which the
  designer supplies for each theme, so no colours are changed in code. In `assets/brand/` at 1x,
  2x and 3x: the horizontal wordmark at 200 dp (Unlock) and 128 dp (More → About), and the
  launch artwork (the planet centred above the wordmark) at 160 dp. `ZimOrbitLogo` picks the
  copy for the theme.
- **App icon, adaptive icon and splash.** `icon.png` is the planet mark on white; the adaptive
  icon is the mark inside the safe zone on a white layer, with a themed (monochrome) layer for
  Android 13 whose planet core and front orbit dots are cut out; the splash is the launch
  artwork on the page colour (`#f5f5f9`, dark `#232333`) through the `expo-splash-screen` config
  plugin. The mark is about 490 px wide in the master, so the 1024 px icon is enlarged about
  1.5×; a vector or 1024 px source of the mark would sharpen it.
- **A new native build.** `expo-haptics` and `expo-splash-screen` are native modules, and the
  icon and splash are baked into the build, so slice 5 needs a new EAS development build. Until
  then the category, keypad and logo changes work through Metro (restart it with `--clear` for
  the new `assets/brand` folder), without haptics and with the old icon and splash.
- **Not in slice 5:** telling the cashier when uploads keep failing. A server error kept the pill
  on "Uploading 5…" for hours; after repeated failures it should turn to "Needs attention" with a
  plain reason (section 5). Also not in slice 5: a chosen category order, subcategories and the
  camera scanner.

## Slice 6 as built (2026-12-10)

A follow-up to slice 5: the logo is centred, the way a launch screen should be, and the boot and
splash screens match it.

- **Unlock, centred.** The header is the business and shop names with the sync pill again; the
  logo leaves it. Choosing who is selling, a stacked launch logo (the mark above two centred
  lines of wordmark, 120 dp wide) sits centred above "Who's selling?". On the PIN pad the
  112 dp horizontal logo replaces the avatar, centred above "PIN for …", the dots and the keys.
  This replaces slice 5's "logo above the business name" and its hide-on-short-phones rule: the
  pad view has room for the logo at 360 × 640 dp and 1.3× (checked on the emulator).
- **The boot screen.** While the database opens and fonts load, `_layout.tsx` shows the stacked
  launch logo (160 dp) centred on the page colour, following the system light or dark setting
  (the till's own theme is not loaded yet), so the native splash hands over without a jump.
- **The splash.** `splash-icon.png` and a new `splash-icon-dark.png` are 1024 px with the art
  440 px wide, so the whole stacked logo stays inside the circle Android 12+ shows of a 288 dp
  splash icon (radius one third of the side). `app.json` sets `imageWidth: 288` and a dark
  image and background (`#232333`).
- **`BrandImage`** (`src/components/ZimOrbitLogo.tsx`) takes a variant (`launch`, `large`,
  `small`) and a scheme, so the boot screen can use it before the theme provider exists;
  `ZimOrbitLogo` wraps it with the till's theme. Assets: `assets/brand/launch*.png`, light and
  dark, 1x, 2x and 3x.
- **Native build.** The splash images are baked into the build, so they show after the next EAS
  development build (the one slice 5 already needs). The Unlock and boot-screen changes work
  through Metro now.

## Slice 7 as built (2026-12-10)

These decisions were made while building barcode scanning (POS-02), Sell tile thumbnails (PRD-15)
and the Sales receipt view (RCP-05), within the decision above:

- **One scan path.** A code from a keyboard-wedge, Bluetooth or USB scanner, a terminal's
  built-in scanner, the camera, or Enter in the search box goes through `resolveScan`
  (`src/scan/resolve.ts`, pure and tested). The code is cleaned (the Enter, Tab, spaces and
  control characters a scanner adds are dropped; more than 48 characters is noise), then looked up
  offline: the barcode, then its UPC-A or EAN-13 twin (the same code with or without a leading 0),
  then an exact SKU. A pack barcode adds one pack line, which is `factor` units at the pack price
  from `tillPrice`. A pack the till does not sell is never swapped for a single, which would charge
  one unit for six. An open-price item opens the price keypad. A known barcode for a product not on
  this till, or one the till cannot price, says so in plain words. An unknown code says it may
  arrive when the till is online and offers "Search instead".
- **The variant picker on a scan.** Barcodes are unique per business, so a barcode names one
  variant. The picker (`ScanChoiceSheet`) opens only when the local database briefly holds more
  than one match, while a sync moves a barcode, or when an SKU matches several variants.
- **The hidden scanner input** (`ScannerInput`) is a `TextInput` that cannot be seen and never
  opens the soft keyboard (`showSoftInputOnFocus={false}`). It holds focus while Sell is on screen,
  no dialog is open and the search box is not in use; when the search box's keyboard closes, the
  scanner gets focus back. A code ends with Enter or Tab, or, for scanners that send neither,
  after a 600 ms pause once it has at least 8 characters (EAN-8). On the emulator, adb typing
  with a 250 ms pause split one code into two, so the pause and the minimum length were raised.
  Every scan restarts the idle lock, so a cashier scanning without touching the screen is not
  locked out. With a hardware keyboard or scanner connected, Gboard may show its small floating
  toolbar instead of the keyboard; that is Android's, not the till's.
- **The camera scanner** (`CameraScanner`, `expo-camera`) opens from the scan button in the search
  box. It asks for the camera the first time, with one line saying why ("ZimOrbit uses the camera
  only to scan barcodes. No photos are taken or saved.", the owner's choice). The same text is the
  iOS permission string in `app.json`, the one string outside `src/i18n` because the build
  needs it. If the camera has been refused for good, it offers Android Settings. The scanner stays open
  so a basket can be scanned in one go (owner's choice): each new code adds its item with a tap and
  "3 scanned". A code is taken again only after it has been out of view for 1.5 s
  (`repeatGuard`). EAN-13/8, UPC-A/E, Code 128/39/93, ITF-14 and Codabar are read. The light can
  be turned on. A price or a choice closes the camera and opens its dialog, so no dialog opens over
  another. The microphone permission is left out (`recordAudioAndroid: false`).
- **Built before the camera module.** `requireOptionalNativeModule('ExpoCamera')` is checked
  before importing `expo-camera`, because importing it without the native module logs an error
  first. A build from before slice 7 says "This copy of the app cannot use the camera yet" and the
  other ways to scan still work.
- **Thumbnails: the server side.** The till synced which images exist but had no way to fetch
  one. The only route served the back office's signed-in managers. New:
  `GET /api/v1/catalogue/images/{image}/thumb` (`ThumbnailController`), for active devices only,
  found through the device's business scope (another business's image is a 404) and limited to
  600 a minute per device (`catalogue-images`). It sends the 200 px WebP, never the full-size
  image, with `Cache-Control: private` and an ETag from the image's `updated_at`, so a till that
  holds this version gets a 304. A missing file is a problem document. No sync-config change: the
  till builds the URL from the image id, so no host or storage path is stored.
- **Thumbnails on the till** (`useThumbnails`, `src/catalogue/thumbs.ts`). Only for products whose
  tile is their image (`tile_image`), the first image by position. The file is
  `documentDirectory/thumbs/{image}-{version}.webp`, the app's own folder, never the gallery.
  Missing files download one at a time while the till is online, with the device token. A file
  that is not WebP (an error page) is thrown away. Downloads go to `.part` first, so a broken
  download never shows. Files no tile needs (an old version, a removed image) are deleted. The
  image sits on top of the tile above the name and price. Until the file arrives, or if it cannot
  be shown, the tile looks as it did before. `expo-file-system` is now declared in `package.json`.
  It was already in the native build through `expo` (checked in the installed APK).
- **Sales are this till's own** (RCP-05). The list shows only this device's sales, newest first,
  100 at a time with "Show earlier sales"; the "Other till" rows are gone. Tapping a sale opens its
  receipt: full screen below 840 dp (`/receipt/[id]`), beside the list from 840 dp. The method icons
  wrap under the receipt number when a row is narrow.
- **The receipt view** (`ReceiptView`, built by the pure `buildReceipt`) reads only what the sale
  stored and works no amount or rate out again (ADR 0002). It shows:
  - who and when;
  - each line as quantity × price, with its own discount and note;
  - the subtotal, the discounts, VAT per rate ("Includes VAT 15.5%", or "VAT 15.5%" when added;
    a surcharge is its own inclusive group), the total, and the rounding and amount paid when
    rounded;
  - each tender with its stored converted amount, rate and reference, and the change given.
  A line's amount before discounts is its stored amount plus its two stored discounts, added with
  `@pos/core`. Quantities synced back as "2.000" read "2". Reprint and Send again are shown
  disabled until RCP-01 and RCP-02.
- **Flags in plain words.** `flagText` gives every `SaleFlagReason` a sentence, used on the receipt
  and on More → Sync (which showed codes since slice 4). A reason this app does not know yet shows
  its code.
- **Offline, late sync, two devices.**
  - Scanning, thumbnails already downloaded and receipts all work from the local database offline.
  - When sync is days late, a new barcode reads as unknown with that explanation, an image keeps
    its old file, and a sale stays "Uploading" without changing.
  - Tills only read barcodes and images (the back office writes them), and a sale is written by
    one device and never changed, so two devices have nothing to merge.
- **A new native build.** `expo-camera` is a native module, and its permission and plugin are
  baked into the build: the same EAS development build slice 5 needs. Everything else in slice 7
  runs through Metro on the current build.
- **Not in slice 7:** reprint and resend (RCP-01, RCP-02); refunds on the receipt (Stage 5);
  GS1-128 element strings (weights and prices in the barcode) and in-store weight labels; a
  setting for scanners that send a prefix.

## Slice 8 as built (2026-12-11): refunds and voids

The rules are in [ADR 0026](0026-refunds-voids-and-ledgers.md). These are the till's decisions,
within the decision above:

- **From the receipt.** The receipt view gains **Refund** and **Void** under the payment card.
  Refunds show in their own card against the sale, from any till of the business:
  - each refund's receipt number, when and by whom;
  - its lines ("1 × refunded"; "Damaged, not back in stock" when marked);
  - how it was paid back, and any rounding;
  - the total refunded.

  A voided sale shows a red banner with when, who approved it and the reason, and the two buttons
  are gone. When a void is not allowed, the reason is shown under the disabled button:
  - another till;
  - another day;
  - part refunded;
  - already voided.
- **The refund screen** (`/refund/[id]`, full screen on every width) has two steps.
  1. Pick: each line of goods with "1 of 2 left to refund", − and + steppers (one unit at a time,
     never below 0 or above what is left; `nudge`), and a **Damaged** chip. Method lines are not
     listed; a note says card fees and method discounts come back in proportion. The total comes
     from `planRefund` (the kernel), so the till and the server agree to the cent.
  2. Pay back: currency chips (the sale's currencies and the till's), the stored rate or "today's
     rate" under them, then Cash, each electronic method that takes the currency, and Customer
     wallet when the flag is on. The amount box is pre-filled with the kernel's suggestion; a
     different amount can be typed. Each payout is listed with Remove and, where the method asks
     for one, its reference. **Complete refund** is enabled when nothing more is owed and every
     reference is filled.
- **Approval.** Above the cashier's refund limit (or without `sales.refund`), **Pay back** asks
  for a manager's PIN first. Only people whose own limit covers the refund are offered. A void
  always asks, from people with both void and approval rights.
- **Pure and tested** (vitest), in `src/refund/refund.ts`:
  - `refundable`, `planRefund`, `nudge`;
  - `refundRates`;
  - `payBack` (replays the payouts through `Payout`, like `settle` on Pay);
  - `voidBlock` and `hararDay`;
  - `voidPayback`, which shows what to hand back on a void: net cash per currency (or change to
    take back) and each electronic payment to reverse with its provider.

  In `src/till/rights.ts`: `needsRefundApproval`, `mayApproveRefund`, `mayApproveVoid`. In
  `upload-items.ts`:
  - a refund or void carries its own device time;
  - `restock` goes as a boolean;
  - flags on a refund, its rows or a void land on the original sale.
- **Writers** (`src/refund/save.ts`). `saveRefund` writes the refund, lines and payouts in one
  transaction. It checks payouts plus rounding equal the refund, and takes the next receipt number
  from the till's counter. `saveVoid` writes one row. `saveSale` now stores `pack_id` and the
  pack's `pack_factor`, so stock moves by the pack.
- **Local schema.** `refunds`, `refund_lines`, `refund_payouts` and `sale_voids` are synced
  (PowerSync streams, business-wide), so every till sees every refund and void.
- **No new native module.**

Still to check on the emulator and tablet: light and dark, font scale 1.3, 360 × 640 dp. This was
not done while building the slice, because the emulator's staff PINs are the owner's.


## Slice 9 as built (2026-12-11): stock

The rules are in [ADR 0027](0027-stock-levels-and-adjustments.md) part 8 (Stage 5, slice 2b).
These are the till's decisions, within the decision above:

- **The Stock tab** (`/stock`): a search box (name, SKU, or a barcode through `variant_barcodes`,
  so a keyboard-wedge scanner works), status chips (all, below zero, out, running low) and an
  "As of last sync" line that counts this till's changes still to upload. Each row
  shows the item, its level in its unit and a status pill: below zero red, out grey, running low
  amber. Tapping a row opens the item panel: beside the list at ≥ 840 dp, a sheet below that.
  The panel shows the level, "low at", the last adjustments here, and **Add** and **Remove**.
  The tab redirects to Sell if the flag is turned off.
- **Adjust sheet.** Reason chips for the direction, a quantity field in the item's unit (whole
  units unless the unit allows fractions), "now" and "after", and a note (required for "other").
  Without `stock.adjust`, saving asks for a manager's PIN (`ApprovalStep`). One item per
  adjustment.
- **Selling below zero.** The cart shows "{n} in stock" in amber under short lines. **Charge**
  opens a sheet listing the short items: in warn mode with "Sell anyway"; in block mode with only
  "Back to the cart". Nothing is checked before the till's first sync.
- **Sync.** Adjustment flags from the server show under Sync status like sale flags, with their
  own wording (`stockFlag.*`).
- **Pure and tested** (vitest): `src/stock/levels.ts` (`tillLevels`, `pendingChange`,
  `stockStatus`, quantities as bigint thousandths), `shortages.ts` (`shortages`, `stockCheck`),
  `adjust.ts` (`reasonsFor`, `adjustmentProblem`, `signedQuantity`) and `list.ts` (`stockRows`).
  In `src/till/rights.ts`: `needsAdjustApproval`, `mayApproveAdjustment`.
- **Writer** (`src/stock/save.ts`): `saveAdjustment` writes the adjustment and its line in one
  transaction, with the till's UUIDv7 ids.
- **State.** `StockProvider` (inside `TillProvider`, around `CartProvider`) reads levels, the
  till's waiting rows, the setting and the flags, for the cart and the tab.
- **No new native module.** Camera scanning on the Stock tab is not built yet.

Still to check on the emulator and tablet: light and dark, font scale 1.3, 360 × 640 dp, and the
tab with the flag on.

## Slice 10 as built (2026-12-13): counting stock

The rules are in [ADR 0029](0029-stock-takes.md) part 4b (Stage 5, slice 4b). These are the till's decisions, within
the decision above:

- **The Count tab** (`/count`), between Stock and More. It shows only while all of these hold:
  - the `TillStockCount` flag is on;
  - the business has the Inventory module;
  - the signed-in person has `stock.count`;
  - the shop has a count counting or in review (`countTabOn`).

  So the bottom bar is back to four tabs between counts. It redirects to Sell when that stops being true.
- **Counts.** With one open count the tab opens it; with more, a list of cards (number, kind, Blind, status, note).
  A count shows its progress ("12 of 40 items counted"), this till's entries still to upload, and in review a card
  saying counting has finished. A count in review takes no more counts and its rows cannot be tapped.
- **Items.** Each row shows the item and SKU, "Your count 3 each" (or "Not counted by you"), everyone's total (or
  "Not counted yet"), and "Added while counting" or "Recount" badges. There are filters (all, not counted, counted)
  and search by name, SKU or barcode. There is never an expected quantity or a difference.
- **Scanning.** The hidden `ScannerInput` (keyboard-wedge, Bluetooth, USB and built-in scanners) and the camera
  (`CameraScanner`, staying open for a shelf) both go through `resolveCountScan`:
  - a single adds 1;
  - a pack barcode adds the pack's units, whether or not the till sells the pack;
  - two matches put the code in the search box to tap the right one;
  - an unknown code or an item that keeps no stock says so.

  Each scan saves at once and shows "Bread: your count 4".
- **Typing.** Tapping an item opens a sheet with **Add** and **Set my count to**, a quantity field (whole numbers for
  items sold each) and "Your count now 3, after 5". Setting saves the difference (`entryToSet`), so other people's
  counts stay. A first count of zero is saved ("none here").
- **Writer** (`src/count/save.ts`). `saveCountEntry` writes one entry with the till's UUIDv7, the item's current round
  and the time, as its own transaction.
- **Upload.** `toUploadItems` gives each entry its own `device_ts`. When the front of the upload queue is entries, the
  connector sends up to 100 in one request (`countEntryRun`, `getCrudBatch`); a sale, refund or adjustment still
  travels as its own transaction. Flags and refusals on entries are stored in `sync_flags` with kind `count` and shown
  under More → Sync in plain words (`countFlagText`).
- **Blind counts.** `StockProvider` works out `hidden`: the items of an open blind count, when the person lacks
  `stock.adjust`. The Stock tab, the adjust sheet, the cart and the shortage sheet leave those levels out.
- **Pure and tested** (vitest, `tests/count.test.ts`):
  - `src/count/count.ts`: `countLines`, `countList`, `progress`, `entryToSet`, `entryText`, `countProblem`,
    `countTabOn`, `hiddenLevels`, `openCounts`;
  - `src/count/scan.ts`: `resolveCountScan`;
  - in `src/till/rights.ts`: `mayCount` and `seesBlindLevels`;
  - in `upload-items.ts`: `countEntryRun` and `flaggedCountEntries`.
- **Local schema.** `stock_counts`, `stock_count_items` and `stock_count_entries` are synced tables.
- **No new native module.** The camera is the slice 5/7 build's `expo-camera`; everything else runs through Metro.

Still to check on the emulator and tablet: light and dark, font scale 1.3, 360 × 640 dp, the tab with the flag on, two
tills counting one item, and camera scanning on the native build.

## Slice 11 as built (2026-12-14): exchanges

The rules are in [ADR 0026](0026-refunds-voids-and-ledgers.md) part 9 (Stage 5, slice 5; RET-04). These are the till's
decisions, within the decision above:

- **From the receipt.** A receipt gains **Exchange** next to Refund while the `TillExchange` flag is on (synced as
  `feature.till_exchange`). `exchangeBlock` hides or explains it:
  - the flag is off;
  - the sale is voided;
  - the sale is in another currency than the till's;
  - nothing is left to return.
- **Picking what comes back.** Exchange opens the refund screen with `?exchange=1`: the same lines, quantities, Damaged
  switches (RET-05) and the cashier's refund limit (EMP-05), plus a reason. A note says the cart will be cleared. After
  approval (a manager's PIN when the value returned is over the limit), `startExchange` clears the cart, keeps the
  plan in `ExchangeProvider` and goes to Sell.
- **Selling the new goods.** Sell shows a banner, "Exchange: USD 4.75 credit from R-0012", with **Cancel exchange**.
  The cashier adds the new goods as usual.
- **Paying.** Pay works out `planExchange(returned, due)`:
  - the credit is a locked first tender line (no remove button) of method **Exchange**;
  - the customer pays the rest in any method and currency, with change as usual;
  - when the new goods cost less, the **Pay back** card (`PayBackCard`, taken out of the refund screen and shared)
    asks how the rest is paid back, at the original sale's stored rates. Complete stays off until it is all given.
- **Saving.** `saveExchange` (`src/exchange/save.ts`):
  - checks the refund (`checkRefund`) and that the credit out equals the credit in (`creditsMatch`);
  - makes two UUIDv7 ids and two receipt numbers (refund first);
  - writes the refund (`insertRefund`, payout of kind `exchange` naming the sale) and the sale (`insertSale`, tender of
    kind `exchange` naming the refund) in **one** `writeTransaction`, so they upload together.

  `saveSale` and `saveRefund` now use the same `prepareSale`, `insertSale`, `checkRefund` and `insertRefund`.
- **Receipts.** The sale's receipt shows "Exchange credit from R-0012"; the refund's shows "Put towards R-0013". A sale paid with an exchange credit cannot be voided ("Refund it instead", `voidBlock` 'exchange'). The new
  flags (`exchange_unmatched`, `exchange_matched`, `exchange_mismatch`, `exchange_reused`, `void_of_exchange`) have
  plain words under More → Sync.
- **Pure and tested** (vitest, `tests/exchange.test.ts`, `tests/receipt.test.ts`, `tests/upload-items.test.ts`):
  `src/exchange/exchange.ts` (`exchangeBlock`, `planExchange`, `creditTender`, `withCredit`, `exchangeSteps`,
  `creditsMatch`) and `exchangeSplit` in `@pos/core`, which passes `test-vectors/exchanges.json`.
- **Local schema.** `sale_tenders.refund_id` (indexed) and `refund_payouts.exchange_sale_id`. The sync streams select
  every column, so no stream change is needed.
- **No new native module.** The Exchange icon is lucide's `ArrowLeftRight`; everything runs through Metro.

Still to check on the emulator and tablet, with `TillExchange` on: light and dark, font scale 1.3, 360 × 640 dp, a
dearer, a cheaper and an even exchange, one over the refund limit, and an exchange made offline and synced later.

## Slice 12 as built (2026-12-14): open tickets

The rules are in [ADR 0030](0030-open-tickets.md) (Stage 5, slice 6a; TKT-01 to TKT-03). These are the till's
decisions, within the decision above:

- **Behind a flag.** Everything shows only while `TillOpenTickets` is on (synced as `feature.till_open_tickets`) and
  no exchange is in progress.
- **Saving.** **Save ticket** is an outline button above Charge in the cart. `SaveTicketSheet` asks for an optional
  name ("Table 4"). A new ticket takes the next number from the till's `ticket_sequence`. `saveTicket`
  (`src/tickets/save.ts`) writes the ticket and its first version, or the next version with `based_on_id`, in one
  `writeTransaction`, then clears the cart. The cart's heading says "From Ticket 7 · Till 2" while a ticket is loaded.
- **The list.** A **Tickets** button with the open count sits on Sell. `TicketsSheet` is a full-screen sheet with
  chips for status, day (today, this week, all) and cashier (TKT-03), newest first. Each row shows the name and number,
  lines, total, who saved it and when, and the badges **Old** (over 24 hours), **Short** (not enough stock now),
  **Open on Till 2 since 14:02** and **Changed on two tills**.
- **Opening.** Picking a ticket while the cart has lines asks to save the cart as a ticket or clear it first. A ticket
  open on another till in the last 12 hours asks "Open anyway". `useLoadTicket` reprices it (`reopenTicket`), loads it
  into the cart and writes an `open` version. `TicketBanner` lists price changes, and for two tills offers
  "Use the version from Till 2".
- **Deleting.** A delete icon on each open row opens `DeleteTicketSheet`: a confirmation when no approval is needed
  (`deleteNeedsApproval`), otherwise a reason and, for a cashier without `sales.void`, the manager's PIN
  (`ApprovalStep`).
- **Paying.** `saveSale` writes a `paid` version naming the sale in the same `writeTransaction` as the sale.
- **Sync.** The version flags (kind `ticket` in `sync_flags`) and a sale flagged `ticket_closed` have plain words
  under More → Sync.
- **Pure and tested** (vitest, `tests/tickets.test.ts`, `tests/upload-items.test.ts`): `src/tickets/tickets.ts`
  (`parseSnapshot`, `ticketState`, `ticketTitle`, `filterTickets`, `isOld`, `reopenTicket`, `deleteNeedsApproval`).
- **Local schema.** `open_tickets` and `open_ticket_versions` in `src/db/schema.ts`, filled by two new Sync Streams.
- **No new native module.** The icons are lucide's `ClipboardList` and `Trash2`; everything runs through Metro.

Still to check on the emulator and tablet, with `TillOpenTickets` on: light and dark, font scale 1.3, 360 × 640 dp,
saving, reopening after a price change, deleting with and without approval, two tills changing one ticket, and a
ticket paid offline and synced later.

## Slice 13 as built (2026-12-14): merging and splitting open tickets

The rules are in [ADR 0030](0030-open-tickets.md) section 10 (Stage 5, slice 6b; TKT-02). These are the till's
decisions, within the decision above:

- **Behind a second flag.** Add, Split, Copy and the Merged chip show only while `TillTicketMerge` (synced as
  `feature.till_ticket_merge`) and `TillOpenTickets` are both on and no exchange is in progress. A merged ticket from
  another till still shows under Merged when the flag is off here.
- **Merging happens in the cart.** In `TicketsSheet`, an open ticket other than the cart's has an **Add to the cart**
  icon (lucide `ListPlus`) while the cart has items, and tapping one asks "Save them as a ticket", **"Add it to this
  cart"** or "Clear the cart". `useAddTicket` reprices it as opening would (`reopenTicket`), merges it with
  `mergeTickets` (`src/tickets/merge.ts`), writes an `open` version for it, and the banner says "Added Table 5. Save
  the ticket or charge to finish the merge." The cart's heading reads "From Table 4, with Table 5". Nothing is closed
  until **Save ticket** (`saveTicket` with `merged`) or **Charge** (`saveSale` with `mergedTickets`), which write the
  `merged` versions first in the same transaction. A cart that is not a ticket becomes the ticket it takes in.
- **Splitting.** **Split** sits beside **Save ticket** (both outline). `SplitTicketSheet` lists the cart's lines:
  an item sold each has − / + steppers from 0 to its quantity; a measured line or one with a fixed discount has a
  "Move all" chip. It shows both totals (`cartTotals`, so no money arithmetic here), says when a fixed cart discount
  stays behind, and takes an optional name. `splitOffTicket` writes the new ticket, its `split` version and the save of
  what is left in one transaction; the cart keeps the rest, now based on that save, ready to charge. `splitTicket` does
  the split in exact thousandths (`src/quantity.ts`).
- **The list.** A **Merged** status chip; rows say "Merged into Table 4" or "Split from Table 4"; warnings
  (`ticketState().warnings`, in words by `warningText`) show as amber pills on any row. A merged row whose lines are on
  no open ticket has **Copy to a new ticket** (lucide `Copy`).
- **Sync.** `open_ticket_versions.related_ticket_id` in the local schema and the stream; the flag `ticket_merge_stale`
  has plain words under More → Sync, and `ticket_closed` now says "paid, deleted or merged". A merge written in a sale's
  transaction keeps its own flags (`flaggedTicketVersions`), never the sale's.
- **Pure and tested** (vitest, `tests/ticket-merge.test.ts`, `tests/upload-items.test.ts`): `mergeTickets`,
  `splitTicket`, `ticketState` (merged, `mergedInto`, `splitFrom`, `warnings`), `linesLost`, `titleOf`,
  `warningText`.
- **No new native module.** Everything runs through Metro.

Still to check on the emulator and tablet, with both flags on: light and dark, font scale 1.3, 360 × 640 dp; adding a
ticket to the cart and saving, and charging; a merge refused for another price level or cart discount; splitting by
quantity and whole lines, then charging the rest; two tills merging the same ticket, and a ticket changed on one till
after another merged it (the warning and Copy).

## Slice 14 as built (2026-12-14): customers

The rules are in [ADR 0031](0031-customers-and-consent.md) (Stage 6, slice 1; CUS-01 to CUS-04, POS-07). These are the
till's decisions, within the decision above:

- **Behind a flag.** The Customer chip shows only while `TillCustomers` (synced as `feature.till_customers`) is on.
- **The chip.** Above the price level chips in the cart: "Customer" (lucide `UserRound`) with none attached, or
  "Rudo Chikwanha · Wholesale" (selected) with one. Tapping it opens `CustomerSheet`.
- **Find.** One field, "Name or mobile number". Digits (with spaces, + or brackets, at least 3) search the phone, typed
  the local 07… way or the international way; anything else searches the name, every word in any order. Archived and
  merged customers are not offered. Each result shows the phone and the level they buy at; tapping attaches.
- **Attach.** `cart.setCustomer` switches the cart to the customer's level (`customerLevel`: own, group's, else
  Retail) with no approval and reprices the lines, as a level change does. **Remove customer** goes back to Retail
  unless the cashier may change levels, when the level stays.
- **Quick-add.** "Add a customer" fills the name or the number from what was typed. Name, mobile number, optional TIN
  and VAT number, and two switches, each with the words to read out: **Keep their details** (needed to save) and
  **Send them messages** (off). `quickAdd` checks it as the server will; a number the till already knows says whose it
  is and offers **Use Rudo C** (or, for an archived customer, to restore them in the back office). `saveCustomer`
  writes the customer and both consents in one local transaction, then attaches them at Retail.
- **Attached.** Opening the sheet with a customer shows their name and level, phone, what they spent (`localSpend`,
  through `customerSpend` in `@pos/core`, from the sales this till holds), the number of sales and the last five, with
  **Remove customer** and **Change customer**.
- **The sale and the receipt.** `sales.customer_id` only. The receipt shows the name, the phone with all but the last
  four digits hidden (`maskPhone`), and "TIN … · VAT …" when they have them; a merged customer shows as the one they
  were merged into. The flag `customer_missing` has plain words under More → Sync.
- **Tickets.** The saved cart keeps `customerId`; opening a ticket brings the customer back. Adding a ticket for
  another customer is refused ("Table 5 is for another customer…"); a ticket with no customer takes the other's.
- **Sync.** Local `customers` (with `device_created_at` and `created_by_membership_id`, which only the till fills),
  `customer_groups`, insert-only `customer_consents`, and `sales.customer_id`. Consents are sent as true or false and
  carry the customer's device time.
- **Pure and tested** (vitest, `tests/customers.test.ts`, `receipt.test.ts`, `tickets.test.ts`,
  `ticket-merge.test.ts`, `upload-items.test.ts`): `parsePhone` (mirrors `PhoneNumber`), `maskPhone`,
  `searchCustomers`, `rootOf`, `customerIds`, `customerLevel`, `localSpend`, `quickAdd`, `mayMerge`.
- **No new native module.** `Switch` is React Native's own; everything runs through Metro.

Still to check on the emulator and tablet, with the flag on: light and dark, font scale 1.3, 360 × 640 dp; finding by
name and by number; quick-add with and without messages, and a number another customer has; attaching a customer with
a group level and charging; removing them as a cashier and as a manager; a ticket saved with a customer and reopened;
merging tickets for two customers; the receipt; two tills adding the same number offline.

## Slice 15 as built (2026-12-14): store credit and receipts on WhatsApp

The rules are in [ADR 0032](0032-store-credit-wallet-and-business-messages.md) (Stage 6, slice 2; WAL-01 to WAL-04,
NOT-01, NOT-05). These are the till's decisions, within the decision above:

- **Behind a flag.** Everything below except refunds to the wallet shows only while `TillWallet` (synced as
  `feature.till_wallet`) is on. Refunds to the wallet follow `RefundToWallet`, now on.
- **The balance.** `useWallet(customer, survivor)`: the synced `wallet_balances` plus this till's own wallet rows still
  waiting to upload (`WALLET_PENDING`: wallet change and tenders of its sales, wallet payouts of its refunds, the
  reverse for its voids), per currency, never converted (`tillWallet`, through `walletBalances` and `walletSpendable`
  in `@pos/core`). Zero balances are left out. "as of" is the last sync, or "not synced yet".
- **Pay.** With a customer attached, the Store credit method tile appears (when the owner has enabled it) as kind
  `wallet`, no reference. Under the tiles: "Store credit to spend: USD 5.00 · as of 10:42". The quick amount and a
  typed amount are capped at what may be spent ("Store credit has only USD 5.00 to spend."). The change card offers
  **Put the change on store credit**: `settle(…, restToWallet)` gives all the change still owed as one `wallet` change
  part instead of a cash suggestion; an X goes back to cash. Split change hides while it is on.
- **Refunds.** On the way to paying back, the part the wallet paid (`walletBack`: `refundToWallet` in `@pos/core`, less
  earlier refunds) is put in first as a wallet payout; the cashier may remove it. A wallet payout on a sale with no
  customer asks "Whose store credit?" with a name or number search; Complete waits for one, and `refunds.customer_id`
  carries them.
- **Customer sheet and receipt.** "Store credit: USD 5.00 · ZWG 10.50 · as of 10:42", or "No store credit", on the
  sheet; "Store credit: …" under the customer on the receipt (`walletText`).
- **Send on WhatsApp.** On a receipt with a customer who agreed to messages and has a number, the old "Send again"
  becomes **Send on WhatsApp**: the receipt's lines, total and store credit (`receiptMessage`) open in the shop's own
  WhatsApp (`waLink`, `Linking.openURL`), then an insert-only `business_messages` row is written with no number or
  text. It uploads with its own time, batched with count entries at the front of the queue. If WhatsApp cannot be
  opened, nothing is logged.
- **Flags.** `wallet_without_customer`, `wallet_overdrawn`, `wallet_customer_erased` and `wallet_not_returned` have
  plain words under More → Sync.
- **Pure and tested** (vitest, `tests/wallet.test.ts`, `payments.test.ts`, `settle.test.ts`, `refund.test.ts`,
  `receipt.test.ts`, `messages.test.ts`): `tillWallet`, `spendableIn`, `walletText`, `walletPendingParams`,
  `tillMethods` with a wallet, `settle` with change to the wallet, `walletBack`, the receipt's wallet line,
  `receiptMessage`, `waLink`, `mayMessage`, and the message row's upload time.
- **No new native module.** `Linking` is React Native's own; everything runs through Metro, so no new EAS build.

Still to check on the emulator and tablet, with the flag on and the Store credit method enabled: light and dark, font
scale 1.3, 360 × 640 dp; change to the wallet; paying part with store credit and the cap; two tills spending the same
credit offline (the second flagged); a refund of a wallet-paid sale; a refund to the wallet of a sale with no
customer; the balance on the sheet and the receipt; Send on WhatsApp with and without WhatsApp installed.

## Slice 16 as built (2026-12-14): selling on account

The rules are in [ADR 0033](0033-credit-book.md) (Stage 6, slice 3; CRD-01 to CRD-03, PAY-07). These are the till's
decisions, within the decision above:

- **Behind a flag.** Everything below shows only while `TillCredit` (synced as `feature.till_credit`) is on.
- **What is owed.** `useAccount(customer, survivor)`: the synced `account_balances` row in the customer's account
  currency plus this till's own account rows still waiting to upload (`ACCOUNT_PENDING`: account tenders of its
  sales, account payouts of its refunds, the reverse for its voids). `tillAccount` gives the balance, what can still
  go on account (`creditAvailable` in `@pos/core`, never below zero), and whether the customer is over the limit.
- **Pay.** The Account tile appears when the customer's credit is on and the cashier holds `credit.sell`, in the
  account currency only, kind `account`, no reference. Under the tiles: "Can still go on account: USD 25.00 · as of
  10:42". An amount beyond that (`accountCheck` gives `over_limit`) opens the manager's PIN step, listing only people
  with `credit.override`; once approved, "Over the limit, approved by …" shows and the approver is saved in
  `sales.credit_approved_by_membership_id`. Without an approver the cashier cannot add the tender; the server still
  keeps and flags any sale that arrives over the limit.
- **Sales row.** `saleInsert` builds the sales insert in one place, so the new column is tested with the rest.
- **Refunds.** On the way to paying back, the part the account paid (`accountBack`: `refundToAccount` in `@pos/core`,
  less earlier refunds) is put in first as a "Customer account" payout, then the wallet part; the cashier may remove
  either, and the server flags `account_not_returned`.
- **Customer sheet and receipt.** "Owed on account: USD 30.00 · limit USD 100.00 · as of 10:42", or "Credit turned
  off: no new sales on account.", on the sheet; "Owed on account", "In credit on account" or "Account settled" under
  the customer on the receipt and in the WhatsApp receipt (`accountLine`).
- **Flags.** The six `account_*` sale flags and `account_not_returned` have plain words under More → Sync.
- **Not on the till yet.** Taking a payment against the account: it needs an uploaded payments table and a cash
  movement, so it comes with shifts (Stage 6, slice 4). Payments are recorded in the back office meanwhile.
- **Pure and tested** (vitest, `tests/credit.test.ts`, `receipt.test.ts`, `messages.test.ts`): `tillAccount`,
  `accountCheck`, `accountPendingParams`, `maySellOnAccount`, `mayApproveCreditLimit`, `tillMethods` with an account,
  `accountBack`, `saleInsert`, the receipt's account line and the flag labels. `tests/credit-sql.test.ts` runs
  `ACCOUNT_PENDING` on Node's SQLite (`node:sqlite`, no new dependency). The Pay screen is checked on the emulator.
- **No new native module.** Everything runs through Metro, so no new EAS build.

Still to check on the emulator and tablet, with the flag on and a customer with credit: light and dark, font scale
1.3, 360 × 640 dp; a sale on account; one over the limit with and without a manager's PIN; a cashier whose role lacks
`credit.sell`; two tills selling on account offline (the second flagged over the limit); a refund of an account sale;
the balance on the sheet, the receipt and Send on WhatsApp.

## Slice 17 as built (2026-12-14): shifts, cash-up and account payments

The rules are in [ADR 0034](0034-shifts-and-cash-up.md) (Stage 6, slice 4; SHF-01, SHF-02, SHF-04 to SHF-10,
CRD-03, RET-06). These are the till's decisions, within the decision above:

- **Behind a flag.** Shift and cash, the Sell banner and the shift void rule show only while `TillShifts` (synced as
  `feature.till_shifts`) is on. "Take a payment" shows while `TillCredit` is on.
- **The open shift.** `OPEN_SHIFT`: this till's newest shift with no `close` or `office_close` count. A sale, refund,
  void or account payment takes it in its own INSERT (`OPEN_SHIFT_ID` subselect), so nothing can land in a shift
  that just closed.
- **Shift and cash** (More → Shift and cash, `src/app/shift.tsx`). One screen with steps:
  - **Open.** Count the float by note and coin per currency (`cashCurrencies`: the business's notes, or the
    defaults, cut to its smallest cash), whole numbers only, or one loose amount.
  - **Count and close.** A mid-shift count, or the close. The close is blind unless the person has
    `shifts.see_expected`. Over a currency's threshold (`closeCheck`, a missing threshold counts as zero) it asks a
    manager with `approvals.give` for their PIN and a reason (`ApprovalStep`).
  - **Cash.** Pay in, pay out (with a reason code and a note for Other), drop, and no-sale. A cashier without the
    right gets the PIN step, listing only people with both that right and `approvals.give`.
  - **Summary.** Per currency the float, expected, counted and difference, then Send on WhatsApp (wa.me with no
    number, `shiftMessage`).
- **Banner.** `ShiftBanner` on Sell: "No shift is open. Open one before you sell.", or, after 24 hours (`isStale`),
  "This shift has been open since … Count the drawer and close it."
- **Voids.** `voidBlock` with the sale's and the open shift's ids: a sale from another shift is blocked
  (`other_shift`). Sales made before shifts keep the same-day rule.
- **Expected cash** (`SHIFT_MOVEMENTS`, `expectedOf`): float plus cash tenders, less cash change, less cash refunds,
  a void's cash reversed, pay-ins, less pay-outs and drops, plus cash account payments. All in each currency, with
  `cashExpected` from `@pos/core`. The close stores it as `expected` when the person saw it, so the server can flag
  `expected_differs`.
- **Account payments** (`AccountPaymentCard` on the customer sheet, `src/credit/payment.ts`). For anyone with
  `credit.sell` and a customer whose credit was set up:
  - pick the method (cash or any electronic method the till takes), the currency, the amount, and the reference when
    the method asks for one;
  - `paymentAmounts` converts it once at today's rate into the account currency and keeps both rates;
  - `saveAccountPayment` writes one row.

  `ACCOUNT_PENDING` credits it until the server's copy (no customer, with a `created_at`) comes back.
- **Upload.** `shifts`, `shift_counts` and `cash_events` send their own `device_created_at`, and `account_payments`
  its `occurred_at`. `expected` goes up as JSON, `loose` as true or false.
- **Writes.** `openShift`, `saveCount`, `saveCashEvent` and `saveAccountPayment` each write in one transaction, with
  UUIDv7 ids made on the phone. Each screen catches a failed save and shows it; nothing is left unhandled.
- **Pure and tested** (vitest): `tests/shift.test.ts` (currencies, lines, float, counted, expected, the close check,
  the rights, stale, the void rule, the message), `tests/account-payment.test.ts`, `upload-items.test.ts`,
  `refund.test.ts`. `tests/shift-sql.test.ts` and `tests/credit-sql.test.ts` run every shift query and write, the
  shift subselect in the sale, void and payment inserts, and the waiting payments on `node:sqlite`.
- **No new native module.** Everything runs through Metro, so there is no new EAS build for the code. A new build is
  still needed to put it on a tablet.

Still to check on the emulator and tablet, with `TillShifts` and `TillCredit` on, in light and dark, at font scale
1.3 and 360 × 640 dp:

- open with a float in USD and ZiG;
- a sale, a cash refund and a void in the shift;
- a void of a sale from the last shift (blocked);
- pay in and pay out, by a cashier with a manager's PIN;
- a drop and a no-sale;
- a blind close under the threshold;
- a close over the threshold, with and without a manager;
- the WhatsApp summary;
- the banner after a day;
- an office close reaching the till;
- a cash payment on account in ZiG to a USD account, and its expected cash;
- an EcoCash payment with a reference.

## Slice 18 as built (2026-12-15): expenses paid from the till

The rules are in [ADR 0035](0035-expenses-and-simple-profit.md) (Stage 6, slice 5; SHF-03, EXP-01). These are the
till's decisions, within the decision above:

- **Behind a flag.** The two new reasons show only while `TillExpenses` (synced as `feature.till_expenses`) is on.
  They sit inside Shift and cash, so `TillShifts` must be on too.
- **Pay out** (More → Shift and cash, `src/components/CashForm.tsx`, moved out of `shift.tsx` unchanged otherwise).
  "Expense" and "Stock bought" come first in the reasons. "Expense" asks "What was it for?" with the seven categories
  as chips; one must be chosen, and "Other" needs a note. "Stock bought" says it is not counted as an expense and
  that the stock must still be received in the back office. Pay in never offers either.
- **Who may.** As before: `cash.pay_in_out`, or a manager's PIN.
- **One row.** `cashEntry` checks what was typed and gives the row to save, with the category and the rate in force
  for an expense only. The amount leaves the expected cash once, like any pay-out. With no rate on the till for that
  currency the expense is still saved, and the server uses its own rate and flags it.
- **Columns.** `cash_events.expense_category` and `rate`, in the local schema and the sync config.
- **Pure and tested** (vitest): `tests/shift.test.ts` (the reasons with the flag on and off, the category, the note,
  the rate, the amount) and `tests/shift-sql.test.ts` (the row and the expected cash, on `node:sqlite`).
- **No new native module.** Everything runs through Metro.

Still to check on the emulator and tablet, with `TillShifts` and `TillExpenses` on, in light and dark, at font scale
1.3 and 360 × 640 dp:

- an expense in USD and in ZiG, and the expected cash after each;
- an expense by a cashier with a manager's PIN;
- "Other" without a note, and no category chosen;
- stock bought with till cash;
- an expense made offline that uploads later, and appears under Insights ▸ Expenses.

## Slice 19 as built (2026-12-16): signing a till out, and a retired till

DEV-02. Until now a till could not leave a business, and one retired in the back office looked offline and went on
selling sales that could never upload.

- **Sign out this till** (More, its own card, apart from Lock). It needs a connection, nothing in the upload queue
  (every kind of record, not only sales), no open shift, and the PIN of someone with `devices.manage`. The till checks
  the PIN, then `POST /api/v1/devices/{device}/deactivate` checks it again and writes `device.deactivated`.
- **Clearing.** The local database with the upload queue, features and receipt counter, the tile pictures and the token
  go. The server address and the database key stay. The app then starts again at Register, so no cart or name of the old
  business stays in memory. A mark in the secure store lets an interrupted clear finish at the next start.
- **A lost answer.** The till is marked `leaving` before the server is asked. With no answer it shows "Finishing
  sign-out" and does not sell, also after a restart. Try again asks `GET /api/v1/device`: refused means the server did
  retire it, so it clears; accepted means it did not, so the till goes back to normal. An answer of 4xx, such as a wrong
  PIN, changes nothing.
- **Retired in the back office.** A 401 problem document from our API stops the till and shows "This till was retired". A
  bare 401 from a proxy does not. The till hears of it at its next upload, unlock or sync token (10 minutes at most while
  online). Offline it cannot know, and goes on selling.
  - Nothing unsent: "Register again" clears it.
  - Something unsent: it says how much and clears nothing. Someone with `devices.manage` signs in with phone, password
    and code. `POST /api/v1/devices/{device}/recover` gives a one-hour token that can only upload, and is audited as
    `device.recovery_started`. The till sends the queue; sales, refunds and voids are flagged `device_retired`. The
    device stays retired and takes no place in the plan.
- **Nobody has a PIN.** Unlock says so and points to Settings > Employees, instead of waiting for ever. The way out is to
  deactivate the till in the back office and tap "Check again". There is no way past the PIN on the till itself.
- **Server address.** Register starts with the last address used, then `EXPO_PUBLIC_API_URL`, then
  `http://10.0.2.2:8000` in development only.
- **Pure and tested** (vitest): `tests/leave.test.ts`, every order of events. Pest: `RetiredDeviceUploadTest`.
- **No new native module and no migration.**

| Question | Answer |
| --- | --- |
| What happens offline? | Sign-out is refused and says why. A retired till does not know it yet. |
| What if sync is days late? | The sales arrive with their own times and shift, flagged. The profit page can change for those days. |
| What if two people act at once? | Retired in the office during a sign-out: the till finds its token refused and clears, as nothing was unsent. |

**Rollback.** Ship the previous till code; no data changes shape. A till already signed out registers again as usual. A
till showing "Finishing sign-out" or "retired" goes back to looking offline on the old code, and its unsent records stay
on it. To stop recovery alone, remove the `devices.recover` route; sales already flagged keep the reason
`device_retired`, so keep that case in `SaleFlagReason` and `ReversalFlagReason`.

Still to check on the emulator and tablet: every screen above in light and dark, at font scale 1.3 and 360 x 640 dp; a
sign-out with the API stopped after the PIN; unsent sales sent from a retired till.

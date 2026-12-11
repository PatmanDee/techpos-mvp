# 0027. Stock levels and adjustments

- Status: Accepted. Part 2a (server and back office) and part 2b (the till) are built and tests
  pass (Stage 5, slices 2a and 2b). The till part is still to be checked on the emulator.
- Date: 2026-12-11
- Refines: [ADR 0026](0026-refunds-voids-and-ledgers.md) (the stock ledger), [ADR 0004](0004-identifiers-and-append-only-records.md)
  (a correction is a reversing row), [ADR 0006](0006-sync-and-conflicts.md) (movements add up, never reject),
  [ADR 0020](0020-units-packs-open-prices-tiles-and-images.md) (stock in the base unit), [ADR 0024](0024-back-office-design-navigation-and-lists.md)
  (lists, navigation, the bell), [ADR 0016](0016-plans-modules-and-licences.md) (the Inventory module)
- Spec: 6.6.1; INV-01, INV-02, INV-03, INV-05, INV-06, INV-07 (part), INV-08; LOC-03; EMP-05; LPV-03; POS-09 (2b)
- Code: `apps/platform/app/Domain/Stock/`, `app/Domain/Money/StockValue.php`, `app/Policies/StockPolicy.php`,
  `app/Http/Controllers/Business/{StockLevelController,StockAdjustmentController}.php`,
  `app/Console/Commands/RebuildStockLevels.php`, the migration
  `2026_12_17_000001_create_stock_levels_and_adjustments.php`; `resources/js/pages/business/stock/`;
  `test-vectors/stock-values.json`

## Context

Slice 1 wrote a stock movement for every sale, refund and void, but nobody could see them, and
nothing else could change stock. Owners need to see what they hold in each shop, write off what
is damaged, expired, stolen or used, and load their opening stock before stock takes exist. Stock
takes and goods received (later slices) post into the same ledger.

## Decision

### 1. Levels are a running total of the ledger

`stock_levels` holds one row per business, shop and variant: the quantity in base units and the
time of the last movement. It is not a ledger, so it is updated, but only by one function:

- `StockLedger::move()` writes the movement and adds its quantity to the level in the same
  transaction, with `INSERT … ON CONFLICT DO UPDATE SET quantity = quantity + excluded.quantity`.
  Two writes at once cannot lose an update. A movement already written (same source line) changes
  nothing, so repeated uploads and re-checks stay idempotent.
- `php artisan stock:rebuild-levels` rebuilds every level from the movements, business by
  business. A test checks that each level equals the sum of its movements. The migration builds
  the levels for movements written by slice 1.
- Sales, refunds and voids (slice 1) now go through `StockLedger::move()` too.
- `StockLedger::move()` turns the movement's time into UTC before writing it. Laravel writes a
  time without its offset, so a till time such as 09:00+02:00 would otherwise be stored as
  09:00 UTC. For the same reason, the date filters on the stock pages give the query UTC times.

`stock_levels` has row-level security; it goes to tills in 2b, own shop only, with no cost.

### 2. What a movement now carries

`stock_movements` gains (expand only):

- `membership_id`: who moved it (the cashier for sales and refunds, the approver or cashier for
  voids, the person for adjustments), for "filter by person" (INV-08). Null on slice 1 rows.
- `unit_cost_minor`: the unit cost in the base currency at the time, set by adjustments now and by
  goods received later. Null for sales, refunds and voids until weighted average cost arrives.
  Since Stage 5 slice 3 ([ADR 0028](0028-suppliers-goods-received-and-weighted-average-cost.md))
  goods received set it, and sales, refunds and voids record the variant's cost when they arrive.
- `adjustment` as a source type. The movement's `reason` is the adjustment's reason code.

### 3. Adjustments (INV-03)

`stock_adjustments` and `stock_adjustment_lines` are append-only with row-level security.

- An adjustment holds the shop, the device (null from the back office), the person, who approved
  it (2b), the reason, a note and the time.
- A line holds the variant, the signed change in base units, the counted quantity for a "set to",
  and the unit cost at the time.
- **Reasons:** opening stock, damaged, expired, theft, own use, correction, other. "Opening
  stock" is not in the spec's list; it is added so owners can load starting quantities before
  stock takes exist (owner's choice).
  - Damaged, expired, theft and own use only take stock out.
  - Opening stock and correction may set the count, add or remove. Other may add or remove.
  - A note is required for "other".
- **"Set to" is back office only.** The server reads the level with a row lock and stores the
  difference, so a sale arriving at the same moment is not cancelled out. A till (2b) only adds or
  removes: an offline till cannot know what other tills sold, which is what stock takes solve
  (CNT-05).
- A line is refused for an archived variant, one that does not track stock, a quantity that is
  not above zero (or not whole for items sold each), and the same variant twice. At most 200
  lines.
- The form sends its own id (UUIDv7); sending it again saves nothing twice.
- Every adjustment writes one `stock.adjusted` audit entry (shop, reason, number of lines), shown
  under Stock in Activity. No cost amounts go in the sentence.
- `stock.adjust` (EMP-05) is needed, with the Inventory module. Owners and managers have it.
  A value limit per role waits for owner alerts (LPV-01).

### 4. Tracking and low stock (INV-05, INV-06)

`product_variants` gains `track_stock` (default on; off for services) and `low_stock_at`
(nullable, base units, one level for every shop: owner's choice).

- **Below zero:** a level under 0. Always reported.
- **Low:** `low_stock_at` is set and the level is at or below it.
- **Out:** a level of 0, or no movement in the shop yet.
- The bell shows "below zero" and "low" notices to people who may see stock; the Stock levels
  link carries a badge counting items low or below zero. Worked out when asked, nothing stored
  (ADR 0024). WhatsApp alerts come with Stage 8.
- Once a variant has a movement, its unit can no longer change (ADR 0020).

### 5. Valuation (INV-07, in part)

`StockValue` in the money kernel, with `test-vectors/stock-values.json` (server only: costs
never go to tills):

- `of(quantity, unit cost)`: quantity × cost, rounded half up once.
- `total(lines)`: the exact sum of every line, rounded once (an adjustment's value).
- `onHand(lines)`: the same, counting only quantities above zero (the stock value figure).

The unit cost is the variant's stored cost, which goods received now keep at weighted average cost
(ADR 0028).
A variant without a cost is "cost unknown", never zero, and the figure says how many items it
covers. Values are shown only with `costs.view`.

### 6. Back office (ADR 0024)

A Stock group under MANAGE, with the Inventory module: **Stock levels · Adjust stock ·
Adjustments**.

- **Stock levels:** one shop or all shops together (LOC-03); search, category, and low / out /
  below zero; on hand, unit, low-stock level, last movement and value; figures for items tracked,
  low, out and below zero, with stock value as a deferred prop. 50 to a page, sorted on the server.
- **An item's stock (INV-08):** its level in each shop, and its movements filtered by shop, type,
  person and dates (days in Harare), 25 to a page.
- **Adjust stock:** shop, reason and note, then lines found by name, SKU or barcode. Review shows
  each line's level now and after, and the value to people who may see costs; Save writes it.
- **Adjustments:** the list, filtered by shop and reason, and one adjustment's lines.
- **Product form:** "Track stock" and "Low stock at" per variant.
- Viewing stock needs any of `stock.adjust`, `stock.count`, `stock.receive`,
  `catalogue.manage` or `reports.view`, with the Inventory module.

### 7. Offline, late sync, two devices

- **Offline:** back-office adjustments are online. Tills read levels and adjust offline (part 8).
- **Late sync:** levels are sums, so a sale arriving days late lands in the right total; history
  is ordered by when it happened. A "set to" in the back office counts only what the server has
  then; a late sale moves the level afterwards, as it would on paper.
- **Two devices:** movements add up and the level update is one atomic statement, so nothing is
  lost. Two tills selling the last 3 units both sync, the level shows −3 and the bell reports it
  (spec acceptance "offline stock integrity").

### 8. Part 2b (the till), built 2026-12-11

- **Levels on the till.** PowerSync streams `stock_levels`, `stock_adjustments` and
  `stock_adjustment_lines` for the till's own shop only (lines through an `IN` subquery on their
  adjustment). `unit_cost_minor` never leaves the server. `product_variants` now carries
  `track_stock` and `low_stock_at`. The till shows the synced level less its own waiting rows
  (sales, restocked refunds and voids not yet received, adjustments not yet created on the
  server), labelled "as of last sync". PowerSync applies a download only once it covers this
  till's uploads, so nothing is counted twice.
- **Selling below zero (POS-09).** `businesses.negative_stock` is `allow`, `warn` (default) or
  `block`, set by the owner on Business details (audited as `business.negative_stock`) and synced.
  The till checks the cart against its levels before Complete sale: warn shows the short items and
  lets the cashier go on; block stops the sale with no override, and a manager adds stock on the
  Stock tab first. Before the till's first sync, no check is made. The server never refuses a
  completed sale: in block mode, a sale that leaves an item below zero in its shop is flagged
  `stock_below_zero`, with the items and levels.
- **Stock tab.** Behind the `TillStock` Pennant flag (off by default) and the Inventory module;
  `GET /api/v1/device` sends `features.till_stock` and `modules.inventory`. Search, barcode
  lookup and status filters; each item shows its level, "low at" and recent adjustments. Add or
  remove only (no "set to"); one item per adjustment. Add offers opening, correction and other;
  remove offers damaged, expired, theft, own use, correction and other; "other" needs a note.
  People without `stock.adjust` need a manager's PIN from someone with `stock.adjust` and
  `approvals.give`, checked offline like refunds.
- **Upload.** The adjustment and its line upload through sync (priority 0), idempotent by the
  till's UUIDv7, and go through `AdjustStock::fromTill` and `StockLedger`, with `device_id`,
  `membership_id`, `approved_by_membership_id` and the till's time as `occurred_at`. A line
  without its adjustment is refused (`unknown_adjustment`); a quantity that is not a decimal
  string is refused by validation. Everything else is accepted and flagged in
  `stock_adjustment_flags` (append-only, row-level security), one row per reason:
  `archived_item` (still moves), `unknown_item` and `not_tracked` (no movement),
  `invalid_quantity` (zero, which does not move, or a fraction for a whole-number unit, which does),
  `reason_mismatch`, `note_missing`, `shop_archived`, `unknown_person` and `approval_missing`.
  The till shows the flags under Sync; the back office marks the adjustment "Needs attention"
  and lists the reasons on it.
- **Offline:** the tab, levels, PIN approval and saving all work offline; the adjustment waits in
  the upload queue and counts in the till's level at once.
- **Late sync:** movements are sums dated by the till's time, so an adjustment days late lands in
  the right total and the right place in history; the person and approver are checked as they
  are on the server when it arrives (a removed person is flagged, not refused).
- **Two tills:** both adjustments move the level; nothing is lost and neither is refused. Each
  till sees the other's once both have synced.

## Consequences

- Stock on hand is read from one table; reports and the till use it.
- `stock_levels` can always be rebuilt from the ledger, so it is never the source of truth.
- Damaged or quarantine stock as its own place (RET-05), reserved stock (INV-04) and a value limit
  for adjustments are not built yet.
- Block mode cannot stop two offline tills selling the same last units; the server flags the sale
  instead. Camera scanning on the Stock tab is not built yet (search and keyboard-wedge scanners
  work).

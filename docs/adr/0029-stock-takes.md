# 0029. Stock takes

- Status: Accepted. Part 4a (server and back office) is built and tests pass (Stage 5, slice 4a).
  Not yet tried in the browser with real items: the dev business has no items that track stock.
  Part 4b (counting on the till) is built and tests pass (Stage 5, slice 4b); not yet checked on the emulator or
  tablet.
- Date: 2026-12-13
- Refines: [ADR 0027](0027-stock-levels-and-adjustments.md) (the ledger and `StockValue`),
  [ADR 0028](0028-suppliers-goods-received-and-weighted-average-cost.md) (weighted average cost, `supplier_items`),
  [ADR 0004](0004-identifiers-and-append-only-records.md) (append-only, reversing rows), [ADR 0006](0006-sync-and-conflicts.md)
  (entries add up, never refused), [ADR 0024](0024-back-office-design-navigation-and-lists.md) (lists, the Stock group)
- Spec: 6.6.3; CNT-01 to CNT-08; INV-07; EMP-05; LPV-03
- Code: `apps/platform/app/Domain/Stock/{Actions/RunStockCount,StockCountReport,CountRow,CountKind,CountStatus}.php`,
  `app/Domain/Stock/Models/StockCount*.php`, `StockLedger::levelsAsOf()`, `app/Domain/Money/{StockValue,StockVariances}.php`,
  `app/Http/Controllers/Business/StockCountController.php`, `app/Policies/StockPolicy.php`, the migration
  `2026_12_20_000001_create_stock_counts.php`; `resources/js/pages/business/stock/counts/`,
  `resources/js/components/stock/{count-item-lookup.tsx,count-status.ts}`; `test-vectors/stock-variances.json`;
  part 4b: `app/Domain/Stock/{CountEntryFlag,Data/TillCountEntryData}.php`, `RunStockCount::fromTill`,
  `app/Features/TillStockCount.php`, `infra/powersync/sync-config.yaml`; the till's `src/count/`,
  `src/app/(till)/count.tsx`

## Context

Stock could be set only by adjustments, one line at a time. Shops need to count what is on the shelves, often with two
people at once, without closing: sales go on. The owner wants to see what is missing and what it cost, have doubtful
items counted again, and correct the stock in one step. Counting on the till, offline, follows in part 4b, so the tables
must take till entries without a breaking change.

## Decision

### 1. When each item was expected (CNT-05)

The expected quantity is not copied when a count starts. For each item it is the ledger **as of the moment the item was
counted**: the sum of the shop's movements for the item with `occurred_at` at or before its `counted_at`
(`StockLedger::levelsAsOf`, one query per 500 items, with a new index on
`stock_movements (business_id, store_id, variant_id, occurred_at)`).

- Sales, deliveries and adjustments made while counting land on the right side of the count. A sale made offline before
  the count that syncs later still counts as before it, because movements are dated by when they happened.
- An item's `counted_at` is the time of the last entry in its current round.
- Posting writes `counted − expected` as a movement dated `counted_at`, so the level afterwards is the count plus
  everything that moved since.
- The one gap: a till offline from before `counted_at` that syncs **after** posting brings a sale the correction already
  covered. Review names the shop's active tills whose last sync is earlier than the latest `counted_at`, so the manager
  can have them synced first. Nothing blocks posting.

### 2. Tables

All four have `business_id`, `BelongsToBusiness`, forced row-level security and composite foreign keys on
`(business_id, …)`. Primary keys are UUIDv7.

- `stock_counts`: a workflow record, so it is updated. Its number (CNT-000001, one sequence per business under an
  advisory lock), shop, kind, scope (JSON: category, supplier and item ids, and the cycle size), blind, the recount
  thresholds (base units, and base currency minor units), note, status, and who and when for each step. The form makes
  its id, so saving twice saves once.
- `stock_count_items`: the list to count, fixed when the count starts. Each has its round (1, then one more for each
  recount) and whether it was added while counting. Updated until the count is posted.
- `stock_count_entries`: **append-only** (trigger and `AppendOnly`). One row per scan or typed amount: the item, the
  round, a signed quantity in base units, who counted, the device (null from the back office), when, and a `flag` set
  on insert only. The page makes the id, so sending it again saves nothing.
- `stock_count_lines`: **append-only**. Written once when the count is posted: the item, its round, `counted_at`,
  expected, counted, variance, the unit cost then and the variance's value. Its id is the movement's source line.

Movements use `source_type = 'stock_count'` and `reason = 'count_correction'`.

### 3. States

```
draft ──Start──▶ counting ──Finish counting──▶ review ──Post──▶ posted
  │                 ▲                            │
  │                 └──Recount / Count more──────┘
  └──────────── Cancel (from draft, counting or review) ──▶ cancelled
```

- **Draft:** the shop, scope, blind setting, thresholds and note can be changed; nobody counts.
- **Start** fixes the items (CNT-01):
  - **Full:** every active item that keeps stock.
  - **Partial:** the items of the chosen categories, the chosen suppliers (through `supplier_items`) and the chosen
    items.
  - **Cycle:** the N items in the shop that have gone longest without a posted count, never counted first, optionally
    within chosen categories (N defaults to 20, at most 200; owner's choice). Scheduled cycle counts are CNT-09 (P2).
  - Start is refused when no item matches, or when an item is already in another count in the same shop that is counting
    or in review: two counts would each correct it. Starts in one shop take turns under an advisory lock.
- **Recount (CNT-07)** moves the chosen items to their next round and the count back to counting; earlier rounds no
  longer count for them. **Count more** reopens the count without a new round.
- **Post (CNT-08)** runs in one transaction with the count row locked; posting twice posts once. Items not counted are
  **left as they are** (owner's choice), including on a full count.
- **Cancel** moves no stock. Posted and cancelled counts never change again; a later mistake needs an adjustment or
  another count.

### 4. Counting by several people (CNT-02, CNT-03)

Entries **add up**, across people and devices, within the item's current round (owner's choice). Each person counts
their own area (shelf, storeroom) and each scan adds 1. "Your count" on the page can be changed: the page saves the
difference as a new entry, so other people's counts stay. An item's total in its round can never go below zero. Zero is
a valid count ("none here"). Whole numbers only for items sold each.

An item counted outside the scope is added to the count, unless another open count in the shop holds it. Entries are
taken only while the count is counting; in 4b a till's late entry will be stored and flagged instead.

The counting page looks up items by name, SKU or barcode. A keyboard-wedge or USB scanner types the code and presses
Enter: an exact SKU or barcode adds 1 at once. The page refreshes the list every 10 seconds, so everyone sees the others'
counts. Camera scanning comes with the till (4b).

### 5. Blind counts (CNT-04)

On a blind count, nobody sees expected quantities or differences while counting. In review, people who may adjust stock
see them; others still do not. A blind count does not hide the Stock levels page: a person who may also receive stock
can still see levels there. Owners who want strict blindness give counters a role with only "Count stock".

### 6. Values (CNT-06): a new money rule

- A line's value is `StockValue::of(variance, unit cost)` at the item's cost (its weighted average cost, ADR 0028) when
  posted, in the base currency. A correction at the average cost leaves the average unchanged, so
  `WeightedAverageCost` is not touched.
- `StockValue::variances(lines)` returns gains, losses and the net (`StockVariances`), each the exact sum of its lines
  rounded once, so the net may differ from gains plus losses by a cent. Pinned by the server-only
  `test-vectors/stock-variances.json`.
- Total shrinkage is the net when it is below zero; above zero the page says "net gain".
- Items with no cost are "cost unknown", never zero; the page says how many are left out.
- Values show only with `costs.view`.

### 7. Recount thresholds (CNT-07)

A count may have a quantity threshold (base units) and a value threshold (base currency). An item whose difference is
larger than either is marked "Over the limit" in review; the manager can select those items, or any others, and ask for
a recount. Posting is not blocked by items over the limit.

### 8. Permissions and module

Everything is in the Inventory module.

- **`stock.count`:** set up and change drafts, start, count, finish counting, cancel a draft. The Stock clerk role has
  it.
- **`stock.adjust`:** see differences in review, ask for recounts, count more, post, and cancel a started count. Owners
  and managers have it.
- The list and each count are open to everyone who may see stock (ADR 0027).

No Pennant flag: the back-office feature is complete on its own, as slices 2a and 3 were. Counting on the till (4b) will
go behind its own flag.

### 9. Audit (LPV-03)

`stock.count_created`, `count_updated`, `count_started` (with the number of items), `count_finished`, `count_reopened`,
`count_recount` (with the number of items), `count_cancelled` and `stock.counted` (items counted and changed). Shown
under Stock in Activity with the count's number and shop, never amounts. Single entries are not audited; the entries
table is their record.

### 10. Back office (ADR 0024)

The Stock group gains **Stock counts**.

- **List:** filter by shop and status; number, shop, kind (and "Blind"), status, items counted out of the total, when
  and who; 25 to a page.
- **New count / Change:** shop, a choice of full, partial or cycle with a line explaining each; categories and suppliers
  as tick lists; items found by name, SKU or barcode; cycle size; blind; recount thresholds; note.
- **One count:**
  - Draft: Start counting, Change, Cancel.
  - Counting: scan or find an item, type how many, "Your count" with a pencil to change it, progress, Finish counting.
  - Review: unsynced-tills warning, figures for found, missing and shrinkage, a table with expected, counted,
    difference and value, "Over the limit" badges, tick boxes for recounts, Post, Count more and Cancel.
  - Posted: the stored results; items not counted say "Not counted, left as it was".
  - The table filters by all, not counted, counted, with a difference and over the limit, and finds by name or SKU.
- Each item's movements show "Stock count" as a type, with a link to the count.

### 11. Offline, late sync, two devices

- **Offline:** back-office counting is online. Tills keep selling while a count runs.
- **Late sync:** expected quantities come from movements dated when they happened, so a late sale lands on the right side
  of the count. After posting, nothing is recomputed (section 1).
- **Two devices:** entries add up and are never overwritten. Two people saving the same entry id save it once. Two counts
  cannot hold the same item in one shop.

### 12. Part 4b (the till), built 2026-12-13

No schema change: the entries table already had `device_id` and `flag`, and `flag` has no check constraint.

- **Streams.** Tills get their own shop's counts that are counting or in review (`stock_counts`: number, kind, blind,
  status, note, started and finished), their items (variant, round, added, recount asked) and their entries. Expected
  quantities exist only on the server (worked out by `StockCountReport`, stored in `stock_count_lines`, which is not
  synced), and the thresholds and costs stay there too, so blind counts stay blind. The streams filter with
  `(status = 'counting' OR status = 'review')`: PowerSync documents `OR` and nested `IN (SELECT …)`, not a literal
  `IN` list.
  - **Entries come back to the till.** The brief named only counts and items. But PowerSync removes a till's own rows
    that its download does not hold, so without the entries stream "your count" would go back to zero after every
    upload. Entries hold only counted amounts, which the back office's counting page already shows on a blind count.
  - A posted or cancelled count leaves the till.
- **Upload.** `stock_count_entries` is a sync table (priority 0, append-only, PUT only). Each entry goes through
  `RunStockCount::fromTill`, idempotent by the till's UUIDv7, with `device_id`, `membership_id` (null when the business
  does not know the person) and the item's `device_ts` as `occurred_at`, so the item is counted as of when it was
  counted (section 1). It locks the count row, as `record()` does.
- **Never refused, flagged instead.** An entry that cannot count is stored with a flag set on insert, the count ignores
  it, and the flag goes back to the till:

  | Flag | When |
  |---|---|
  | `late` | the count is posted |
  | `cancelled` | the count is cancelled |
  | `old_round` | a recount moved the item to a later round |
  | `other_shop` | the count is another shop's than the device's |
  | `unknown_item` | the item is not on the count and is archived or not the business's |
  | `not_tracked` | the item is not on the count and keeps no stock |
  | `other_count` | the item is not on the count and another open count in the shop holds it |
  | `invalid_quantity` | a fraction of an item sold each |
  | `below_zero` | it would take the round's total below zero |
  | `not_started` | the count is a draft; a defect, since tills never see drafts |
  | `unknown_round` | a round the item has not reached; a defect |

  - An item not on the count that may be counted is added to it, as in the back office.
  - An item already on the count still counts if it was archived since.
- **Unknown count: refused (`unknown_count`).** An entry for a count the business does not have, including another
  business's (row-level security hides it), is refused and logged with its payload in `sync_upload_items`. A till only
  counts in counts the server sent it, so this can only be a client defect, and the foreign key leaves nothing to store
  the entry against. The till shows it under Sync.
- **An entry arriving in review counts** (owner's choice). It was counted while the count was counting, on a till that
  was offline, and the manager has not posted yet. Review totals update. The back office still refuses its own entries
  in review.
- **Permission.** Counting on the till needs `stock.count`. There is no manager's PIN for it, because a PIN for each
  scan would be no check at all (owner's choice). The Count tab is hidden from people without it. On the server, an
  entry from someone whose role lost `stock.count` while the till was offline is checked as it arrives (ADR 0006) and
  still counts: the shelf was counted.
- **Pennant flag** `TillStockCount`, off by default, sent as `features.till_stock_count` on `GET /api/v1/device`, and
  only with the Inventory module.
- **Blind counts on the till** (owner's choice). The Stock tab (behind `TillStock`) and the cart's "{n} in stock" show
  levels. So while a blind count is counting or in review, people without `stock.adjust` see "Hidden during a blind
  count" for its items. This applies on the Stock tab, the adjust sheet, the cart hint and the shortage sheet. The
  POS-09 check itself still runs.
- **Back office.** A count's page lists the till entries that did not count, by reason ("2 arrived after the count was
  posted").
- **Audit.** Single entries are still not audited (section 9); posting is.
- **Offline, late sync, two devices.**
  - Counting, scanning and "your count" work from the local database offline. Entries wait in the upload queue and go
    up to 100 to a request.
  - An entry days late is dated when it was counted. It counts if the count is still open; it is flagged `late` if the
    count was posted meanwhile, and never changes a posted result.
  - Two tills add up and never overwrite each other. The same entry sent twice saves once.

## Consequences

- Stock can be corrected in bulk, with the history of who counted what kept for good.
- A count's results never change after posting, even when a late sale arrives (section 1).
- A full count of thousands of items sends every item to the page and refreshes them every 10 seconds; that is fine for
  the small shops we serve now, and a paged list can come later.
- Counting on the till (4b) needs the `TillStockCount` flag, the PowerSync publication and sync config redeployed, and
  an emulator and tablet check.
- Not built yet: camera scanning in the back office, scheduled cycle counts (CNT-09), count history and the accuracy
  trend (CNT-10), and stock variance by shift and employee (LPV-04, P2).

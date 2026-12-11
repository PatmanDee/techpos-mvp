# 0028. Suppliers, goods received and weighted average cost

- Status: Accepted. Built and tests pass (Stage 5, slice 3). Not yet tried end to end in the
  browser with real items: the dev business has no items that track stock.
- Date: 2026-12-12
- Refines: [ADR 0027](0027-stock-levels-and-adjustments.md) (the ledger, `unit_cost_minor`),
  [ADR 0002](0002-money-and-currencies.md) (one function per money rule), [ADR 0004](0004-identifiers-and-append-only-records.md)
  (a correction is a reversing row), [ADR 0020](0020-units-packs-open-prices-tiles-and-images.md)
  (packs and the base unit), [ADR 0024](0024-back-office-design-navigation-and-lists.md) (lists, the Stock group)
- Spec: 6.6, 6.7; SUP-01, SUP-02, SUP-03, SUP-04; INV-07; INV-08 (movement type); LPV-03
- Code: `apps/platform/app/Domain/Purchasing/`, `app/Domain/Money/{WeightedAverageCost,PurchaseCost}.php`,
  `app/Policies/{StockPolicy,SupplierPolicy}.php`,
  `app/Http/Controllers/Business/{GoodsReceiptController,SupplierController}.php`, the migration
  `2026_12_19_000001_create_suppliers_and_goods_receipts.php`;
  `resources/js/pages/business/{suppliers,stock/receipts}/`;
  `test-vectors/{weighted-average-cost,purchase-costs}.json`

## Context

Stock could go up only through an adjustment, and an item's cost was whatever someone typed on
the product. Small retailers buy from a handful of wholesalers, often in packs, often invoiced in
ZWG or ZAR while the business reports in USD. They need to receive a delivery in a minute, have
stock and cost follow, and fix a wrong line without losing the history.

## Decision

### 1. Suppliers (SUP-01)

`suppliers` holds the name (unique among active suppliers, case ignored), contact person, phone,
WhatsApp (stored as E.164), email, address, payment terms in days (0 to 365), the currency they
invoice in, VAT number and a note. Suppliers are archived and restored, never deleted. Every
change writes an audit entry (`supplier.created`, `updated` or `renamed`, `archived`,
`restored`), shown under a new Suppliers area in Activity.

### 2. What a supplier sells (SUP-02)

`supplier_items` remembers, per supplier and variant, the supplier's code, the pack last bought
and when. It is learned from receipts, not typed in: each received line upserts it, keeping the
old code when the line has none. The item search on Receive stock matches the supplier's code
and starts the line in the pack last bought from that supplier.

### 3. Goods received (SUP-03)

`goods_receipts` and `goods_receipt_lines` are append-only (trigger and `AppendOnly`), with RLS.

- A receipt is numbered per business (GRV-000001), under an advisory lock. Its id is a UUIDv7
  made by the form, so saving twice saves once.
- One shop, an optional supplier, the supplier's invoice number and date (not in the future), one
  currency and its rate to the base currency. The rate is prefilled from the shop's rate in force
  and may be changed to the rate on the invoice; for the base currency it is always 1.
- Each line: the variant, single units or a bought pack (stored with its factor), the quantity
  (whole packs; single units as the unit allows), the cost of one (single or pack) in the
  receipt's currency and the supplier's code. Stock added is quantity times factor, in base units.
- At most 200 lines. The same item may appear twice only in different packs.
- Review first: `preview` works out every line and saves nothing; Save sends the same lines.
- Each line writes a `received` movement through `StockLedger::move()` with the unit cost in the
  base currency, and the receipt writes a `stock.received` audit entry.

### 4. Money (ADR 0002)

Two new rule files, each pinned by server-only test vectors:

- `PurchaseCost`: a line's total (quantity times unit cost, rounded once), the total in the base
  currency through `ExchangeRates`, the cost per base unit, and an exact sum in one currency.
- `WeightedAverageCost`:
  - After a receipt: `(on hand × current cost + received value) / (on hand + received)`, rounded
    once. When there is no current cost, or nothing (or less than nothing) on hand, the new cost
    is the received value over the quantity received.
  - After a reversal: the received value comes back out of the average. When what remains is
    zero or less, or the value would go below zero, the cost stays as it was.
  - Negative values, moved quantities of zero or less and mixed currencies are refused.

The cost is one per variant for the whole business, so "on hand" is the sum across all shops.
Each line stores the cost before and after; the variant's cost is updated with a `PriceChange`
of kind cost, as an edit on the product would.

### 5. Corrections are reversals (ADR 0004)

A receipt is never edited. "Reverse lines" picks lines of a receipt and writes a new numbered
receipt with those lines negated, pointing at the original (`reverses_receipt_id`,
`reverses_line_id`, unique). Each line takes its stock out (`receipt_reversed` movements) and its
value out of the average. A reversal cannot be reversed, and a line can be reversed once. To fix
a quantity or cost, reverse the line and receive it again. It writes a `stock.receipt_reversed`
audit entry.

### 6. Sales movements carry the cost (ADR 0027 part 2)

Sale, refund and void movements now record the variant's cost when they reach the server
(`RecordMovements`), so the ledger can be valued without guessing. A variant with no cost
records null.

### 7. Permissions and module

Everything is in the Inventory module. Receive stock needs `stock.receive`; reversing also needs
`stock.adjust`; the list and each receipt are open to stock viewers. Suppliers need
`stock.receive` or `catalogue.manage`. Costs show only to people who may see costs.

### 8. Back office (ADR 0024)

The Stock group gains Receive stock, Goods received and Suppliers. Receive stock can add a
supplier by name in a dialog. Each item's movements show goods received and reversals, filterable
by type, with a link to the receipt.

### 9. Offline, late sync, two devices

Receiving is a back-office action, online only; nothing new syncs to tills. Sales that sync days
later carry the cost in force when they arrive, not when they were made. Two people receiving the
same item at once are serialised by a row lock on the variants, so each average uses the other's
result.

## Consequences

- Stock value at cost (ADR 0027) now follows what was paid.
- Receipts in another currency keep the rate they were saved with; it is never recomputed.
- Not built yet: purchase orders (SUP-05), supplier balances (SUP-07), stock takes, transfers,
  and the WhatsApp order list (SUP-09).

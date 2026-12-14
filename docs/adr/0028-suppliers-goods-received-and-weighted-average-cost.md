# 0028. Suppliers, goods received and weighted average cost

- Status: Accepted. Built and tests pass (Stage 5, slice 3; part 10, the WhatsApp supplier order,
  slice 7). Not yet tried end to end in the browser with real items: the dev business has no items
  that track stock.
- Date: 2026-12-12
- Refines: [ADR 0027](0027-stock-levels-and-adjustments.md) (the ledger, `unit_cost_minor`),
  [ADR 0002](0002-money-and-currencies.md) (one function per money rule), [ADR 0004](0004-identifiers-and-append-only-records.md)
  (a correction is a reversing row), [ADR 0020](0020-units-packs-open-prices-tiles-and-images.md)
  (packs and the base unit), [ADR 0024](0024-back-office-design-navigation-and-lists.md) (lists, the Stock group)
- Spec: 6.6, 6.7; SUP-01, SUP-02, SUP-03, SUP-04, SUP-09 (part 10); INV-05; INV-07; INV-08 (movement type); LPV-03
- Code: `apps/platform/app/Domain/Purchasing/`, `app/Domain/Money/{WeightedAverageCost,PurchaseCost}.php`,
  `app/Policies/{StockPolicy,SupplierPolicy}.php`,
  `app/Http/Controllers/Business/{GoodsReceiptController,SupplierController}.php`, the migration
  `2026_12_19_000001_create_suppliers_and_goods_receipts.php`;
  `resources/js/pages/business/{suppliers,stock/receipts}/`;
  `test-vectors/{weighted-average-cost,purchase-costs}.json`. Part 10:
  `app/Domain/Purchasing/{Actions/OrderFromSupplier,OrderSuggestions,SupplierOrderMessage}.php`,
  `app/Domain/Purchasing/Models/{PurchaseOrder,PurchaseOrderLine}.php`,
  `app/Http/Controllers/Business/PurchaseOrderController.php`, the migration
  `2026_12_24_000001_create_purchase_orders.php`; `resources/js/pages/business/stock/orders/`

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

### 10. Ordering from a supplier by WhatsApp (SUP-09, slice 7)

From the low-stock list, the owner sends a supplier a simple order list on WhatsApp.

- **Where.** Back office only, in the Stock group: "Order from a supplier" on Stock levels (keeping
  its shop filter) and a Supplier orders list. Not on the till: suppliers do not sync to tills,
  and ordering is the owner's job. No Pennant flag; it ships finished, like slices 2a, 3 and 4a.
  The same people who receive stock (`stock.receive`, Inventory module) may order; stock viewers
  may see orders.
- **How it is sent.** The order is saved first, then its page offers Open WhatsApp: a
  `https://wa.me/<number>?text=…` link that opens the owner's own WhatsApp (phone or WhatsApp
  Web) with the text typed in, and Copy the text for any other chat. A supplier without a
  WhatsApp number gets `https://wa.me/?text=…`, where the owner picks the chat. ZimOrbit calls no
  outside service, so no `Contracts/` sender, consent record (CUS-02 is about customers), message
  log or usage count (NOT-05) is involved. ZimOrbit cannot see whether the message was sent; the
  order says "sent" meaning "made to send". When the WhatsApp Business API arrives (Stage 8), a
  sender behind `Contracts/` with a fake can send `SupplierOrderMessage::text()` instead.
- **What is offered.** After choosing a supplier and a shop, the items that supplier has
  delivered (`supplier_items`, part 2) that are below zero, out or low in that shop
  (`StockSearch::TO_ORDER`: at or below zero, or at or below `low_stock_at`) come ticked, by name,
  at most 100. Each starts in the pack and quantity of its last line on a receipt from that
  supplier (reversals left out), or in single units with no quantity when the pack is no longer
  bought. Each shows its level, low-stock level, the supplier's code and the item's other active
  suppliers with the day last bought from each. Any line can be unticked or changed, and any item
  that keeps stock can be added by the Receive stock search, including items with no supplier.
  There is no "order up to" level: reorder suggestions from sales speed and lead time are SUP-08
  (phase 2).
- **No prices.** The supplier quotes them, and some people may not see costs. No money rule.
- **What is recorded.** `purchase_orders`, numbered PO-000001 per business under an advisory
  lock, idempotent by the form's UUIDv7: shop, supplier, `status` (only `sent`), `sent_via`
  (only `whatsapp`), `sent_to` (the supplier's WhatsApp then, or null), who, a note of up to 300
  characters, `sent_at`. `purchase_order_lines` are append-only: the variant, pack and factor,
  quantity in that pack and in base units, the supplier's code then, and the shop's level and
  low-stock level then. Both have forced row-level security. The names and the mutable order row
  leave room for SUP-05 purchase orders (statuses such as part received or closed, PDF), which
  widen the checks instead of migrating. Each order writes a `supplier.order_sent` audit entry,
  shown under Suppliers in Activity.
- **The message** (translations under `backoffice.orders.message`, English first):

  ```
  *Order PO-000012* from Mbare Hardware, Main shop
  14 Dec 2026

  1. Bread [BW-001]: 3 × Crate of 24 (72)
  2. Sugar: 12.5 kg

  Note: Deliver before Friday

  Please confirm what you can deliver and when. Thank you.
  Tendai Moyo, Mbare Hardware
  ```

  The business's trading name (or its name), the day in Harare, items sold each without a unit
  and the rest with the unit's symbol, the supplier's code in brackets, packs with their factor and
  base units.
- **Receiving against an order.** Receive this order opens Receive stock with the order's shop,
  supplier and lines (the pack and quantity ordered; a pack no longer bought becomes the same
  stock in single units). The shop and supplier stay locked unless "Receive without the order" is
  chosen. The receipt stores `goods_receipts.purchase_order_id` (expand-only, nullable, set when
  written), refused unless the order is for the same shop and supplier. A receipt shows "Received
  against order PO-000012 of 2026-12-14"; an order lists its deliveries. Nothing is matched line
  by line: partial receipts and closing an order are SUP-05.
- **Offline, late sync, two devices.** Back office, online only. Two people ordering at once
  make two orders, each with its own number.

## Consequences

- Stock value at cost (ADR 0027) now follows what was paid.
- Receipts in another currency keep the rate they were saved with; it is never recomputed.
- An order list for a supplier is one click from the low-stock list and goes out from the owner's
  own WhatsApp; a later delivery can say which order it came from.
- Not built yet: purchase orders with partial receiving and closing (SUP-05), supplier invoices by
  photo (SUP-06), supplier balances (SUP-07), reorder suggestions (SUP-08), transfers, and sending
  orders through the WhatsApp Business API (Stage 8). Stock takes are ADR 0029.

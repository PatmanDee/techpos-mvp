# 0030. Open tickets

- Status: Accepted. Part 6a (save, list, filter, reopen, edit, delete) and part 6b (merge and split, TKT-02) are built
  and tests pass (Stage 5, slices 6a and 6b); neither is checked on the emulator or tablet yet.
- Date: 2026-12-14
- Refines: [ADR 0004](0004-identifiers-and-append-only-records.md) (append-only, UUIDv7),
  [ADR 0006](0006-sync-and-conflicts.md) (never reject, flag), [ADR 0025](0025-till-app-design.md) (the till),
  [ADR 0026](0026-refunds-voids-and-ledgers.md) (approvals, Activity under Sales)
- Spec: 6.4.2; TKT-01, TKT-02 (retrieve and edit in 6a; merge and split in 6b), TKT-03; TKT-04 is phase 2; POS-09;
  POS-12; LPV-01; EMP-05
- Code: `apps/platform/app/Domain/Tickets/`, the migration `2026_12_22_000001_create_open_tickets.php`,
  `app/Console/Commands/ArchiveClosedTickets.php`, `app/Features/TillOpenTickets.php`, `SyncTable::OpenTickets` and
  `OpenTicketVersions`, `infra/powersync/`; the till's `src/tickets/`, `src/components/{TicketsSheet,SaveTicketSheet,
  DeleteTicketSheet,TicketBanner}.tsx`. Part 6b: the migration `2026_12_23_000001_add_ticket_merge_and_split.php`,
  `app/Features/TillTicketMerge.php`; the till's `src/tickets/merge.ts` and `src/components/SplitTicketSheet.tsx`

## Context

A cashier needs to put an order aside (a table, a customer fetching money, a lay-by for the afternoon), serve the next
person, and come back to it, sometimes on another till in the same shop. Tills are offline for hours or days, so two
tills can change the same ticket, a ticket can be paid on one till while another still has it open, and prices can
change while it waits.

## Decision

### 1. A ticket is a log of versions, shared by the shop's tills

Two tenant tables, both with `BelongsToBusiness` and row-level security:

- `open_tickets`: id, store, device, per-till `number`, who made it, `status` (open, paid, deleted), `closed_at`,
  `archived_at`.
- `open_ticket_versions` (append-only, a trigger refuses update and delete): kind `save`, `open`, `paid` or
  `deleted`, `based_on_id`, the device and person, approver, name (60), currency, the cart as JSON, `total_minor`,
  `sale_id`, reason, `flag`, `occurred_at`.

Every change is a new version uploaded with PUT, so there is no last-write-wins anywhere. The ticket row's `status` and
`closed_at` are set by the server from the first closing version (`RecordTicket`). Both tables sync to every till in
the ticket's shop (two Sync Streams) until `tickets:archive` sets `archived_at` 7 days after a ticket closes.

The cart is stored as the till's own lines (name, kind, variant, quantity, unit price, list price, discount, tax
category and rate) plus the cart discount and price level. Every amount is integer minor units: the upload refuses a
float in the cart or the total. A ticket holds no money and moves no stock, so it writes no ledger row.

### 2. Name and number (TKT-01)

A ticket has an optional name ("Table 4") and a number from the till's own `ticket_sequence`, shown as
"Ticket 7 · Till 2", so numbers never clash offline.

### 3. No stock is held

Saving a ticket does not reserve stock. POS-09 runs at Charge as for any sale. The list shows **Short** on a ticket
whose items the shop no longer has enough of.

### 4. Reopening reprices (LPV-01)

On reopen each item line takes today's price and tax category for the ticket's price level; a notice lists the lines
whose price changed (`reopenTicket`). Custom amounts, typed open prices and price overrides keep their price, and
approvals already given are kept. A ticket saved in another currency than the till's is repriced into the till's
currency, which is allowed only when every line is a catalogue item with a price in it and no amount was fixed by hand
(a custom amount, typed price, override or fixed discount). Otherwise the till explains and does not open it.

### 5. Paying closes the ticket in the sale's transaction

There is no `sales.ticket_id`. The till writes a `paid` version naming the sale in the same local transaction as the
sale, so they upload together. The `sales` table is unchanged.

### 6. Deleting (EMP-05)

No approval is needed for an empty ticket, or by the cashier who saved it, within 10 minutes of making it, when
nobody else has saved it since. Otherwise the cashier gives a reason and needs `sales.void`, or the PIN of a
manager who may void and approve.
Every delete is audited as `ticket.deleted` (number, name, total, lines, reason, cashier, approver) and shown in
Activity under Sales. The versions are kept.

### 7. Offline and two tills (ADR 0006)

Nothing is refused except a ticket the business does not have (`unknown_ticket`) and changes to the append-only rows.
Everything else is kept and flagged on the version:

- `ticket_closed`: a version arriving after the ticket was paid or deleted. A second sale of the same ticket is kept
  and its sale is flagged `ticket_closed` too.
- `ticket_two_tills`: two saves from the same version. On the tills the newest by device time wins; the banner offers
  "Use the version from Till 2".
- `ticket_approval_missing`: a delete the server cannot see approved. It is still applied and audited.

An `open` version is written when a till opens a ticket. For 12 hours other tills show "Open on Till 2 since 14:02"
and ask before opening it too.

### 8. On the till

A **Tickets** button with a count on Sell opens the list (filters TKT-03: open, paid, deleted; today, this week, all;
cashier), with **Old** on tickets over 24 hours, **Short**, **Open on** and **Changed on two tills**. **Save ticket**
sits above Charge. Opening a ticket over a cart asks to save or clear it first. Tickets are hidden during an exchange.
Everything is behind the `TillOpenTickets` Pennant flag, sent as `features.till_open_tickets` on `GET /api/v1/device`.

### 9. Back office

Only the Activity line. There is no tickets page.

### 10. Merge and split (part 6b, TKT-02)

**Recorded in the same version log.** Two new kinds, and `open_ticket_versions.related_ticket_id` (nullable, no foreign
key; expand-only migration that also widens the `kind` and `status` checks):

- **Merge.** The ticket in the cart keeps its number and name. Each ticket added to it gets a `merged` version: it closes
  that ticket (new status `merged`), names the ticket its lines went into in `related_ticket_id`, and the version it was
  added at in `based_on_id`. The ticket that keeps the lines gets an ordinary `save`. Both are written in one local
  transaction, the merges first: on **Save ticket**, or on **Charge** in the sale's own transaction before the `paid`
  version. A cart with no ticket that takes in a ticket becomes that ticket, with nothing to merge.
- **Split.** The moved lines start a new ticket (the next number on this till) whose first version is `split`, naming
  the ticket they came from and the version they were split from. That ticket gets an ordinary `save` of what is left,
  from the same version, in the same transaction; the cart keeps it, so the rest can be charged at once. A split from a
  cart that is not a ticket is just a new ticket of the moved lines. A ticket started by a split counts its `split`
  version as its newest save (for the list, deleting and EMP-05).
- The upload takes `related_ticket_id` and `based_on_id` as required for both kinds, and the cart and total for a split
  as for a save. Neither needs an approval: nothing leaves the shop.

**Offline and two tills: flagged, never refused** (only a `related_ticket_id` the business does not have is refused,
`unknown_ticket`):

| What happened | Server | Tills |
|---|---|---|
| A ticket merged that was already paid, deleted or merged elsewhere (including merged twice) | `merged` version flagged `ticket_closed`; the ticket keeps its status | The ticket it went into: "Table 5 was already closed elsewhere: its lines may be charged twice" |
| A merge made from an older save than the newest | new flag `ticket_merge_stale`; still merged and audited | The merged ticket: "Changed on Till 2 after the merge" |
| A save that arrives after the merge | flagged `ticket_closed` (part 6a) | the same |
| A merge into a ticket already paid, deleted or merged | `merged` version flagged `ticket_closed`; the ticket still closes as merged | "Merged into Table 4, which was already closed" |
| A split from a ticket already closed | `split` version flagged `ticket_closed`; the new ticket stays open | "Table 4 was already closed: these lines may already be paid" |

A merged ticket whose lines are on no open ticket (the second and fourth rows) offers **Copy to a new ticket**: a plain
save of its newest cart as a new ticket. Nothing is undone or rewritten. The tills work these warnings out from the
versions (`ticketState`); a version's flag is the server's, set on insert.

**Prices, currency and discounts.** A ticket added to the cart is repriced as opening it would be (section 4), so one
that could not be opened on this till cannot be merged either. Tickets merge only at the same price level (POS-12)
and with the same cart discount: none, or the same percentage. A percentage from one ticket would otherwise cover the
other's goods, and two fixed amounts would have to be added. Plain lines of the same item, price and VAT are combined;
every other line keeps its note, discount, override and approval. A split moves whole lines or part of an item sold
each, in whole units; a measured line, or one with a fixed discount, moves whole. A percentage discount and the price
level go with both parts; a fixed cart discount stays with the lines left behind. Quantities are worked as exact
decimals; no money is shared out, so 6b adds no money rule.

**Audit.** `ticket.merged` (the merged ticket's number, name, total and lines from its newest save; the ticket it went
into; cashier; flag) for each merge that closes a ticket, and `ticket.split` (the new ticket's number, name, total and
lines; the ticket it came from; cashier; flag). Activity shows them under Sales: "Merged open ticket 8, Table 5 (USD
4.75, 1 line) into ticket 7, Table 4" (with ", from an out-of-date copy" or ", which was already closed"), and "Split
1 line (USD 4.75) from open ticket 7, Table 4 into ticket 10".

**On the till**, behind a second Pennant flag, `TillTicketMerge` (`features.till_ticket_merge`), shown only with
`TillOpenTickets` on, so 6a can be turned on and checked alone. The server takes merges and splits whatever the flags
say.

**Transfer (TKT-04, phase 2) needs nothing now.** Every till in a shop already shares every ticket, so moving one
between counters is opening it on another till. Moving to another shop can later be a split of everything into a
ticket in that shop, or a new kind, using `related_ticket_id`.

## Consequences

- Tills see each other's tickets as soon as they sync; offline tills work on their own copy and the log settles it.
- The version log grows with every save; archiving keeps the streams small.
- Merge and split (TKT-02, part 6b) are two more version kinds over the same tables; a merge or split made offline is
  settled by the log and the tills' warnings, never by overwriting. Transfer (TKT-04) is phase 2.

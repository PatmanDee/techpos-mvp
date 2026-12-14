# 0030. Open tickets

- Status: Accepted. Part 6a (save, list, filter, reopen, edit, delete) is built and tests pass (Stage 5, slice 6a); not
  yet checked on the emulator or tablet. Part 6b (merge and split, TKT-02) is still to come.
- Date: 2026-12-14
- Refines: [ADR 0004](0004-identifiers-and-append-only-records.md) (append-only, UUIDv7),
  [ADR 0006](0006-sync-and-conflicts.md) (never reject, flag), [ADR 0025](0025-till-app-design.md) (the till),
  [ADR 0026](0026-refunds-voids-and-ledgers.md) (approvals, Activity under Sales)
- Spec: 6.4.2; TKT-01, TKT-02 (retrieve and edit; merge and split in 6b), TKT-03; TKT-04 is phase 2; POS-09; LPV-01;
  EMP-05
- Code: `apps/platform/app/Domain/Tickets/`, the migration `2026_12_22_000001_create_open_tickets.php`,
  `app/Console/Commands/ArchiveClosedTickets.php`, `app/Features/TillOpenTickets.php`, `SyncTable::OpenTickets` and
  `OpenTicketVersions`, `infra/powersync/`; the till's `src/tickets/`, `src/components/{TicketsSheet,SaveTicketSheet,
  DeleteTicketSheet,TicketBanner}.tsx`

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

## Consequences

- Tills see each other's tickets as soon as they sync; offline tills work on their own copy and the log settles it.
- The version log grows with every save; archiving keeps the streams small.
- Merge and split (TKT-02) come in 6b as new version kinds over the same tables. Transfer (TKT-04) is phase 2.

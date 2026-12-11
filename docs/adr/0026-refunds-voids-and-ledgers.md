# 0026. Refunds, voids and the first stock and cash ledgers

- Status: Accepted. Built and tests pass (Stage 5, slice 1). The till screens still need a check
  on the emulator and the real tablet.
- Date: 2026-12-11
- Refines: [ADR 0002](0002-money-and-currencies.md) (stored rates are never recomputed), [ADR 0004](0004-identifiers-and-append-only-records.md)
  (a correction is a reversing row), [ADR 0006](0006-sync-and-conflicts.md) (never reject; flag),
  [ADR 0009](0009-money-kernel-rules.md) (surcharge and method discount lines),
  [ADR 0025](0025-till-app-design.md) (the till, approvals with a manager's PIN)
- Spec: 6.4.3 RET-02, RET-03, RET-06; EMP-05 (role limits); LPV-01, LPV-03
- Code: `apps/platform/app/Domain/Money/Refund/`, `Money/Settlement/Drawer.php`, `Money/Balance.php`
  (`isPaidOut`), `Domain/Sales/{CheckRefund,CheckVoid,SaleRates,ReversalFlagReason}.php`,
  `Domain/Sales/Actions/{IngestReversals,RecordMovements,AuditReversals}.php`, `Domain/Stock/`,
  `Domain/Cash/`, `app/Features/RefundToWallet.php`, the migration
  `2026_12_16_000001_create_refunds_voids_and_movements.php`; `packages/core/src/refund.ts`;
  `apps/pos-mobile/src/refund/`, `src/app/refund/[id].tsx`, `src/components/VoidSheet.tsx`;
  `test-vectors/{refunds,refund-limits,refund-payouts}.json`

## Context

Stage 5 starts with taking money back. A cashier refunds some or all of a sale from its receipt,
or voids a sale made by mistake. Both happen on a till that may be offline for days. Two tills
can refund the same sale. A refund can reach the server before its sale. Sales and their rows
are append-only (ADR 0004), so nothing about the original sale may change.

## Decision

### 1. A refund is its own record against the sale

`refunds`, `refund_lines` and `refund_payouts` are new append-only tables. A refund names its
sale by `sale_id` without a foreign key, because it may arrive first. It stores:

- the sale's currency, base currency and rate;
- its total, VAT and rounding;
- who refunded it and who approved it;
- its own receipt number, from the till's counter (RCP-06).

Each line names the sale line, the item and pack, the quantity, the total and VAT, and whether it
goes back to stock (`restock`, off when the cashier marks it damaged).

### 2. How much comes back (the refund kernel)

`Refund::lines` in PHP and `refundLines` in `@pos/core` pass `test-vectors/refunds.json`.

- A line's total and VAT are shared by cumulative quantity: share(before + now) − share(before),
  each rounded half up once. Partial refunds therefore add up to the line exactly, cent for cent.
- Surcharge and method-discount lines are never picked. They come back in proportion to the goods
  refunded, by the same cumulative rule. When the goods cost nothing, they come back with the
  last of the goods.
- More than sold minus refunded is refused as `over_refunded`; a bad quantity as
  `invalid_quantity`; a line not on the sale as `unknown_line`.

### 3. Paying it back

The till pays back with the existing `Payout` kernel at the sale's stored rates (RET-03).
`SaleRates::of` and `refundRates` build the rate table from the sale's own rate and every tender's
and change part's. `ExchangeRates::withFallback` adds today's rate only for a currency the sale
did not use.

- Payouts are cash, electronic with a method (and a reference where the method asks for one), or
  wallet.
- The balance rule is `owed = sum(payouts converted) + rounding` (`Balance::isPaidOut`), with
  `refund-payouts.json`.
- Electronic and wallet amounts offered on the till are rounded down, so they never exceed what is
  owed. Cash is rounded to the smallest coin, like change.
- **Wallet is behind the Pennant flag `RefundToWallet`, off until Stage 6** (owner's choice). The
  till reads it from `GET /api/v1/device` (`features.refund_to_wallet`) and keeps it offline. A
  wallet payout that arrives while the flag is off is stored and flagged `wallet_not_enabled`.

### 4. Who may refund (EMP-05)

- A role's `refund_limit_minor` is in the base currency; null means no limit. The refund is
  converted at the sale's stored rate and compared exactly (`Refund::withinLimit`,
  `refund-limits.json`).
- The cashier may refund alone with `sales.refund` and a limit that covers it. Otherwise a person
  with `approvals.give` and a limit that covers it approves with their PIN, offline (ADR 0025).
- On the till a missing or unreadable limit allows nothing, so the PIN is asked for. On the server
  every role stores the key (`RoleDefinition`), so the two agree for every role the back office
  can make.

### 5. A void is a reversing record (RET-06)

`sale_voids` holds the sale id, the cashier, the approver and a reason; the sale never changes.

- **Window: the till that made the sale, on the same Harare calendar day** (UTC+2, no daylight
  saving), until Stage 6 brings shifts (owner's choice).
- A void always needs a PIN from someone with both `sales.void` and `approvals.give`.
- A void is refused on the till after any refund ("Refund the rest instead") and when the sale is
  already voided. A refund is refused on the till for a voided sale.

### 6. The server ingests, recomputes and flags; it never rejects

Refunds and voids come in through `POST /api/v1/sync/upload` as new `SyncTable` cases.

- Idempotency uses the existing keys. Movements have unique keys, so a repeat writes nothing.
- `CheckRefund` recomputes with the kernel, using earlier stored refunds of the sale, ordered by
  `(server_received_at, id)`. It flags:
  - `not_the_sale_terms`: another currency, base or rate than the sale's;
  - `totals_mismatch`;
  - `over_refunded`;
  - `conversion_mismatch`;
  - `unbalanced`;
  - `approval_missing`;
  - `reference_missing`;
  - `wallet_not_enabled`;
  - `refund_of_voided_sale`.
- `CheckVoid` flags:
  - `void_outside_window`;
  - `already_voided`;
  - `void_after_refund`;
  - `approval_missing`.
- A refund or void whose sale has not arrived is stored and flagged `original_missing`. When the
  sale arrives, `IngestReversals::afterSale` checks it again, adds `original_arrived` and any new
  reasons, and writes the void's movements.
- Flags go in `reversal_flags`. The upload answer lists them like sale flags. The till shows them
  on the original sale's receipt.

### 7. Minimal stock and cash ledgers (owner's choice)

`stock_movements` and `cash_movements` are append-only and written only by the server, so no
till writes a ledger row.

- **Stock.** A sale moves −units, a refund +units for lines going back to stock, and a void +units
  for every line. Units are quantity × `pack_factor`; `sale_lines` gains `pack_id` and
  `pack_factor` so a crate moves 24 units.
- **Cash.** A sale moves cash tendered minus cash change, per currency (`Drawer::effects`). A
  refund moves its cash payouts out. A void moves the exact reverse of the sale (`Drawer::reversed`).
- Shift ids are null until Stage 6. Every refund and void writes audit entries (`refund.created`,
  `refund.approved`, `sale.voided`), shown under Sales in the back office's activity.

### 8. Offline, late sync, two devices

- **Offline:**
  - A refund and a void are written to the local database in one transaction and upload as one
    batch.
  - The till checks quantities, rates, limits and the void window from what it holds.
- **Late sync:** a refund or void that arrives before its sale is stored, flagged and checked again
  when the sale arrives. Nothing is rejected.
- **Two devices:**
  - A till counts refunds it has synced from other tills, so it offers only what is left.
  - Two offline tills can still refund the same goods. The later one stored on the server is
    flagged `over_refunded`; both stay, and the owner sorts out the money.
  - A void and a refund racing each other are flagged `void_after_refund` or
    `refund_of_voided_sale`.

## Consequences

- Sales history is never edited. Reports in Stage 10 net refunds and voids against sales.
- The ledgers are minimal: no stock levels, adjustments or cash-up yet (later in Stage 5 and
  Stage 6). They are the source those features will sum. Stock levels and adjustments came in
  slice 2a (ADR 0027). Stock movements are now written only through `StockLedger::move()`, which
  keeps `stock_levels` in step.
- Wallet refunds wait for Stage 6 and the flag.
- The till asks for a PIN when a role's limit is unreadable, which is stricter than the server.

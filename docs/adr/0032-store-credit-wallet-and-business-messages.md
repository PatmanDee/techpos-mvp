# 0032. Store credit wallet and business messages

- Status: Accepted. Built and tests pass (Stage 6, slice 2: 2a server and back office, 2b till, 2c messages). Not yet
  checked in the browser or on the emulator; the till part is behind `TillWallet`, off.
- Date: 2026-12-14
- Refines: [ADR 0002](0002-money-and-currencies.md) (a new money rule), [ADR 0003](0003-tenancy.md) (tenant tables),
  [ADR 0004](0004-identifiers-and-append-only-records.md) (append-only, UUIDv7),
  [ADR 0006](0006-sync-and-conflicts.md) (never reject a sale, flag it),
  [ADR 0025](0025-till-app-design.md) (the till, slice 15), [ADR 0026](0026-refunds-voids-and-ledgers.md) (refunds to
  the wallet), [ADR 0028](0028-suppliers-goods-received-and-weighted-average-cost.md) part 10 (wa.me links),
  [ADR 0031](0031-customers-and-consent.md) (customers, merges, consent, erasure)
- Spec: WAL-01 to WAL-05 (WAL-06, expiry, is P2 and not built); NOT-01, NOT-05; CUS-05; RET-03
- Code: `apps/platform/app/Domain/Wallet/`, `app/Domain/Money/Wallet.php`, `app/Domain/Messaging/`, the migrations
  `2026_12_26_000001_create_wallet_tables.php` and `2026_12_27_000001_create_business_messages.php`,
  `app/Features/{RefundToWallet,TillWallet}.php`, `app/Console/Commands/RebuildWalletBalances.php`,
  `app/Http/Controllers/Business/{CustomerWalletController,StoreCreditController,CustomerMessageController,MessageController}.php`,
  `app/Policies/{WalletEntryPolicy,BusinessMessagePolicy}.php`, `resources/js/components/customers/wallet-card.tsx`,
  `resources/js/pages/business/{store-credit,messages}/`; `packages/core/src/wallet.ts`, `test-vectors/wallet.json`;
  the till's `src/wallet/` (with `picker.ts`), `src/messages/`, `src/pay/settle.ts`, `src/refund/` (with
  `rows.ts`), `src/components/WalletCustomerPicker.tsx`; `app/Domain/Messaging/Actions/SendWalletBalance.php`

## Context

Shops in Zimbabwe often have no small change, in USD above all. Putting the change on the customer's account, to
spend next time, is common and customers expect it. Refunds to the wallet were already designed in ADR 0026 but
switched off. A wallet holds real money the shop owes, so it must add up, be auditable, survive tills that are offline
for days, and never be spent twice without someone seeing it. Customers also want their balance, which means the
first message from the business to a customer.

## Decision

### 1. The ledger (WAL-01)

- `wallet_entries` is append-only (ADR 0004, a trigger): one row per credit or debit, in its own currency, never
  converted. `kind` is `change_credit`, `refund_credit`, `tender_debit`, `void_reversal` or `adjustment`; `expiry`
  (WAL-06) is a new kind later, with no change to anything else.
- Each entry names its source (`sale`, `refund`, `void` or `adjustment`, and the tender, change part or payout) and is
  unique on it, so writing it twice changes nothing.
- A balance is the sum of the entries. `wallet_balances` keeps the running total per customer and currency, updated in
  the same transaction as each entry; `php artisan wallet:rebuild-balances` rebuilds it from the entries.
- One balance per currency, never converted. A USD credit is spent only in USD.
- The money rule is `Money\Wallet` and `@pos/core`'s `wallet.ts`, with `test-vectors/wallet.json`: `balances`,
  `spendable` (never below zero) and `refundToWallet`. `composer mutate` stays above 95.

### 2. Only the server writes entries (WAL-02)

Tills never write a wallet entry. The server writes them from what tills upload:

- a change part of kind `wallet`: `change_credit`;
- a tender of kind `wallet` (the seeded Store credit method): `tender_debit`;
- a refund payout of kind `wallet`: `refund_credit`;
- a void: `void_reversal` for each wallet entry of the sale.

Entries post to the customer who survived any merge (ADR 0031), followed up to five hops.

### 3. Refunds (WAL-03, RET-03)

- `RefundToWallet` is on. A refund to the wallet goes to the sale's customer, or, when the sale had none, the customer
  chosen at the till (`refunds.customer_id`).
- What the wallet paid goes back to the wallet first: `refundToWallet(owed, walletPaid, walletRefunded)`, at most what
  is owed, less what earlier refunds already put back. The till offers it first; a refund that leaves it out is kept
  and flagged `wallet_not_returned`.
- A refund that arrives before its sale waits, as other refunds do, and is written when the sale arrives.

### 4. Flags, never refusals (ADR 0006)

A completed sale is never refused. The server keeps it and flags:

- `wallet_without_customer`: wallet change or tender with no customer; no entry is written;
- `wallet_overdrawn`: a new debit took a balance below zero, usually two tills spending the same credit offline;
- `wallet_customer_erased`: posted to an erased customer;
- `wallet_not_returned` (refunds): the wallet-paid part did not go back to the wallet.

There is no per-till overdraw limit. An overdrawn balance shows in red in the back office and is put right with an
adjustment.

### 5. Erasure (CUS-05)

Erasing a customer is refused while any balance of theirs, or of anyone merged into them, is not zero. Entries keep
their customer id; an erased customer shows as "Erased customer".

### 6. The liability report (WAL-05)

Customers ▸ Store credit: per currency what the shop owes, what customers are overdrawn by, and how many hold credit,
as at the end of any Harare day (entries by `occurred_at`); the customers and their balances, in pages; a CSV.
A sale synced late can still change a past day. Seen with `customers.manage` or `reports.view`.

### 7. Adjustments and rights

A customer's page shows their balances and the latest 20 entries. **Adjust** adds an `adjustment` entry with a
currency, an amount, credit or debit, and a note; it never changes an entry. It needs `customers.manage` and the new
`wallets.adjust`, which Owner and Manager hold. Audited as `wallet.adjusted` with the currency and amount only, shown
under Customers in Activity.

### 8. The till (ADR 0025 slice 15)

- The till downloads `wallet_balances` (stream `wallet_balances`), never entries. What it may spend is the synced
  balance plus its own wallet rows still waiting to upload (`tillWallet`, `WALLET_PENDING`). PowerSync applies a
  download only after this till's uploads are in, so nothing counts twice.
- Pay offers Store credit only with a customer attached, capped at what they may spend in the sale currency, and
  "Put the change on store credit" in place of cash change. Neither needs new consent or has a cap.
- Two tills offline can each spend the same credit; the server flags the second (`wallet_overdrawn`).
- The customer sheet and the receipt show the balance per currency "as of" the last sync.

### 9. Messages (NOT-01, NOT-05, WAL-04)

- Every message to a customer goes through `Messaging\Contracts\SendsBusinessMessages::send(OutgoingMessage)`, which
  answers with a `MessageDelivery` (way, status, and for a hand-over the link). Until a WhatsApp provider is chosen
  (Stage 8), `WaLinkMessageSender` is bound: it sends nothing and hands back `https://wa.me/<number>?text=…` to open
  in the shop's own WhatsApp. Tests use `FakeBusinessMessageSender`. A provider sender, with SMS fallback (NOT-02),
  replaces the binding and nothing else.
- Only to a customer with a number who agreed to messages (CUS-02); otherwise refused.
- `business_messages` logs each one: customer, kind (`receipt`, `wallet_balance`), way (`wa_link`, `whatsapp`, `sms`),
  status (`handed_over`, `sent`, `failed`), sale, shop, device, who and when. No number and no text. Append-only; a
  provider's delivery report will be a row of its own. No foreign key on the customer, since a till's row may arrive
  first.
- Back office: **Send on WhatsApp** on a customer's store credit card sends their balance and opens the link. The
  form's key is the log row's id, so a double click logs once.
- Till: **Send on WhatsApp** on a receipt (behind `TillWallet`) opens the receipt with the store credit in the shop's
  WhatsApp and writes an insert-only `business_messages` row, which uploads with its own time.
- Customers ▸ Messages (NOT-05): this month's count and, per month, the count by kind and way, from the log. Seen with
  `reports.view`.

### 10. Flags

`RefundToWallet` resolves true. `TillWallet` (`features.till_wallet` on `GET /api/v1/device`) is off until the emulator
and tablet check; the server writes entries whether or not it is on, since a till may have used the wallet before it
was turned off. The back office needs no flag. The Store credit payment method is seeded disabled; the owner turns it
on in Payment methods.

### 11. Rollback

The wallet is turned off with flags and a redeploy. Data is never deleted, because the wallet is money the shop owes.

- **Turn off the till side:** set `TillWallet` to false (`app/Features/TillWallet.php`, or
  `Feature::for($business)->deactivate(TillWallet::class)` for one business). At its next `GET /api/v1/device`,
  each till stops offering Store credit on Pay, stops putting change on the wallet, and hides the balance and Send on
  WhatsApp. Owners can also disable the Store credit payment method in Payment methods.
- **Turn off refunds to the wallet:** set `RefundToWallet` to false. Tills stop offering the wallet on a refund. A
  wallet payout already made offline still uploads and is kept, flagged `wallet_not_enabled` (ADR 0006: never refuse
  a completed refund). Its entry is still written, so the balance stays true.
- **Data already written stays.** `wallet_entries`, `wallet_balances` and `business_messages` are kept, and the
  server keeps writing entries for wallet tenders, change and refunds that tills upload after the switch-off. Balances
  stay on customers' pages and on Customers ▸ Store credit, so the shop can pay them out or adjust them to zero. A
  customer with a balance still cannot be erased.
- **Never run `down()` on `wallet_entries` or `business_messages` in production.** Both are append-only ledgers
  (ADR 0004): dropping them would destroy what the shop owes its customers and its message count, and their triggers
  refuse updates and deletes anyway. `down()` exists for local and test databases only. Mistakes are put right with
  an `adjustment` entry.
- **Sync:** to stop sending balances to tills, redeploy `infra/powersync/sync-config.yaml` without the
  `wallet_balances` stream. Keep the table in `publication.sql`, since removing it changes nothing for tills that do
  not subscribe. Tills that still hold the stream's rows ignore them while `TillWallet` is off.
- **Redeploy:** the platform, with the flag change; the PowerSync sync config, if the stream is removed. No till build
  is needed, because the till obeys the flags it downloads.
- **Messages:** to stop the wa.me hand-over, unbind `WaLinkMessageSender` and bind a sender that refuses. Logged
  messages stay.

## Consequences

- The shop sees what it owes in store credit at any day end, per currency, and every change behind it.
- An overdraw is possible offline and is caught after sync, not prevented. Shops that cannot accept that can leave
  `TillWallet` off and use refunds to the wallet only.
- Expiry (WAL-06) is a new entry kind written by a scheduled job; the ledger and the report need no change.
- Messages are counted from the first one, so NOT-05 usage and fair-use limits are ready for a paid provider.
- A wa.me hand-over cannot tell whether the message was sent; the log says `handed_over`.

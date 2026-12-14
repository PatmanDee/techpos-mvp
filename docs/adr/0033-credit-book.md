# 0033. The credit book: customer accounts, limits, statements and aging

- Status: Accepted. Built and tests pass (Stage 6, slice 3: 3a server and back office, 3b reports, statements,
  messages and the opening balance import, 3c the till). Not yet checked in the browser or on the emulator; the till
  part is behind `TillCredit`, off.
- Date: 2026-12-14
- Refines: [ADR 0002](0002-money-and-currencies.md) (new money rules), [ADR 0003](0003-tenancy.md) (tenant tables),
  [ADR 0004](0004-identifiers-and-append-only-records.md) (append-only, UUIDv7),
  [ADR 0006](0006-sync-and-conflicts.md) (never reject a sale, flag it), [ADR 0022](0022-csv-product-import.md) (CSV files),
  [ADR 0025](0025-till-app-design.md) (the till, slice 16), [ADR 0026](0026-refunds-voids-and-ledgers.md) (refunds),
  [ADR 0031](0031-customers-and-consent.md) (customers, merges, erasure),
  [ADR 0032](0032-store-credit-wallet-and-business-messages.md) (the wallet it mirrors, messages)
- Spec: CRD-01 to CRD-04, CRD-06, CRD-07; MIG-07; NOT-01; CUS-05; PAY-07; RET-03
- Code: `apps/platform/app/Domain/Credit/`, `app/Domain/Money/{CreditBook,ReturnFirst}.php`, the migrations
  `2026_12_28_000001_create_credit_book.php` and `2026_12_28_000002_add_account_message_kinds.php`,
  `app/Features/TillCredit.php`, `app/Console/Commands/RebuildAccountBalances.php`,
  `app/Http/Controllers/Business/{CustomerCreditController,CreditBookController,CustomerStatementController,CreditImportController}.php`,
  `app/Http/Requests/Business/Credit/`, `app/Policies/AccountEntryPolicy.php`,
  `app/Domain/Messaging/{AccountMessage.php,Actions/SendAccountMessage.php}`,
  `resources/js/components/customers/credit-card.tsx`, `resources/js/pages/business/credit-book/`,
  `resources/js/pages/business/customers/statement.tsx`; `packages/core/src/{credit-book,return-first}.ts`,
  `test-vectors/credit-book.json`; the till's `src/credit/`, `src/sale-rows.ts`, and changes to `src/app/pay.tsx`,
  `src/app/refund/[id].tsx`, `src/receipt/receipt.ts`, `src/messages/messages.ts`

## Context

Selling on credit to known customers, written in a paper book, is how many small Zimbabwean shops keep regulars.
The spec asks for that book in the system: a limit per customer, sales on account at the till (offline too),
payments against the account in any currency, statements, and an aging report so the owner sees who is late. Like
store credit (ADR 0032) it is money, so it must add up, be auditable, survive tills that are offline for days, and
never refuse a sale.

## Decision

### 1. The ledger (CRD-01)

- `account_entries` is append-only (trigger, ADR 0004), UUIDv7, tenant-scoped with row-level security. Kinds:
  `sale_charge`, `payment`, `refund_credit`, `void_reversal`, `opening_balance`, `adjustment`. A charge is positive
  (adds to what is owed); payments and credits are negative. Each entry stores its amount in the account currency
  and, when it was paid in another currency, the original amount and both stored rates; nothing is converted again.
- Each entry is unique on its source line (`source_type`, `source_line_id`), so uploading a sale twice writes once.
- `account_balances` holds the running total per customer and currency, kept in the same transaction as each entry
  by `AccountLedger::post` in one upsert statement. `php artisan credit:rebuild-balances` rebuilds it from the
  entries.
- `account_payments` is append-only and keeps each payment: the method, its reference, the money paid and what it
  came to in the account currency at today's rate.
- Only the server writes entries. Tills upload sales, refunds and voids as before, and the server writes the entries
  (`RecordAccountEntries`).

### 2. One account currency

Each customer's account is kept in one currency, chosen when credit is turned on. A sale, refund or payment in
another currency is converted once, when its entry is written, at the stored rate (the sale's, or today's for a
payment), and the entry keeps both amounts. The currency can change only while the balance is zero. The rules are
in `Money\CreditBook` and `@pos/core` `credit-book.ts`, with shared vectors in `test-vectors/credit-book.json`.

### 3. Selling on account and the limit (CRD-02, PAY-07)

- A customer has `credit_enabled`, `credit_currency`, `credit_limit_minor` and `credit_terms_days` (0 to 365).
- A charge is due its terms after the sale (`due_at`).
- **Flags, never refusals (ADR 0006).** A sale on account is always kept, and its charge is written whenever there
  is a customer. It is flagged in these cases:
  - `account_without_customer`: there is no customer, and no entry is written;
  - `account_not_enabled`: the customer's credit is off;
  - `account_customer_erased`: the customer's details were erased;
  - `account_not_allowed`: the cashier's role lacks `credit.sell`;
  - `account_currency_mismatch`: the sale was in another currency and was converted;
  - `account_over_limit`: the sale went over the limit, unless `sales.credit_approved_by_membership_id` names
    someone holding `credit.override`. That approval is audited as `sale.credit_limit_approved`.
- How much is still available is `CreditBook::available`: the limit, less the synced balance and this till's
  waiting entries. It is never below zero.

### 4. Payments, adjustments and the opening balance (CRD-03, CRD-07)

- **Payments** are recorded on the customer's page, by `RecordAccountPayment`.
  - Any currency the business uses, in part or in full, with a reference when the method asks for one (PAY-10).
  - The amount is converted at today's rate. Without a rate, the payment is refused.
  - Paying more than is owed leaves the customer in credit.
  - The form's key is the payment's id, so submitting twice writes once.
- **Adjustments** (`AdjustAccount`) add an entry with a note: a write-off, or a correction. Nothing already written
  changes.
- **The opening balance** (`SetOpeningBalance`) is what the paper book says, brought in once per customer.
  - It is dated the start of that Harare day and is due after the customer's terms.
  - A second opening balance is refused; a difference is an adjustment.

### 5. Refunds and voids (CRD-03, RET-03)

- **Refunds.** The part of a refund that the account paid goes back to the account first: what the account paid for
  the sale, less what earlier refunds put back, never more than is owed. `CreditBook::refundToAccount` and the wallet
  both use one shared rule, `ReturnFirst`.
  - The refund's `account` payouts become `refund_credit` entries.
  - A refund that returned less to the account is flagged `account_not_returned`.
  - The account is never change: `Settlement::giveChange` gives change only in cash or to the wallet.
- **Voids.** A void writes a `void_reversal` for each charge of the sale.

### 6. Rights, audit and erasure

- **Rights.**
  - `credit.sell`: sell on account. Owner, Manager and Cashier have it.
  - `credit.override`: approve going over a limit. Owner and Manager.
  - `credit.manage`: turn credit on, change the terms, record payments, adjust, bring in opening balances. Owner and
    Manager; it is also needed together with Manage customers.
  - Seeing the book takes Manage customers or View reports (`AccountEntryPolicy`).
- **Audit.** Every change is audited with the currency and amount only, never a name or number:
  `credit.settings_changed`, `credit.payment_recorded`, `credit.adjusted`, `credit.opening_balance`,
  `credit.opening_imported` and `sale.credit_limit_approved`. Each is shown in Activity under Customers.
- **Erasure (CUS-05).** A customer who owes, or is owed, cannot be erased.

### 7. The credit book report (CRD-06)

Customers ▸ Credit book shows what each customer owed at the end of any Harare day, from the entries that happened
by then, however late they synced (`CreditAging`).

- **Aging.**
  - Payments and other credits clear the oldest charges first.
  - What is left of each charge falls in 0 to 30, 31 to 60, 61 to 90 or over 90 days.
  - What is past its due date is overdue.
- **What it lists.**
  - Per account currency, never converted, with totals: owed, paid ahead, the age bands, overdue, and the number of
    customers.
  - Settled accounts are left out.
  - The entries of a merged customer count for the customer they were merged into.
  - Customers over their limit, and customers who paid ahead, are marked.
- **CSV.** The report downloads as CSV, with names a spreadsheet would read as formulas kept as text.

### 8. Statements (CRD-04)

A customer's statement covers whole Harare days. Without dates, it covers this month up to today.

- **What it shows.**
  - What was owed before the first day.
  - Each entry with its receipt number (sale, refund or voided sale) or its payment reference, the amount paid in
    another currency, its due date, and the running balance.
  - What is owed at the end, by age, and how much of it is overdue.
- **The page** is laid out to print. A print rule shows only the page marked `data-print-page`, so the browser's
  Print or Save as PDF gives a clean statement. No PDF library was added.

### 9. Messages (NOT-01)

From the statement page, a customer who agreed to messages can be sent:

- **the statement:** what they owe and how much is overdue, or that the account is settled or in credit;
- **an overdue reminder:** offered only when something is overdue, and refused otherwise.

Both go through `SendsBusinessMessages` and are logged as `account_statement` or `account_reminder`, without the
number or the text. A migration widens the allowed kinds; it is expand only.

### 10. Importing opening balances (CRD-07, MIG-07)

Credit book ▸ Import opening balances reads a CSV file, the same way the product import does (ADR 0022): UTF-8 or
Windows-1252, commas or semicolons, headers in any case.

- **Columns.** Phone and Owed are required. Name (for the reader), Date (empty means today), Currency, Limit and Days
  to pay are optional.
- **Matching.** Customers are found by mobile number in the business.
- **Turning credit on.** A customer without credit needs a Limit, which turns credit on in the row's currency, or in
  the main currency when the cell is empty.
- **All or nothing.** Every row is checked first. Unless every row is good, nothing is saved and each bad row is
  named with its row number. The checks are: the number, a repeated customer, the amount, the date, the currency,
  the limit and days, and an existing opening balance.
- **Saving.** Each row is saved through `UpdateCreditSettings` and `SetOpeningBalance`, so the form's rules and audit
  entries hold. One `credit.opening_imported` entry summarises the import.
- **Unlike the product import,** there is no stored preview. The file is small and loaded once, so checking
  everything before saving gives the same safety with less to keep. The limit is 2,000 rows and 1 MB.

### 11. The till (ADR 0025 slice 16)

Everything here shows only while `TillCredit` (synced as `feature.till_credit`) is on.

- **Sync.**
  - `account_balances` is a new stream, and the customers stream now carries the four credit columns. Both are in
    `infra/powersync/publication.sql` and `sync-config.yaml`, and `SyncStreamsTest` checks them.
  - Entries and payments never go to tills.
- **The balance.**
  - The till adds the synced balance to its own waiting account rows (`ACCOUNT_PENDING`): account tenders of its
    sales, account payouts of its refunds, and voids. This is `tillAccount`, built on `@pos/core` `creditAvailable`.
  - The balance is shown on the customer sheet, the receipt and the WhatsApp receipt: owed, in credit, or settled.
- **Pay.**
  - The Account method is offered when all of these hold: the flag is on, the customer's credit is on, and the
    cashier holds `credit.sell`.
  - It is offered only in the account currency and asks for no reference.
  - "Can still go on account: USD 25.00 · as of 10:42" shows under the tiles.
  - An amount beyond what is available opens a manager's PIN step. It lists only approvers with `credit.override`.
    The approver is saved as `credit_approved_by_membership_id`.
- **Refunds.** The account part goes back to the account first, then the wallet part to the wallet. The cashier may
  remove either; the server then flags the refund.
- **Taking payments on the till is not in this slice** (see Consequences).
- **Tests.** The pure parts are tested with vitest:
  - `tests/credit.test.ts`: `tillAccount`, `accountCheck`, `accountPendingParams`, the rights, the Account method,
    `accountBack`, and the sales row's columns and values (`saleInsert`);
  - `receipt.test.ts` and `messages.test.ts`: the account line and the flag labels.

### 12. Rollback

The credit book is turned off with flags and a redeploy. Data is never deleted, because an account is money
customers owe the shop.

- **Turn off the till side.** Set `TillCredit` to false: in `app/Features/TillCredit.php` for everyone, or
  `Feature::for($business)->deactivate(TillCredit::class)` for one business. At its next `GET /api/v1/device`, each
  till:
  - stops offering Account on Pay;
  - stops showing the balance;
  - stops sending refunds to the account first.

  Owners can also disable the Account payment method, or turn credit off per customer.
- **What tills upload afterwards.** Sales on account made offline before the switch-off still upload and are kept.
  Their entries are still written, so balances stay true, and they are flagged where a rule was broken.
- **Data already written stays.** The back office stays as it is: payments, statements and the report keep working,
  so the shop can collect what is owed. A customer with a balance still cannot be erased.
- **Never run `down()` in production.** `account_entries` and `account_payments` are append-only ledgers, and their
  triggers refuse deletes. The `down()` of `2026_12_28_000001_create_credit_book.php` and
  `2026_12_28_000002_add_account_message_kinds.php` is for local and test databases only. Mistakes are put right with
  an `adjustment`.
- **Sync.** To stop sending balances to tills, redeploy `sync-config.yaml` without the `account_balances` stream.
  Keep the table in `publication.sql`. The credit columns on the customers stream are harmless while the flag is off.
- **Redeploy.** The platform, with the flag change, and the PowerSync sync config if the stream changes. No till
  build is needed, because the till obeys the flags it downloads.

## Consequences

- The shop has its paper book in the system: limits checked offline, every entry traceable to a receipt or a payment,
  and statements and reminders it can send.
- An over-limit sale is possible offline, on two tills at once, and is caught after sync, not prevented. Shops that
  cannot accept that can keep the limit low or leave `TillCredit` off.
- **Taking a payment on the till** needs a new upload table and a cash movement, so that a cash payment is counted in
  the cash-up. It is carried forward to its own slice. Until then, payments are recorded in the back office.
- Interest, and statements sent on a schedule, are not built. The ledger and the message kinds already allow them.
- A wa.me hand-over cannot tell whether the message was sent; the log says `handed_over`.

Still to check in the browser:

- the credit card on a customer's page: terms, payment, adjustment, opening balance, light and dark;
- the report, its date and CSV;
- the statement, printed or saved as PDF, in Chrome and Edge;
- the import, with Excel and Google Sheets files;
- sending the statement and a reminder through wa.me.

Still to check on the emulator and tablet, with `TillCredit` on and the Account method enabled:

- selling on account under the limit and over it, with the PIN;
- a cashier without `credit.sell`;
- two tills going over the same limit offline;
- refunding a sale paid on account;
- the balance on the sheet, the receipt and the WhatsApp receipt;
- light and dark, font scale 1.3, and 360 × 640 dp.

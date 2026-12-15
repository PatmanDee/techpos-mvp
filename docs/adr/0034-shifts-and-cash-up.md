# 0034. Shifts and cash-up: floats, blind counts per currency, approvals and the office close

- Status: Accepted. Built and tests pass (Stage 6, slice 4: 4a the server, 4b the back office, 4c the till and till
  account payments). Not yet checked in the browser or on the emulator; the till part is behind `TillShifts`, off.
- Date: 2026-12-14
- Refines: [ADR 0002](0002-money-and-currencies.md) (a new money rule), [ADR 0003](0003-tenancy.md) (tenant tables),
  [ADR 0004](0004-identifiers-and-append-only-records.md) (append-only, UUIDv7),
  [ADR 0006](0006-sync-and-conflicts.md) (never refuse, flag), [ADR 0025](0025-till-app-design.md) (the till,
  slice 17), [ADR 0026](0026-refunds-voids-and-ledgers.md) (the cash ledger and the void window),
  [ADR 0033](0033-credit-book.md) (payments on account, now also taken on the till)
- Spec: SHF-01, SHF-02, SHF-04 to SHF-10; CRD-03; RET-06. SHF-03 (expenses) is slice 5,
  [ADR 0035](0035-expenses-and-simple-profit.md).
- Code: `apps/platform/app/Domain/Shifts/`, `app/Domain/Money/CashUp.php`, the migration
  `2026_12_29_000001_create_shifts.php`, `app/Features/TillShifts.php`,
  `app/Domain/Credit/Actions/RecordTillAccountPayment.php`, `app/Http/Controllers/Business/ShiftController.php`,
  `app/Http/Requests/Business/Shifts/`, `app/Policies/ShiftPolicy.php`, `resources/js/pages/business/shifts/`;
  `packages/core/src/cash-up.ts`, `test-vectors/cash-up.json`; the till's `src/shifts/`, `src/credit/payment.ts`,
  `src/credit/save.ts`, `src/app/shift.tsx`, `src/components/{ShiftBanner,AccountPaymentCard}.tsx`

## Context

A shop owner's first question at night is "is the cash right?". Zimbabwean drawers hold US dollars, ZiG and rand
side by side, often with notes too worn to bank. The spec asks for a shift per till: an opening float, cash paid in
and out with a reason, a count by note and coin per currency without the cashier seeing what is expected, a
difference that needs a manager over a threshold, and a summary the owner can read on WhatsApp. Tills are offline
for days, so every part has to work on the till alone, and the server has to check it again when it arrives.

## Decision

### 1. The records (SHF-01, ADR 0004)

Every shift table is a tenant table with `BelongsToBusiness`, row-level security, a cross-tenant test, and the
append-only trigger. Nothing is ever updated:

- `shifts`: a till's drawer from opening. Written once by the till.
- `shift_counts` and `shift_count_lines`: the opening float (`open`), counts during the shift (`mid`) and the close
  (`close`), by note or coin per currency, or one loose amount. **A shift is closed by its closing count, not by
  changing the shift.** The back office's close is a count of kind `office_close` (part 8).
- `cash_events`: pay-ins, pay-outs and drops with a reason code and an optional note, and opening the drawer with no
  sale (`no_sale`).
- `shift_results`: per currency what the server worked out when the close arrived (float, expected, counted,
  variance, threshold, over or not). The till never receives them.
- `shift_flags`: what was wrong, by source (`shift`, `shift_count`, `cash_event`, `account_payment`).
- `sales`, `refunds`, `sale_voids` and `account_payments` carry `shift_id`.
- `business_currencies` gets `cash_denominations` and `variance_threshold_minor`. Null means the defaults in
  `Shifts\CashDefaults` (USD 100 to 1, ZWG and ZAR 200 to 1; thresholds USD 1.00, ZWG 25.00, ZAR 20.00), cut to
  what the currency's smallest cash allows. They are set under Settings ▸ Currencies.

There is no foreign key from a count, event or flag to its shift, because a till's rows can arrive in different
uploads. A count or event whose shift is missing is kept and flagged `shift_missing`.

### 2. The cash-up rule (ADR 0002)

`Money\CashUp` and `@pos/core`'s `cash-up.ts` hold the one rule, checked against `test-vectors/cash-up.json`:
`counted` (notes times how many, plus loose), `expected` (float plus the shift's cash movements), `variance`
(counted less expected), `overThreshold` and `byMethod` (SHF-09). Every amount stays in its own currency: nothing in
a drawer is converted. `composer mutate` covers it.

### 3. What moves cash (SHF-02, SHF-04, SHF-10)

The server's `cash_movements` (ADR 0026) are the truth. Each carries the shift:

- cash tenders in, cash change out, cash refunds out, a void's cash reversed;
- pay-ins in, pay-outs and drops out (`RecordShiftActivity`); a no-sale moves nothing but is audited;
- cash paid on account in (part 7). An electronic payment on account is listed with the other methods.

The till works out the same sum from its own rows (`SHIFT_MOVEMENTS`), so expected cash is right offline.
Electronic methods are listed per method and currency on the summary, marked **unverified**: the shift does not
reconcile them (Stage 7 does).

### 4. Counting and closing (SHF-05, SHF-06, SHF-07)

- **Blind by default.** The cashier counts without seeing expected cash. Only someone with `shifts.see_expected`
  (Owner by default) sees it before submitting. When the till showed it, it is stored with the close as
  `expected`, and the server flags `expected_differs` if its own figure is different.
- **The threshold.** A currency whose difference is over its threshold needs someone with `approvals.give` to enter
  their PIN and a reason. Without that the close is kept and flagged
  `variance_unapproved`.
- **The close is kept whatever happens.** A second close of the same shift is flagged `already_closed`. A shift
  opened while the till's last one is still open is flagged `shift_overlap`.

### 5. Cash in and out (SHF-02, SHF-10)

Pay-in and pay-out need `cash.pay_in_out` (Owner and Manager). A drop needs `shifts.run`. A no-sale needs
`drawer.no_sale`. A cashier without the right can still do it **with the PIN of someone who has both that right and
`approvals.give`**. Done by someone without the right and without such an approver, it is kept and flagged
`cash_not_allowed`. Reasons are codes (`petty_cash`, `owner_withdrawal`, `bank_deposit`, `float_top_up`, `other`
with a note).

### 6. Sales, refunds and voids take the shift (RET-06)

A sale, refund, void or account payment written on the till takes the till's open shift in the same INSERT, with a
subselect (`OPEN_SHIFT_ID`), so it can never be in the wrong shift. While `TillShifts` is on, a sale that arrives
without a shift is kept and flagged `no_shift`. **The void window moves from the Harare day to the sale's shift:** a
void is allowed while the sale's shift is still open, with no 24-hour cap. A sale made before shifts keeps the old
same-day rule.

### 7. Payments on account taken on the till (CRD-03, amends ADR 0033)

ADR 0033 left this out until shifts existed. Now:

- **Who.** The till offers "Take a payment" on the customer sheet to anyone with `credit.sell`. The server flags
  `account_payment_not_allowed` if the person did not have it, and still posts.
- **The amount.** It can be paid in any accepted currency, by cash or any electronic method, with a reference when
  the method asks for one. It is converted once at today's rate into the account currency (`paymentAmounts`, the
  same rounding as `ExchangeRates::convert`). Both rates are stored and never worked out again.
- **On the server.** `RecordTillAccountPayment` posts the payment entry to whoever survived a merge and audits
  `credit.payment_recorded` with currency and amount only. A cash payment writes a cash movement into the shift.
  It flags `account_customer_missing` or `account_currency_mismatch` and posts nothing; it flags
  `account_customer_erased` or `account_not_enabled` and still posts.
- **On the till.** The payment counts in the customer's waiting balance until the server's copy comes back.
- **Sync.** This is the one change to ADR 0033's "never payments" rule. The new `account_payments` stream sends the
  till's own shop's payments, but only what the cash-up needs: id, shop, till, shift, method, currency, amount and
  times. **It never sends the customer, what was taken off the account, or the reference.**

### 8. The back office (SHF-08)

- **Sales ▸ Shifts.** Every shift with its shop, till, who opened it, open and close times, and the difference per
  currency. It can be filtered by shop, till, person, status, period and "over the threshold", and downloaded as
  CSV (one row per currency, with cells a spreadsheet would read as formulas kept as text). It needs `reports.view`.
- **One shift.** The page shows:
  - facts and flags;
  - each currency's float, movements, expected, counted and difference;
  - the approval;
  - the other methods, marked unverified;
  - every count, the cashiers, and the events.

  It prints, and Send on WhatsApp opens a wa.me link to the owner's number (SHF-08), in the person's own WhatsApp.
  If the owner has no number, the page says there is nothing to send. (Corrected 2026-12-15: this said "with no
  number". The till's own link, part 9, does have none.)
- **The office close.** For a till that was lost, broken or wiped with its shift open, someone with `reports.view`
  and `approvals.give` closes the shift with a reason. It is written as an `office_close` count carrying the shop,
  so the till hears of it, and it is audited. No cash is counted. A till close that arrives later is flagged
  `already_closed`.
- **The bell.** It warns about shifts open for more than 24 hours.
- **Activity.** It gains a Shifts area: opened (with the float), closed (with the difference), difference approved,
  closed from the office, pay-in, pay-out, drop and no-sale. Entries hold amounts and reason codes, never a note or
  a customer's name. An approval also holds the approver's staff name, like every approval entry.

### 9. The till (ADR 0025 slice 17)

- **Shift and cash** (More). Open with a float counted by note, count mid-shift, pay in or out, drop, no-sale, and
  close with a blind count. The manager's PIN and a reason are asked for over the threshold. The summary opens
  WhatsApp with no number.
- **The banner.** Sell shows a banner when there is no open shift, or when the shift is more than 24 hours old.
- **The flag.** All of this sits behind the Pennant flag `TillShifts` (`features.till_shifts`, sent in
  `GET /api/v1/device`), off. Shifts and their checks are recorded on the server whether the flag is on or not.

### 10. Sync

- **Upload.** Tills upload `shifts`, `shift_counts` and `shift_count_lines`, `cash_events` and `account_payments`
  through `SyncTable`, each idempotent by id.
- **Download.** Tills download their own shop's shifts, counts, lines, cash events and account payments (part 7),
  plus the counting columns of `business_currencies`. They never download `shift_results` or `shift_flags`.
- **Shared rows.** Both new tables are in both lists of `infra/powersync/publication.sql`.

### 11. Rights

| Permission | Who has it by default |
| --- | --- |
| `shifts.run` | Owner, Manager, Cashier |
| `cash.pay_in_out` | Owner, Manager |
| `shifts.see_expected` | Owner only |

All three are audited like any permission change. The back-office pages use `ShiftPolicy`: viewing needs
`reports.view`, and closing also needs `approvals.give`.

### 12. Rollback

Shifts are turned off with the flag and a redeploy. Nothing is deleted, because counts and cash movements are the
shop's record of its money.

- **Turn off the till side.** Set `TillShifts` to false: in `app/Features/TillShifts.php` for everyone, or
  `Feature::for($business)->deactivate(TillShifts::class)` for one business. At its next `GET /api/v1/device`, each
  till:
  - hides Shift and cash;
  - drops the banner;
  - stops the server flagging `no_shift`.

  Sales still take a shift if one is open. Voids then follow the old same-day rule for sales without a shift.
- **What tills upload afterwards.** Counts, events and payments made offline before the switch-off still upload,
  and are kept and flagged as usual.
- **Data already written stays.** The Shifts pages keep working, and an open shift can still be closed from the
  office.
- **Never run `down()` in production.** The shift tables and `cash_movements` are append-only, and their triggers
  refuse deletes. The `down()` of `2026_12_29_000001_create_shifts.php` is for local and test databases only.
- **Till account payments.** Turning off `TillCredit` hides "Take a payment". Payments already uploaded stay
  posted. A mistake is put right with an adjustment (ADR 0033).
- **Sync.** To stop sending shift rows or account payments, redeploy `sync-config.yaml` without those streams. Keep
  the tables in `publication.sql`.
- **Redeploy.** The platform with the flag change, and the PowerSync sync config if a stream changes. No till build
  is needed, because the till obeys the flags it downloads.

## Consequences

- **Owners can find a cashier who is often short.** The shifts list filtered "over the threshold" shows it.
- **A shift is a sequence of records.** Nothing is a status that someone edits, so two tills, or a till and the
  office, can never overwrite each other. The cost is that "is it closed?" is a query (`NOT EXISTS` a closing count).
- **The till and the server work out expected cash separately.** If they disagree, the shift is flagged, not
  refused.
- **Electronic tenders are listed but not checked.** Reconciling them waits for Stage 7.
- **Till payments leave less on the till than ADR 0033 promised.** Who paid what stays on the server, but the till
  now holds its own shop's payment amounts and methods.
- **The OpenAPI export reads ProcessUpload by signature only** (`AppServiceProvider::configureApiDocs`). Once
  shifts and till payments were added, Scramble's walk through the whole upload took the export past 1 GB. The
  upload's documented response is the same.

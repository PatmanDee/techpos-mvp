# 0036. Payments: checking tenders, statements, and prompts through Paynow and EcoCash

- Status: Accepted on 2026-12-16, with the recommended answers in section 13. Slice 1 is built and not yet seen in the
  browser; slices 2 to 5 are not built.
- Date: 2026-12-16
- Refines: [ADR 0003](0003-tenancy.md), [ADR 0004](0004-identifiers-and-append-only-records.md),
  [ADR 0006](0006-sync-and-conflicts.md), [ADR 0016](0016-plans-modules-and-licences.md),
  [ADR 0019](0019-payment-methods-fees-and-method-prices.md), [ADR 0025](0025-till-app-design.md),
  [ADR 0033](0033-credit-book.md) (account payments), [ADR 0034](0034-shifts-and-cash-up.md) (shift summary)
- Spec: PAY-02, PAY-03, PAY-10, PAY-11, PAY-12, LPV-06, SHF-09, sections 6.5, 9.4, 16 (integrations) and 18 (plans)

## 1. Context

Already built, and kept:

- Payment methods, currencies, "needs a reference", dated method prices and fee rules (ADR 0019).
- A reference on each sale tender, account payment and refund payout. A missing one is flagged `reference_missing`.
- The fee is stored on the tender when the sale is made, and profit uses it.
- The shift summary marks **every** electronic amount "unverified", because nothing can verify one yet.

So a cashier can type any reference, or the same one twice, and nobody is told. That is the loss this stage closes.

What the providers' own documents say (section 12 has the sources) shapes the design:

- Both providers can confirm only a payment **we** asked for. Neither documents a way to look up a payment a customer
  made straight to the shop's merchant code. Those payments (PAY-10) can only be checked against a statement.
- A Paynow message carries no currency, no timestamp and nothing against replay.
- Paynow's terms list, among prohibited activities, use "by payment processors to collect payments on behalf of
  merchants".
- EcoCash's payment request carries the shop's **merchant PIN**. Its notification's fields and signature are not
  documented.

## 2. Decision in short

1. **Checking comes before prompting.** The check page and the statement import need no provider, so they come first.
2. **A sale is never refused, held or changed** because of a payment check. Checks are separate records beside it.
3. **Paynow is the first provider.** Each shop uses its own Paynow account. ZimOrbit never holds shops' money.
4. **EcoCash direct waits** until EcoCash answers section 12 in writing. Its adapter has a contract and a fake only.
5. **Paynow is its own payment method**, with the new key `paynow`, off at start. Money through Paynow lands in another
   place, with other fees, than money paid to the shop's EcoCash merchant code. One tile for both would give wrong fees
   and make neither statement match.

## 3. Records

| Table | Kind | Holds |
| --- | --- | --- |
| `payment_checks` | Tenant, append-only | Every decision on a tender: result, how, provider record, reason, who, when |
| `payment_check_states` | Tenant, mutable, one row per checked tender | The decision in force. Unique on the tender and on the provider record |
| `provider_records` | Tenant, append-only | Money a provider or statement says arrived: method, currency, amount, reference, time, source |
| `statement_imports` | Tenant | One per file: method, currency, period, counts, who. The file itself is deleted |
| `provider_connections` | Tenant | A shop's link to a provider, for one currency. Credentials encrypted |
| `payment_requests` | Tenant, append-only | A prompt: the till's id, the intended sale and tender, amount, currency, trace number |
| `payment_request_events` | Tenant, append-only | Each status a prompt reached, and from what |
| `provider_messages` | Tenant, append-only | Every request, answer and webhook, with secrets and phone numbers removed |
| `webhook_routes` | Global | Hash of a webhook address's secret part, to its business and connection. Nothing else |

- A tender is a `sale_tenders` or `account_payments` row. No state row means **unverified**, so old sales need no backfill.
- The unique provider record is what stops two people, or two jobs, using one payment for two sales.
- Every tenant table gets row-level security and a cross-tenant test that expects failure.
- `payment_methods.checked` (new) says whether a method's tenders are checked. `sale_tenders` itself does not change.
- References are compared without spaces or punctuation and in capitals. Reuse is worked
  out when the page is opened; add an index on that form if a large shop finds it slow.

## 4. Results

| Result | Meaning | Who sets it |
| --- | --- | --- |
| unverified | Nothing known yet | Nobody; the start |
| confirmed | A provider record matches | The system, or a person with a reason |
| accepted | Checked by a person without a record, such as on the merchant phone | A person, with a reason |
| not received | The money did not come | A person, with a reason |
| reversed | Was confirmed; the provider later refunded or disputed it | The system |

- Any decision can be undone with a reason. Undoing adds a row; nothing is edited.
- "Not received" does not change the sale, the cash-up or profit. Counting it as a loss belongs with bad debts (Stage 10).
- Exchange tenders move no money and are left out. A voided sale's tender is listed apart, because the money may still
  have to go back.

## 5. Matching

A match is automatic only when method, reference, currency **and** amount are equal, the times are within 3 days, and
there is exactly one tender and one record. Anything else is for a person:

| What differs | What happens |
| --- | --- |
| Amount | Stays unverified, shown as "Amount differs" with both amounts and the difference. Matched only by hand, with a reason |
| Currency | Stays unverified, "Currency differs". No conversion is made. Matched only by hand, with a reason |
| Reference not found | Stays unverified. Records with the same amount, currency and day are suggested, never matched |
| Same reference on two tenders | Both flagged "Reference used more than once", with both cashiers and receipts |
| Record with no tender | Listed as "Money with no sale" |

- The comparison and the totals by result live in one place, `App\Domain\Money\Payments\PaymentMatch`, with the new
  vectors `test-vectors/payment-match.json`. It is in PHP only, since tills never match. `composer mutate` covers it.
- Stored amounts, rates and fees are never recomputed. A statement's real fee is shown beside the stored one.
- **Statements (CSV).** Layouts are not documented, so the user says which column is which and the choice is kept per
  method. Rows are previewed first. A row already imported is skipped, so overlapping files are safe. Names and phone
  numbers are not stored, and the file is deleted after import, with the daily clean-up as the second try.

## 6. Providers

- Contracts in `Domain/Payments/Contracts`: `PromptsPayments` (ask, look up) and `ReadsProviderNotices` (check a
  signature, read a notice). `FakePaymentProvider` can pay, refuse, delay, time out, repeat and answer out of order.
- Outside production the fake is bound. A live connection needs the production environment **and** its own setting. Tests
  fail on any real HTTP call.
- **Credentials** are typed by the owner in the back office, encrypted, and never shown again, logged, audited or synced.
  The page says only "Set on 3 January by …".
- **One connection, one currency.** Paynow's messages do not name one, so the owner states it.
- **Asking.** The request is saved before the call, with our own trace number. If the answer is lost, we look the trace
  up. We never send the prompt again to find out.

## 7. Webhooks

`POST /webhooks/paynow/{secret}`, outside the session and API groups, rate limited.

1. The hash of `{secret}` gives the business and connection. Unknown: 404, nothing stored.
2. The signature (SHA-512 with the integration key) is checked in constant time. Wrong: 400, counted, nothing changed.
3. The message is stored once per connection by its hash, the answer is 200, and a queued job does the rest.
4. **A notice is a hint, not proof.** The job asks Paynow for the status, as its documents advise, at the poll address
   from Paynow's own signed first answer, and only on Paynow's host.

| Case | Result |
| --- | --- |
| Repeated | Same hash: 200, nothing new |
| Late, or before the sale has synced | The request is confirmed now, and the tender when its sale arrives |
| Out of order ("Sent" after "Paid") | The status asked for in step 4 wins, so an old message cannot undo a payment |
| For another business | The signature fails against this connection. Signed, but not one of its requests: stored, flagged, ignored |
| Amount differs from the request | Not confirmed; "Amount differs" |
| Never comes | A job looks up open requests for 24 hours, then leaves them unverified |
| Business suspended, or flag off | Still processed, because the money is real |

## 8. What people see

**Cashier.** The EcoCash, card and transfer tiles work as today. With Paynow on and the till online:

- Choose Paynow, type the customer's number and press "Send request". The till waits up to 90 seconds.
- Paid: the reference fills itself and the sale can be completed.
- Refused, timed out or offline: "Record the reference instead" (PAY-10), or another way to pay.
- If a request is still open and the cashier takes another payment, the till warns that the customer could pay twice.

**Owner.** Sales ▸ Payment checks:

- totals per method and currency, by result, and unverified amounts by cashier (LPV-06);
- filters by shop, cashier, method, result and period, and CSV;
- one payment with its receipt, history and the actions;
- "Money with no sale" and "Reference used more than once".

The shift summary splits each method into confirmed and unverified. The bell warns of payments unverified for more than
3 days and of reused references. Stage 8 sends the same figures in the daily summary.

**Who may.**

| Action | Permission | Starts with |
| --- | --- | --- |
| See checks; match, accept, mark not received, undo; import a statement | new `payments.reconcile` | Owner, Manager, Accountant |
| Connect a provider; choose which methods are checked | `payments.manage` | Owner |
| Send a request at the till | `sales.sell` | As today |

Nobody but an Owner may accept, or match by hand, a tender from a sale they made themselves. Nor may they undo a
decision on one, or they could clear someone else's "not received".

## 9. Offline, late sync, two devices

| Feature | Offline | Sync days late | Two devices or people |
| --- | --- | --- | --- |
| Reference at the till | Works as today; unverified | Judged by the sale's own time, not its arrival | The same reference on two tills: both kept, both flagged |
| Checks (office) | Needs a connection | The tender appears when it arrives. Shops with tills still to sync are named | The first saves; the second is told who decided and sees the new state |
| Statement import | Needs a connection | Unmatched records wait and are tried again as sales arrive | Overlapping files add each row once |
| Payment request | Not offered; record the reference | The result waits on the server for the sale | Each request has its own id; a repeated id returns the first answer |
| Webhook | Not applicable | Waits for the sale, as above | Stored once; a row lock lets one job apply it |
| Method or connection changed | Till uses what it last synced | The sale is kept, never refused | Last save wins; both audited |

## 10. Flags, plans, audit

- **Pennant:** `PaymentChecks`, `StatementImport`, `PaymentRequests` (server) and `TillPaymentRequests` (till), all off.
- **Plan:** a new module `payments`, on Shop and Business. The spec's plan table puts mobile money reconciliation on
  Shop. Every plan still records references and sees unverified amounts on the shift.
- **Audit:** `payment_check.confirmed`, `.accepted`, `.not_received`, `.undone` (automatic matches are one entry per run),
  `payment_statement.imported`, `payment_connection.saved`, `.removed`, and `payment_method.updated` for `checked`.
  Never a credential, name or phone number. New prefixes go in Activity under Money.

## 11. Slices and rollback

| Slice | What | Needs from outside |
| --- | --- | --- |
| 1 | Checks by hand: the records, `checked`, the page, reused references, accept / not received / undo, the shift split, the permission and module | Nothing |
| 2 | Statement import, matching rule and vectors, suggestions, money with no sale | A real sample statement |
| 3 | Provider core: contracts, fake, connections, requests, webhooks, look-ups. Server only, tests only | Nothing |
| 4 | Paynow adapter in test mode, and requests at the till | A Paynow test integration |
| 5 | EcoCash direct | EcoCash's written answers and approval |

**Rollback.** Turn the slice's flag off: the till and office go back to today's behaviour, and sales are untouched. Every
migration only adds, and stays in place. Webhooks and look-ups keep running for requests already sent. Removing a
connection stops new requests and keeps the records.

**Slice 1 as built.**

- `payment_checks` and `payment_check_states` name a tender by `tender_type` (`sale` or `account`) and `tender_id`.
  `CheckedTender` is a read-only query over `sale_tenders` and `account_payments`, not a table.
- Undoing removes the state row and adds an `undone` check that names the one it takes back, once. An undo from an old
  page is refused. The same submit twice writes once.
- A reference counts as reused only within one method, and voided sales do not count: a sale voided and rung up again
  may carry the same one.
- Today only `accepted` and `not_received` exist. `confirmed`, `reversed` and provider records come with slice 2.
- On the shift, the split is of what was taken, before refunds. With the flag off the summary is exactly as before.
- Turn it on for one business with `Feature::for($business)->activate(App\Features\PaymentChecks::class)`.

## 12. What the providers say, and what to get

Read on 2026-12-16 at `developers.paynow.co.zw`, `www.paynow.co.zw` and `developers.ecocash.co.zw`.

**Confirmed, Paynow**

- Mobile requests support EcoCash, OneMoney, InnBucks and O'mari. The integration must have each method switched on.
- A status message has the reference, amount, Paynow reference, status, poll address and hash. After an HTTP error it is
  sent again up to ten times. A look-up by our own trace number (32 characters at most) exists.
- A new integration starts in test mode, with test numbers. Paynow sets it live after one successful test.
- Listed fees: EcoCash and OneMoney 2.5%; Visa and Mastercard 3.5% + 50c. No set-up fee.
- EcoCash and OneMoney settle one day later. Accounts not yet "Verified" settle weekly, on Tuesday.

**Confirmed, EcoCash**

- A free sandbox with self sign-up. Live access needs a registered merchant account, completed tests and approval.
- Payment, look-up and refund exist, with USD and ZWG. Only "Charged" and "Refunded" are named as results.

**Not confirmed**

- Paynow: whether ZiG is supported and how; documents needed; a refund API; a statement export; whether a platform may
  run many shops' integrations; whether values are trimmed before hashing (its own examples differ).
- EcoCash: live addresses and fees; the notification's fields, signature and retries; the other results; how the
  merchant PIN is handled live; whether one platform may act for many shops; a statement export. Its main site and
  terms refused automated reading.
- OneMoney: its own merchant API was not researched. Through Paynow it is covered.

**To get**

1. Paynow: a merchant account, verified; one test integration per currency with EcoCash and OneMoney on. The key is
   typed into the app by the owner, never sent in a message.
2. Paynow, in writing: may shops each use their own integration inside ZimOrbit? Is ZiG supported, and as a separate
   integration? Is there a refund API or a statement export?
3. EcoCash: a developer account and a registered merchant account. In writing: the "not confirmed" points above.
4. One real EcoCash merchant statement and one Paynow export, as CSV, with names and numbers removed.
5. Company papers are likely to be asked for (registration, tax clearance, directors' IDs, bank letter). Neither provider
   publishes a list, so ask each for theirs.

## 13. Decisions by the product owner

On 2026-12-16 the product owner asked to continue with the recommended answers.

| # | Question | Answer |
| --- | --- | --- |
| 1 | Paynow first, each shop with its own account, and EcoCash direct only after its written answers? | Yes |
| 2 | Paynow as its own tile, apart from the EcoCash merchant-code tile? | Yes |
| 3 | Which methods are checked at start? | EcoCash and OneMoney. Card, transfer and own methods can be switched on |
| 4 | Who may check payments, and may people check their own sales? | Owner, Manager, Accountant; only an Owner their own |
| 5 | Which plans? | Shop and Business |

## 14. Consequences

- Slices 1 and 2 cut the risk of invented references before any provider agreement exists.
- A merchant-code payment is confirmed only as often as someone imports a statement.
- A wrong currency on a Paynow connection cannot be detected from its messages. The set-up page must say so.
- Holding a shop's EcoCash merchant PIN would be a serious duty. That is the main reason slice 5 waits.
- Not in this stage: refunds sent through a provider, InnBucks and O'mari direct (PAY-04, P2), card pages, and shops
  paying their ZimOrbit subscription.

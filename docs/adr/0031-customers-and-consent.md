# 0031. Customers and consent

- Status: Accepted. Built and tests pass (Stage 6, slice 1). The back office is not checked in the browser yet; the
  till part (behind `TillCustomers`) is not checked on the emulator or tablet yet.
- Date: 2026-12-14
- Refines: [ADR 0002](0002-money-and-currencies.md) (a new money rule), [ADR 0003](0003-tenancy.md) (tenant tables),
  [ADR 0004](0004-identifiers-and-append-only-records.md) (append-only, UUIDv7),
  [ADR 0006](0006-sync-and-conflicts.md) (never reject a sale, flag it), [ADR 0025](0025-till-app-design.md) (the
  till, slice 14), [ADR 0030](0030-open-tickets.md) (tickets carry the customer)
- Spec: CUS-01 to CUS-05; POS-07 (attach a customer); POS-12 (price levels); TKT-02 (merging)
- Code: `apps/platform/app/Domain/Customers/`, `app/Domain/Money/CustomerSpend.php`, the migration
  `2026_12_25_000001_create_customers.php`, `app/Features/TillCustomers.php`,
  `app/Http/Controllers/Business/{CustomerController,CustomerGroupController}.php`, `app/Policies/CustomerPolicy.php`,
  `resources/js/pages/business/customers/`, `SyncTable::Customers` and `CustomerConsents`, `infra/powersync/`;
  `packages/core/src/customer-spend.ts`, `test-vectors/customer-spend.json`; the till's `src/customers/` and
  `src/components/CustomerSheet.tsx`

## Context

Shops want to know who buys what, give regulars their price level, and print a buyer's TIN or VAT number on a tax
invoice. Stage 6 builds a wallet, a credit book and messages on top of the customer record, so the record and the
consent behind it come first. Zimbabwe's Cyber and Data Protection Act needs consent to keep someone's details,
separate consent for messages, a record of both, and a way to hand over or erase the data. Tills add customers
offline, sometimes the same person on two tills.

## Decision

### 1. The record

`customers` (tenant table, `BelongsToBusiness`, row-level security, UUIDv7):

- A **name** and a **mobile number** are required. The number is stored in E.164 through `PhoneNumber` (Zimbabwe
  mobiles from 07…, 2637…, +2637…; other countries with + or 00). A landline goes in the notes.
- Optional: email, address, TIN and VAT number (digits, the ONB-02 lengths; a VAT number needs a TIN), notes, a
  **group** and an own **price level**.
- The phone is unique in the business across every row, archived ones included (a partial unique index where the
  phone is not null), so one number is one customer.
- `archived_at` hides a customer from lists and tills' search; Restore brings them back. Nothing is deleted.
- `created_via` (backoffice or till), who added them, and for a till the device and the device time.

### 2. Consent (CUS-02)

- Two purposes: `details` (keep the record) and `messages` (receipts, news). Adding a customer needs `details`;
  `messages` starts off unless asked for.
- Every change is a row in the append-only `customer_consents` log (trigger-enforced): purpose, given or withdrawn,
  source (till, backoffice, erasure), who, which device, the device time, and the version of the words read out
  (`v1`). The customer row caches the consent in force (`consents_details`, `consents_messages`): the newest by device
  time, then by arrival, then by id.
- The till reads the words out from two switches; the back office has the same switches when adding and "Change
  consent" on the customer's page.

### 3. Groups and price levels (CUS-04, POS-12)

- `customer_groups`: a name (unique among active groups) and an optional price level; archive and restore.
- The level a customer buys at (`CustomerPriceLevel`): their own active level, else their active group's active level,
  else Retail. A merged customer uses the one they were merged into.
- Attaching a customer switches the cart to that level **with no approval**. Taking them off goes back to Retail
  unless the cashier may change levels.
- The server's approval check (`CheckApprovals`) accepts a sale at the level its customer buys at, read as the
  customer is now (as roles are). Any other level without the right or an approver is flagged `approval_missing` as
  before.

### 4. History and spend (CUS-03)

- `sales.customer_id` is set when the sale is made and never changed. The sale stores only the id, never a copy of the
  name.
- **Spend is a money rule**, `Money\CustomerSpend` (PHP) and `customerSpend` (`@pos/core`), with shared vectors in
  `test-vectors/customer-spend.json`: every sale at its **stored** rate, refunds taken off at theirs, summed exactly in
  the base currency and rounded once, half up; plus the net per currency. Voided sales are left out. The base
  currency at any rate but 1, or a rate that is not a positive decimal, is a `MoneyRuleViolation`.
- The back office shows the full history, 20 to a page. The till shows the spend and the last five purchases from the
  sales it holds.

### 5. Export and erasure (CUS-05)

- **Download data**: one JSON file (profile, consents, purchases), audited as `customer.exported`.
- **Erase**: owner only (the new owner-only permission `customers.erase`), with the password and the customer's name
  typed. The personal fields are cleared, the phone is freed, withdrawn consents with source `erasure` are added, and
  `erased_at` is set. The row stays so sales still point at something; every row merged into it is cleared too. From
  Stage 6 slice 2, erasing is refused while a wallet or credit balance is not zero.
- Audit entries about customers carry no personal data. Activity looks names up live and shows "Erased customer" once
  erased.

### 6. Tills and sync

- **What a till gets** (`sync-config.yaml`): id, name, phone, TIN, VAT number, group, own level, the two consents,
  `merged_into_id` and `archived_at`; and the groups. Never email, address or notes; erased customers are not sent.
  Archived and merged rows are sent so older sales still show a name; search leaves them out.
- **What a till sends**: only new customers and consents (PUT). PATCH and DELETE are refused `append_only`. Edits
  happen in the back office; per-field last-write-wins can come later.
- **Offline**: quick-add writes the customer and both consents in one local transaction when the customer is added,
  so they exist even if the cart is cleared, and the upload queue sends them before the sale that names them. The
  consents carry the customer's device time (`HEADS` in `upload-items.ts`). `customer_consents` is an insert-only
  table on the till.
- **Two tills, one number**: the first to arrive keeps the phone. The later customer is stored with no phone and
  `merged_into_id` set, its consents are recorded on the kept customer, and the upload is
  flagged `duplicate_phone`; audited as `customer.merged`. Its sales count as the kept customer's.
- **A sale whose customer is missing** is kept and flagged `customer_missing` (never rejected). A consent for an
  unknown customer is refused `unknown_customer`.
- **Tickets** keep `customerId` in their cart. Two tickets for different customers are not merged on the till.

### 7. Back office

- A **Customers** group in the sidebar after Stock: All customers, Add a customer, Groups.
- List: name, phone, group or level, spend in the base currency, last purchase, messages; search by name or phone;
  filters by group and active or archived; sortable.
- One customer's page: details, spend (base and per currency), purchases, consent history, and Edit, Archive or
  Restore, Change consent, Download data, Erase.
- `customers.manage` covers all of it except erasing. Activity has a **Customers** area.

### 8. Flags

The till part is behind the Pennant flag `TillCustomers` (`features.till_customers` on `GET /api/v1/device`), off
until the emulator and tablet check. The server takes customers and consents whether or not it is on, since a till may
have added one before it was turned off. The back office needs no flag.

## Consequences

- Wallet (slice 2) and credit (slice 3) hang off `customers`; erasure gains the zero-balance check then. Messages
  (NOT-01, NOT-05) will read `consents_messages` and log against the customer.
- A till keeps every active customer in memory for search. Fine for a few thousand; a shop with far more will need
  paged search on the till later.
- The till's spend is only what that till holds, which can be less than the back office's.
- An erased customer's sales stay in reports as "Erased customer".

# 0035. Expenses and simple profit: one ledger, stored rates and costs, and what is not known said plainly

- Status: Accepted. Built and tests pass (Stage 6, slice 5). The pages were seen in the browser, but not yet with
  expenses in them. The till part is behind `TillExpenses`, off, and not yet checked on the emulator.
- Date: 2026-12-15
- Refines: [ADR 0002](0002-money-and-currencies.md) (a new money rule, with an exception to shared vectors),
  [ADR 0003](0003-tenancy.md) (a tenant table), [ADR 0004](0004-identifiers-and-append-only-records.md)
  (append-only, UUIDv7), [ADR 0006](0006-sync-and-conflicts.md) (never refuse, flag),
  [ADR 0016](0016-plans-modules-and-licences.md) (a new module), [ADR 0025](0025-till-app-design.md) (the till,
  slice 18), [ADR 0027](0027-stock-levels-and-adjustments.md) and [ADR 0028](0028-suppliers-goods-received-and-weighted-average-cost.md)
  (the cost on each stock movement), [ADR 0034](0034-shifts-and-cash-up.md) (cash paid out of the till)
- Spec: EXP-01, EXP-03, SHF-03. EXP-02 (recurring expenses) is phase 2.
- Code: `apps/platform/app/Domain/Expenses/`, `app/Domain/Profit/`, `app/Domain/Money/SimpleProfit.php`, the
  migration `2026_12_30_000001_create_expenses.php`, `app/Features/TillExpenses.php`,
  `app/Http/Controllers/Business/{ExpenseController,ProfitController}.php`, `app/Policies/{ExpensePolicy,ProfitPolicy}.php`,
  `resources/js/pages/business/expenses/`, `resources/js/pages/business/profit.tsx`,
  `test-vectors/simple-profit.json`; the till's `src/shifts/` and `src/components/CashForm.tsx`

## Context

A shop owner wants to know what is left after the stock, the rent and the transport are paid. Much of the spending is
cash from the drawer, in whichever currency is there, and some of it never reaches a book. A profit figure that
quietly treats an unknown cost as zero, or changes when today's rate changes, is worse than none.

## Decision

### 1. The records (EXP-01, ADR 0004)

`expenses` is one append-only tenant table with row-level security. Each row holds:

- the shop, or none for an expense of the whole business;
- a category from a fixed list: rent, electricity, transport, wages, airtime and data, stock-related costs, other;
- the currency and amount in minor units, and the stored rate;
- how it was paid, the Harare day it counts on, and a note;
- who recorded it, the till pay-out it came from, and the receipt photo.

The database allows one expense per pay-out and one reversal per expense, so two people doing the same thing at once
get one row.

### 2. Paid from the till (SHF-03)

- **One row, one movement.** On the till, "Expense" is a reason for a pay-out, with a category. The till saves one
  `cash_events` row with two new columns, `expense_category` and `rate`. The pay-out moves the cash, as in ADR 0034.
  The server makes the linked expense and writes no second cash movement.
- **Stock bought with till cash** has its own reason, "Stock bought". It is not an expense: it counts as cost of goods
  when the stock is sold.
- **Flags, never refusals.** The flags show on the shift.

| What arrived | What the server does | Flag |
| --- | --- | --- |
| No category, or one it does not know | Keeps it as "other" | `expense_category_missing` |
| No rate, or one it cannot use (zero, or not 1 for the base currency) | Uses the rate in force at that time | `expense_rate_missing` |
| No rate, and the business had none either | Keeps the pay-out and makes no expense; the office can record it later | `expense_rate_missing` |

- **Kept on every plan.** A till's expenses are recorded whatever the plan; the plan decides only who can see them in
  the office.

### 3. Recorded in the office

- **Paid outside the till.** Insights ▸ Expenses ▸ Add an expense: any enabled currency, any day up to today, with the
  rate in force at the end of that day. If the business had no rate yet on that day, today's rate is used and stored.
- **Duplicate warning.** The same currency and amount, for the same shop or the whole business, within a day either
  side, gives a warning. The same button then saves it anyway.
- **An older pay-out.** The Expenses page lists till pay-outs with the reason petty cash or other that are not
  expenses yet. "Record as expense" does it once per pay-out, on the pay-out's own day. Owner withdrawals, bank
  deposits, stock bought and drops are never offered and never accepted.
- **Corrections.** An expense is never edited. Reversing writes a row with the opposite amount, the same rate and the
  same day, and needs a reason. It never moves till cash; money put back in a drawer is a pay-in on the till.
- **Receipt photos.** Optional, and only while adding the expense in the office, because the row cannot change later.
  They are resized to at most 1,600 pixels, saved as WebP on the private disk (`POS_RECEIPTS_DISK`, the local disk by
  default), and served through a signed-in page, never a public URL. Photos from the till need an offline file queue
  and come later.

### 4. The profit rule (EXP-03)

`App\Domain\Money\SimpleProfit` is the one function:

> Sales without VAT − refunds without VAT − sales left out − cost of goods − payment fees − expenses − stock losses

| Line | What goes in |
| --- | --- |
| Sales, refunds | The total less VAT, each at its own stored rate. A refund counts on its own day. |
| Cost of goods | The cost stored on each sale's stock movement, less the cost of goods put back by a refund. |
| Payment fees | The fee stored on each tender, at the tender's rate. |
| Expenses | Each at its stored rate, on the day it was paid. |
| Stock losses | Damaged, expired, theft, other, corrections and count differences, at the stored cost. |

- **Days and currency.** Harare days; the business's base currency; stored rates only. Each line is rounded once and
  the profit is worked out from the rounded lines, so the page always adds up.
- **Voided sales** are left out completely, with their cost, fees and refunds.
- **A damaged return** moves no stock, so its cost stays in the cost of goods. It is not a stock loss as well.
- **Opening stock** is not a loss. Own use is shown but not subtracted: it is the owner's drawing, not a cost of
  trading.
- **Unknown costs are never zero.** A sale line with no known cost, and whatever was refunded of it, is taken out and
  shown as its own line. The page says "This profit covers 92% of sales" (rounded down) and lists the items. A cost
  typed in later counts for later sales only.
- **Surcharges and payment method discounts** are income or a reduction with no cost of goods, so they always count. A
  custom amount has a cost nobody entered, so it is left out and listed.
- **A refund whose sale has not arrived yet** counts only for goods put back in stock at a known cost.
- **Unusable rates.** A sale or refund with a rate of zero, or against another base currency, is left out and counted
  on the page.
- **Cash rounding is not in the formula.** It is small and either way; Stage 10 reports it with cash differences.

**Exception to shared vectors.** ADR 0002 asks for every money rule in PHP and TypeScript with the same vectors. No
till ever works out profit, so this rule is in PHP only, and `test-vectors/simple-profit.json` is marked server only.
If a till ever shows profit, it gets a TypeScript twin and the vectors become shared.

### 5. The profit page

- A period (today, yesterday, this week, this month so far, last month, or any days) and a shop or all shops.
- **Whole-business expenses** count only under All shops and are never split between shops. One shop's page says how
  much is not included.
- **Late tills.** An upload can change a past day. The page names the active tills that have not synced since the
  period ended (`devices.last_sync_at`), or, while the period is still running, those not heard from today.

### 6. Rights and plan

| Page or action | Right needed |
| --- | --- |
| Pay an expense from the till | `cash.pay_in_out`, or a manager's PIN, as before |
| See expenses and receipts | `expenses.manage` or `reports.view` |
| Add, record and reverse | `expenses.manage` (new; Owner and Manager, also added to existing businesses) |
| See profit | `reports.view` and `costs.view`, both |

The new module **Insights** is in the Shop and Business plans, not Free or Stock only. It covers the profit page and
office expenses, and is checked only through `Entitlements`. Without it, `expenses.manage` is hidden on the Roles page.

Every expense and reversal has an audit entry with the currency, amount and category, shown in Activity under
Expenses. The note and the photo are never in the audit log, because people write names in them.

### 7. Offline, late and two devices

| Question | Answer |
| --- | --- |
| What happens offline? | Till expenses are saved on the phone. Office expenses and profit need a connection. |
| What if sync is days late? | The expense keeps its own day and rate. The profit page names tills that may have more to send. |
| What if two people change the same thing? | One expense per pay-out and one reversal per expense; the second person sees the first's result. |

**Sync.** Only `cash_events.expense_category` and `cash_events.rate` were added to the sync config. The `expenses`
table and profit never go to a till. The publication already lists `cash_events`, so it does not change.

### 8. Rollback

Nothing is deleted, because expenses are the shop's record of its money.

- **Turn off the till side.** Set `TillExpenses` to false in `app/Features/TillExpenses.php`, or
  `Feature::for($business)->deactivate(TillExpenses::class)` for one business. At its next `GET /api/v1/device`, the
  till drops "Expense" and "Stock bought" from its pay-out reasons. No till build is needed.
- **What tills upload afterwards.** Expenses paid offline before the switch-off still upload and are kept.
- **Hide the office side.** Take Insights out of a plan (Operator ▸ Plans). Expenses and Profit disappear and their
  routes refuse; the rows stay and come back with the module.
- **Going back to the previous release.** It ignores the new table, columns and module. But it does not know the two new
  pay-out reasons and fails on a shift that has one. So go back only if no till has recorded one yet. After that,
  keep this release and turn off the flag and the module instead.
- **Never run `down()` in production.** `expenses` is append-only and dropping it loses the record. The `down()` of
  `2026_12_30_000001_create_expenses.php` is for local and test databases only.
- **Sync.** To stop sending the two columns, redeploy `sync-config.yaml` without them.

## Consequences

- **The figure can be trusted, or it says why not.** It never changes because a rate or a cost price changed later,
  only because a till sent something late, and the page says when that can happen.
- **A shop that does not enter cost prices sees a low percentage, not a high profit.** The list of items tells the
  owner what to fix.
- **Wrong expenses leave two rows.** The list shows them as one reversed line.
- **Profit is not cash.** Stock bought, owner withdrawals and credit sales not yet paid make the two differ. Cash
  differences and bad debts are not in the figure until Stage 10.
- **Sums are done in the database per currency and rate** and converted once, so a month is a few grouped queries. An
  index on `stock_movements (business_id, reason, occurred_at)` serves the losses.

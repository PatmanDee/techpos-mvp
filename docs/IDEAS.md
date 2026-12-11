# Ideas

Ideas from the product owner, kept so they are not lost. An idea moves into
[ROADMAP.md](ROADMAP.md) and an ADR once it is decided and scheduled. Newest first.

## 2026-11-27: Profit and loss, stock profit and discount insights

**Status: accepted, built across stages.** Stage 3a is built ([ADR 0017](adr/0017-catalogue-products-prices-and-vat-rates.md)):
cost price per variant, margin after VAT, and the below-cost warning.

The owner enters the buying price per unit and the selling price, and sees how the business is
really doing: profit per item, per day and per shop, what discounts cost, and where stock is lost.
The spec already plans much of this (cost price on items, weighted average cost on receiving, "simple
profit" in 6.10, gross profit by item and category in reports). Its first problem statement is
"Profit is invisible", so profit becomes a headline of the product: *know what you made today*.

### Rules

1. **A sale keeps its cost.** Each sale line stores the unit cost at the time of the sale, as it
   already stores its price and tax rate, so a day's profit never changes when costs change later.
   **The server assigns the cost when the sale arrives**, from the weighted average cost as it stood
   at the sale's device time (the stock ledger is append-only, so that cost can be worked out even
   when a till syncs days later). Cost prices never go to the tills; only people with "view cost
   prices" see them.
2. **VAT is not revenue.** Profit uses sales excluding VAT, so a VAT-registered shop does not see
   profit that belongs to ZIMRA.
3. **One currency for profit.** Costs are held in the base currency; each sale counts at the rate
   stored on it (ADR 0002, never recomputed). Later: a pricing check that flags ZiG prices that have
   fallen below cost at today's rate.
4. **Discounts are lost revenue.** Line and cart discounts are already stored on sales. Add:
   discounts by cashier, item, shop and day (amount and share of sales), profit lost to discounts,
   and sales made below cost (by a discount or a price override). **A discount reason is optional by
   default** (damaged, loyal customer, manager's choice, other); the owner may make it required above
   a percentage they set. Alerts such as "a cashier gave more than X% discount today" come with
   owner alerts in Stage 8.
5. **Stock losses count.** Shrinkage from stock counts and write-offs (damaged, expired, theft) are
   valued at weighted average cost and subtracted from profit.
6. **Missing costs are shown, not hidden.** An item without a cost is "cost unknown", never zero
   cost. Profit pages say how much of the sales they cover ("profit covers 92% of today's sales").
   The opening stock count is where most costs are entered.
7. **Refunds reverse both** the sale and its cost (back to stock, or written off).

### Profit and loss

- Gross profit = sales excluding VAT, minus discounts, minus cost of goods sold.
- Net profit = gross profit, minus payment fees (PAY-12), minus expenses, minus stock losses.
- For any period, per shop or all shops, in the reporting currency (the base currency by default).

### Insights

Best sellers by profit (not only by quantity); margin by item and category; items selling below
cost or below a target margin; money tied up in slow-moving and dead stock; stock value today; profit
per shop and per cashier; the discount report. The daily WhatsApp summary (Stage 8) includes today's
profit.

### Plans

**A new Insights module** (ADR 0016's entitlements), included in the Shop and Business plans, not
in Free (spec 18 puts "expenses and profit" in Shop and above). Stock only gets the stock reports
that need no sales (stock value, shrinkage, dead stock) through Inventory, without the profit and
loss.

### Where it is built

| Stage | For profit |
| --- | --- |
| 3: items and prices | Cost price per item in the base currency; margin shown on the item page; a warning when the selling price is below cost |
| 5: sales and stock | Stock ledger with weighted average cost; cost stored on each sale line on arrival; discount reasons; refunds and write-offs; **a first owner profit dashboard** (today, this week, this month) as soon as sales and stock exist |
| 6: expenses | Expenses and the full profit and loss view |
| 8: messaging | Profit in the daily summary; discount and below-cost alerts |
| 10: reports | Profit by item, category, shop and cashier; discount report; below-cost sales; dead stock; stock value; exports |

### Offline and sync

- The till sells without knowing costs, so nothing changes offline.
- Profit for a day can rise as late sales arrive; the dashboard says when the newest sale from each
  device was received.
- Two devices selling the same stock: costs come from the server's ledger, so they agree.

## 2026-11-27: Console pipeline: licence periods, self-renewal, client health, content

**Status: in the pipeline.** The MVP comes first; these are scheduled around it. Console phase 2
(licence periods, grace, the ending-soon, grace and suspended lists, and basic client health) is
built: [ADR 0016](adr/0016-plans-modules-and-licences.md).

| Idea | Where it fits |
| --- | --- |
| Each client gets an operating (licence) period and a grace period set per client by the operator, not one fixed length for everyone | Console phase 2 (plans and modules): store a start and end date and grace days per client |
| A list of clients whose licence ends soon, and of those in grace or suspended | Console phase 2 |
| Client health: last sale synced, devices active, last back-office sign-in, staff count, plan, days left | Console phase 2 (basic) and Stage 10 (reports) |
| Professional invoices, numbered, with a PDF, issued at set-up and at each renewal | Console phase 3, together with recording payments |
| Automatic reminder a week before the licence ends (and on the day, and when grace starts) | Stage 8 (messaging), sent by WhatsApp, SMS or email; until then the console list above shows who to call |
| Clients renew or pay themselves, including by EcoCash, straight into ZimOrbit's account | Stage 7 (Paynow/EcoCash adapters): needs a Paynow merchant account for ZimOrbit |
| A blog, resources and help articles published from the console | After launch, on the public website (`apps/website`); spec 19.2 already asks for guides and a knowledge base |

Open question: the product name. "ZimOrbit" is a working name; see the naming note below.

## 2026-11-27: Product name

**Status: open.** "ZimOrbit" is already used by other point-of-sale products abroad (for example a
cannabis POS in Canada and a listing on Techjockey), so it is weak as a trademark and hard to find
in search. The current mobile icon is Expo's template placeholder, not a logo. Before launch:
choose a name, check the Zimbabwe trade mark register (ZIPO), the `.co.zw` and `.com` domains,
and the Play Store, then change the app name, the Android package (`zw.co.zimorbit.pos`) and the
`@ZimOrbit#` first-password prefix together. "Tengesa" is already taken. Decision deferred to
launch; keep "ZimOrbit" as the working name until then.

## 2026-11-27: Operator console, demo-led onboarding, plans and invoices

**Status: accepted.** Phase 1 (console, adding clients, first passwords, sign-up off) is built:
[ADR 0015](adr/0015-operator-console.md). Phase 2 (plans, modules, licences, grace and suspension)
is built: [ADR 0016](adr/0016-plans-modules-and-licences.md). Invoices and payments follow.

ZimOrbit staff need their own console to run the platform:

- **Clients are added by us, not by sign-up.** Most shops book a demo first. In the console we
  create the business, its first shop and its owner, and hand over the sign-in details. Public
  self sign-up (ONB-01) is switched off for now, not deleted, so it can return with the Free plan.
- **First password.** The owner gets an automatic first password, `@ZimOrbit#` + 4 random
  digits, and must change it at first sign-in.
- **Manage tenants.** List all businesses with plan, status, last activity, shops and devices;
  activate, suspend and reactivate; see who the owner is.
- **Plans and modules.** Granular packages so pricing fits the client: for example stock and
  inventory only, POS (sales) only, or the full system, plus add-ons (fiscal, messaging bundles).
  The back office and the tills show only what the package includes. Note: a VAT-registered
  business that sells through ZimOrbit must fiscalise (spec 13), so its POS package includes
  fiscal.
- **Payments and suspension.** Record payments, and suspend a business that has not paid.
  Because tills work offline, suspension is staged (trial, payment due, grace period, suspended)
  rather than an instant switch, sales made before it are never rejected, and data is never
  deleted.
- **Invoices.** The console issues professional invoices to clients: when a client is set up, and
  for each billing period. Numbered, with our business details, the plan and its price, and a PDF.

Background: Django's built-in admin with an `is_superuser` flag was attractive. Laravel has no
admin built in, but the console can be built in the same Inertia back office (or with an admin
package such as Filament). The harder part is the same in both: the console must work across
businesses without weakening the per-business data isolation (ADR 0003).

### Decided on 2026-11-27

1. First password: `@ZimOrbit#` + 4 random digits (not the phone's last 4, which are public).
2. Operators: a flag on the existing accounts, set only from the command line.
3. Packages: modules plus named plans that bundle them.

## 2026-11-27: Tablets and staff without phone numbers

**Status: done** (ADR 0015): the phone is optional for till-only staff.

Tills are usually Wi-Fi tablets with no SIM. The owner signs the tablet in once; after that
cashiers unlock it with their 4-digit PIN, with shift management (Stage 6). Cashiers therefore
must not need a phone number: today the Employees page requires one. Change: a phone number
is optional for staff who only use a PIN; it is needed only for people who sign in to the back
office.

## 2026-11-27: Receipt settings page

**Status: proposed for the next back-office work.**

A Receipt page in the back office (ONB-08, RCP-03): logo, business details, VAT number, footer
text, returns policy, WhatsApp number, with a live preview of a sample split-currency receipt at
58 mm and 80 mm. The till apps print from the same settings later.

## 2026-11-27: Start Stage 3 back-office work before the phone spike

**Status: decided: yes** (2026-11-27). Stage 3 is built back office first, in slices; nothing goes
to the tills until the spike passes.

The roadmap holds Stages 3 to 8 until the phone sync spike passes. Since the phone is delayed,
the back-office side of Stage 3 (products, prices, tax set-up) could start now, holding anything
that changes device sync until the spike is done.

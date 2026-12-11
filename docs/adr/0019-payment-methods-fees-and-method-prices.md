# 0019. Payment methods, fee rules and prices per method (Stage 3d)

- Status: Accepted
- Date: 2026-12-07
- Refines: [ADR 0002](0002-money-and-currencies.md), [ADR 0009](0009-money-kernel-rules.md),
  [ADR 0016](0016-plans-modules-and-licences.md), [ADR 0018](0018-exchange-rates-and-derived-prices.md);
  slice 3d of Stage 3 in [ROADMAP.md](../ROADMAP.md)
- Spec: PAY-01, PAY-05 to PAY-09, PAY-12, CUR-09, ONB-09, section 6.5, data model (section 11)
- Code: `apps/platform/app/Domain/Payments`, `app/Domain/Money/Payments/{PaymentFee,FeeBreakdown}.php`,
  `app/Http/Controllers/Business/PaymentMethodController.php`, `app/Http/Controllers/Admin/ImttRateController.php`,
  `app/Policies/PaymentMethodPolicy.php`, `database/migrations/2026_12_03_000001_create_payment_tables.php`,
  `packages/core/src/payments.ts`, `test-vectors/{payment-fees,method-prices}.json`

## Context

The money kernel already had the arithmetic (`MethodPrice`, `PaymentFee`, ADR 0009), but nothing
stored which methods a business takes, what it charges per method, or what it pays in fees. Spec 6.5
adds that fee rates are "set per business and per method, with platform defaults updated centrally"
(IMTT: 2% on USD and 1.5% on ZiG since 1 January 2026). The product owner decided on 2026-12-07:

1. **A fee rule records only what the business pays.** ZimOrbit keeps the IMTT rate per currency,
   dated, as it keeps VAT (ADR 0017); each business says per method and currency whether it bears
   IMTT, and adds the provider's own fee. Passing a cost on to the customer is a surcharge (CUR-09).
2. **Method prices are kept per method and sale currency**: a surcharge or discount, a percentage
   and a fixed amount in that currency.
3. **A new `payments.manage` permission**, given to owners by default; a custom role may have it.
4. **The surcharge line is always standard-rated** (and tax-inclusive, ADR 0009). The business
   setting ADR 0002 mentions waits until the accountant or the FDMS documentation asks for it.
5. **Built-in methods are fixed; the business's own are free.** Built-ins are turned on or off and
   given currencies and a reference, never renamed or removed. Custom methods (PAY-09) are added,
   renamed and archived.
6. **Two fees on one tender are rounded each on its own**, then added, so each matches the line on
   its own statement in reconciliation (Stage 7).

## Decision

### Tables

| Table | Kind | Notes |
| --- | --- | --- |
| `imtt_rates` | Global, append-only | Rate per currency from a Harare day; seeded USD 2%, ZWG 1.5% from 2026-01-01 |
| `payment_methods` | Tenant | Built-in (`key`) or custom (`name`); enabled, currencies, needs a reference, order; custom ones archived |
| `payment_method_prices` | Tenant, append-only | CUR-09: method, sale currency, surcharge or discount, percent, fixed amount, `effective_at`, who, `seq` |
| `payment_fee_rules` | Tenant, append-only | PAY-12: method, tender currency, provider percent and fixed amount, bears IMTT, `effective_at`, who, `seq` |

Every tenant table has forced row-level security, composite foreign keys with `business_id`, and a
cross-tenant test that expects failure. Check constraints keep a built-in without a name and a
custom method with one, archiving to custom methods, percentages from 0 to 100 and fixed amounts
of zero or more. Existing businesses got the built-in methods, and their Owner role
`payments.manage`, in the migration.

### Methods

| Key | Kind | On at start | Currencies at start | Reference at start |
| --- | --- | --- | --- | --- |
| `cash` | cash | yes | every accepted currency | never |
| `card` (PAY-05, bank terminal) | electronic | yes | the sale currencies | yes |
| `bank_transfer` (PAY-06) | electronic | yes | the sale currencies | yes |
| `ecocash`, `onemoney` (PAY-02, PAY-10) | electronic | EcoCash yes, OneMoney no | the sale currencies | yes |
| `account` (PAY-07) | account | no | the sale currencies | never |
| `store_credit` (PAY-08) | wallet | no | the sale currencies | never |
| custom (PAY-09) | electronic | yes | chosen | chosen |

- **Only cash gives change** and may exceed what is due (ADR 0009). Only electronic methods record a
  reference and carry fees; account and store credit name the customer instead (Stage 6).
- A method's currencies are any the business accepts; a currency that is later turned off is
  ignored, not removed. **At least one method stays on**, checked with the business row locked.
- A custom name is unique whatever the case and may not be a built-in name. Paynow, InnBucks and
  O'mari integrations (PAY-03, PAY-04) come with Stage 7; until then a shop can add them as custom
  methods.

### Rules: dated like exchange rates

- Method prices and fee rules **start now or at a later Harare time within 90 days** and are never
  edited. The rule in force for a method and currency is the newest whose start has passed; of two
  for the same time, the one saved last (`seq`). `App\Domain\Payments\PaymentRules` is the one place
  that answers it, with no job. A rule of 0% and nothing fixed clears the one before it.
- Method prices count only for currencies the business sells in now; fee rules only for currencies
  the method takes now. Other rows are kept and ignored.
- **Method price (CUR-09):** `PaymentRules::adjustmentFor` gives the adjustment for the portion of the
  sale paid by the method (`MethodPrice`): positive for a surcharge, negative for a discount, never
  more than the portion. It is shown to the cashier before tender and stored as its own sale line.
- **Fees (PAY-12):** `PaymentRules::feesFor` gives IMTT (when the rule says the business bears it, at
  the national rate on the tender's Harare day) and the provider's fee, each rounded half up on its
  own (`PaymentFee::breakdown`), and their total. Cash, account and store credit carry none. Stage 5
  stores the parts and the total on each electronic tender (`sale_tenders.fee_minor` holds the
  total today).
- **IMTT** is kept by ZimOrbit: operators schedule a new rate per currency from tomorrow or later on
  the console's IMTT rates page, audited as `imtt_rate.scheduled` in the operators' log. A rate of
  0 is allowed, should IMTT be abolished.

### Money kernel

- `PaymentFee::breakdown` (several fees, each rounded on its own) is new; `MethodPrice` is unchanged.
  `@pos/core` gained `methodPriceAdjustment` and `paymentFees`. New shared cases in
  `test-vectors/payment-fees.json` and `method-prices.json` pass in both.

### Access

- `payments.manage` (owners; Managers do not get it by default) and a plan with Selling (ADR 0016);
  read-only while suspended, like every back-office write. The Payment methods page sits under
  Settings.
- Audited: `payment_method.created`, `payment_method.updated` (only what changed),
  `payment_method.archived`, `payment_method.restored`, `payment_method_price.set` and
  `payment_fee.set` (method, currency, amounts, start, scheduled or not).
- **Setup checklist (ONB-09):** "Payment methods" is done once any payment setting has been saved; it
  is not shown for a business that does not sell.

### Offline, delayed sync and two devices

Methods and rules are not synced to tills yet (Stage 2.5 is paused). When the streams are added:

- **Offline:** a till offers the methods that were on, in the currencies they took, when it last
  synced, and applies the newest price and fee rules it has, including rules scheduled ahead. Every
  sale stores its surcharge line and every tender its fee, so a later rule never changes a stored
  sale.
- **Sync delayed by days:** the till keeps the rules it knows. The server never rejects such a sale
  and never recomputes its stored surcharge or fees; Stage 4 flags a sale whose surcharge or fee
  differs from the rule in force at its device time, for the owner to review. Scheduling a change
  ahead lets a till that syncs the evening before switch on time.
- **Two devices, two people:** rules are append-only, so two saves never overwrite each other; the
  later save wins for the same start time, and both are in the history and the audit log. Method
  settings are last-save-wins, both audited. A method turned off while a till is offline is still
  accepted there until it syncs; the sale is stored, never refused.

## Consequences

- Stage 5 wires `PaymentRules` into the sale flow: `Settlement::pay` takes the adjustment and the fee
  parts; `sale_tenders` gains the IMTT and provider parts and a reference and verification status
  (PAY-10); `sale_tenders.method` refers to a method key or id.
- The tax category of the surcharge line becomes a business setting only if the accountant or FDMS
  requires it.
- Reconciliation of mobile money and card statements (PAY-11) and the Paynow and EcoCash adapters
  are Stage 7.
- Found while building: `CurrentRates` compared a time given in another zone as if it were UTC.
  Today's callers pass UTC, so nothing was wrong yet; it now converts first, with a test, because
  Stage 4 will pass device times.
- Mutation testing for `PaymentFee::breakdown` runs in CI; this machine has no coverage driver.

# 0002. Money, currencies, tender and change

- Status: Accepted (fiscal mapping pending FDMS documentation)
- Date: 2026-11-24
- Spec: CUR-01 to CUR-11, PAY-12, CUR-09, TAX-01 to TAX-07, section 8.1, A.2

## Context

Zimbabwean shops take USD, ZiG (ZWG) and rand (ZAR) in the same sale, give change in whatever
currency they have coins or notes for, and set their own exchange rates. Getting one cent wrong
erodes trust in the product. The spec assumed a fixed USD and ZiG pair; real shops need more.

## Decision

### Representation

- Money is `brick/money` in PHP and one small `Money` type in `@pos/core`. Always integer minor
  units plus an ISO 4217 code. Never floats, anywhere, including JSON (amounts travel as integers).
- Database: `*_minor bigint` plus `currency char(3)`. Exchange rates `numeric(18,6)`.
- Every rule lives in exactly one function in `app/Domain/Money` (and its mirror in `@pos/core`):
  rounding, tax, conversion, denomination rounding, surcharge, fee, weighted average cost.
  No inline arithmetic on money anywhere else.

### Currencies

- A business has one **base currency** (default USD) and enables any number of other currencies
  by configuration. Seeded: USD, ZWG, ZAR. Owners may add others (for example BWP).
- Each currency per business has: enabled flag, can-be-transaction-currency flag, smallest cash
  denomination (minor units), display order.
- Single-currency trading (CUR-11) is just a business with one enabled currency.

### Exchange rates

- The shop sets a rate for each enabled currency against the base currency, expressed as
  "units of that currency per 1 base unit" (1 USD = 40 ZWG is stored as 40.000000).
- RBZ rates are fetched as a reference only and adopted with one tap. ZAR never has an RBZ rate.
- Rates are dated rows; nothing is ever updated in place.
- Cross rates (for example ZAR into ZWG) go through the base currency, computed at full
  precision and rounded once at the end.
- The rate used is stored on the sale and on every tender and change row, together with the
  converted amount. Stored values are never recomputed from current rates.

### Sale currency, tender and change

- A sale is priced in exactly one **transaction currency** (USD or ZWG). All lines, tax and
  totals are in that currency.
- A tender is `{ method, currency, amount_minor, rate_to_base, amount_in_sale_currency_minor }`.
  The customer may combine any enabled currencies and methods.
- Conversion of a tender into the transaction currency rounds half-up to the transaction
  currency's minor unit.
- Only cash tenders can produce change. An electronic tender may not exceed the remaining balance.
- Change due is computed in the transaction currency, then given as one or more **change parts**:
  cash in any enabled currency, or credit to the customer's wallet. Each part stores its currency,
  amount, rate and converted amount.
- A cash change part is rounded to that currency's smallest denomination. The default direction
  favours the customer (round the change up); this is configurable per business. The difference
  is stored as a **rounding line** on the sale, in the transaction currency.
- Wallet credit is exact to the minor unit and never rounded.
- Invariant, checked on every sale on device and server:
  `sum(tenders converted) - sum(change parts converted) = sale total + rounding lines`.
- Drawer effect per currency = cash tenders in that currency minus cash change in that currency.
  Shift floats, drops, blind counts and variances are all per currency.

### Tax

- Tax applies only when the business is VAT-registered.
- Prices are VAT-inclusive by default (exclusive is a business setting).
- Tax is computed **per tax category on the receipt total**, then allocated to lines with the
  largest-remainder method so line taxes sum exactly to the category total.
- Cart discounts are allocated to lines the same way before tax.
- Rates carry effective dates. Default standard rate 15.5% from 1 January 2026.
- Where the FDMS documentation in `docs/fdms/` specifies a different calculation or rounding,
  FDMS wins and this ADR is updated.

### Price per payment method (CUR-09)

- A surcharge or discount applies only to the amount paid by that method.
- It is stored as its own sale line, taxable at the standard rate by default, with a business
  setting to change the tax category (to be confirmed with the accountant).

### Payment fees (PAY-12)

- Fee rules per method and currency: percentage plus fixed amount, dated, with who bears it.
- The fee is computed and stored on each electronic tender at the time of sale.

### Rounding mode

- Half-up for conversion, tax and fees unless FDMS specifies otherwise.

## Consequences

- Reports convert at stored rates and also show cash per currency.
- Refunds use the original sale's stored rates (refund in a different currency uses the stored
  rate of that currency on the original sale if present, else the current shop rate, recorded).
- **Open:** how FDMS wants foreign-currency tenders and change reported. The tender model above
  stores both the original currency and the converted amount, so either mapping is possible.

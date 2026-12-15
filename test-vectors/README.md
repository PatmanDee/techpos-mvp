# Money test vectors

Shared cases for the money rules (ADR 0002). The PHP kernel
(`apps/platform/app/Domain/Money`) and the TypeScript `@pos/core` must both pass every
case in every file, except the server-only `subscription.json`, `margin.json`, `price-adjustments.json`, `stock-values.json`, `purchase-costs.json`, `weighted-average-cost.json` and `simple-profit.json`. When a money rule changes,
change the vector first.

Conventions:

- Money is always `{ "currency": "USD", "minor": 950 }`: integer minor units, never a
  decimal number.
- Exchange rates, tax rates, percentages and quantities are decimal **strings**
  (`"40"`, `"15.5"`, `"1.255"`), never JSON numbers.
- Rates are units of a currency per 1 unit of the base currency.
- Cash denominations are minor units of the smallest note or coin handled, per currency.
- Expected values are worked out by hand, not generated from either implementation.

| File | Rule |
|---|---|
| `conversion.json` | Currency conversion through the base, rounded once, half up |
| `tax.json` | Tax included in or added to an amount |
| `allocation.json` | Largest-remainder allocation; a negative weight gets a negative share, as long as the weights do not add up to zero (ADR 0025) |
| `cart.json` | Cart totals: discounts and tax per category on the receipt total; adjustment lines (method surcharges and discounts) may be negative and take no share of the cart discount (ADR 0025) |
| `discount-limits.json` | Whether a discount is within a role's maximum percentage, compared exactly (POS-05, ADR 0025) |
| `method-discount-lines.json` | A method discount as one negative line per VAT category, in proportion to what each costs (CUR-09, ADR 0025) |
| `settlement.json` | Tender and change across currencies, rounding lines, drawer effects; the balance in another currency, rounded up (`remaining_in`) |
| `refunds.json` | What a refund of chosen quantities gives back per line: each line's total and VAT shared by cumulative quantity, so partial refunds add up to the line exactly; surcharge and method-discount lines follow the goods refunded (RET-01, ADR 0026) |
| `refund-limits.json` | Whether a refund is within a role's limit in the base currency, at the sale's stored rate, compared exactly (RET-06, EMP-05) |
| `refund-payouts.json` | Paying a refund back: the sale's stored rates, today's only for a currency the sale did not use; cash rounded to the smallest note; drawer effects (RET-02, RET-03) |
| `exchanges.json` | An exchange's split: the credit the returned goods put on the new sale (the smaller of the two), what the customer still pays and what is paid back; one currency only. Exchange tenders and payouts are exact, may not exceed the balance and move no drawer (`settlement.json`, `refund-payouts.json`) (RET-04, ADR 0026 part 9) |
| `derived-prices.json` | A price worked out from the base currency at a rate, rounded to a price step; never free when above zero (ADR 0018) |
| `price-lookup.json` | Which price applies for a level and currency: typed, worked out, or Retail (ADR 0018) |
| `payment-fees.json` | Fees on one tender (IMTT, provider), each rounded on its own, and their total (ADR 0019) |
| `method-prices.json` | Surcharge or discount for the portion paid by a method; a discount never exceeds it (ADR 0019) |
| `method-portions.json` | The portion of the balance one tender pays with its method price: the largest portion whose price fits what was paid (ADR 0025) |
| `quick-cash.json` | Quick-cash buttons: the exact amount, then up to three amounts rounded up to whole notes (ADR 0025) |
| `pack-prices.json` | A pack's price: its own prices, else the single price times the factor, rounded half up once (ADR 0020) |
| `till-prices.json` | The one price a till charges: the shop's prices laid over the business's, then the single or pack lookup, worked out and rounded to the price step (ADR 0025) |
| `rates-in-force.json` | Which dated exchange rate a till uses at a moment: newest in force, the shop's own over the business's, the last saved for the same time (ADR 0018, ADR 0025). PHP runs it through `CurrentRates` |
| `shop-prices.json` | A shop's own prices laid over the business's for the same level and currency, then the usual lookup, singles and packs (ADR 0021) |
| `customer-spend.json` | What a customer spent (CUS-03, ADR 0031): each sale, and each refund below zero, converted to the base at its own stored rate, summed exactly and rounded once, half up; and the net per currency, by code. The base currency must be at rate 1 |
| `wallet.json` | Store credit (WAL-01 to WAL-03, ADR 0032): each currency's balance, never converted; what a till may spend (synced plus its own waiting entries, never below zero); a refund goes back to the wallet first |
| `credit-book.json` | The credit book (CRD-01 to CRD-03, CRD-06, ADR 0033): the balance in the account's one currency; what a till may still charge under the limit (never below zero); over the limit; aging in 0–30, 31–60, 61–90 and 90+ days with credits clearing the oldest charges first; a refund goes back to the account first |
| `margin.json` | Profit and margin on one unit: shelf price less VAT less cost (ADR 0017). PHP only: costs never reach the tills |
| `price-adjustments.json` | A bulk price change by a percentage or amount, rounded to a step; never to zero or below (ADR 0021). PHP only: tills never bulk edit |
| `stock-values.json` | Stock value: quantity times unit cost rounded half up once; a total rounded once; stock on hand counting only quantities above zero (INV-07, ADR 0027). PHP only: costs never reach the tills |
| `subscription.json` | Monthly licence charge: plan price per shop plus add-ons (ADR 0016). PHP only: `@pos/core` does not bill |
| `purchase-costs.json` | A goods-received line: quantity x cost in the supplier's currency rounded once, converted to the base currency rounded once, and the cost per base unit rounded once. PHP only (SUP-03, ADR 0028) |
| `weighted-average-cost.json` | The cost after a receipt (from the line's base total, rounded once; the received cost when nothing is on hand or no cost is known) and after its reversal (the cost stays when nothing would be left or the rest would be worth less than nothing). PHP only (SUP-04, INV-07, ADR 0028) |
| `cash-up.json` | A shift's cash-up: notes and coins times their number per currency; the float plus the drawer's movements; counted less expected; a difference strictly beyond the threshold needs approval; other methods totalled per method and currency. Never converted (SHF-01 to SHF-07, SHF-09, ADR 0034) |
| `simple-profit.json` | Simple profit (EXP-03, ADR 0035): sales less VAT, less refunds, goods whose cost is not known, cost of goods, payment fees, expenses and stock losses, each figure summed exactly at stored rates and rounded once; the share of sales covered, rounded down. `goods` and `losses` are signed stock movements at a cost in the base currency. PHP only: costs never reach the tills |

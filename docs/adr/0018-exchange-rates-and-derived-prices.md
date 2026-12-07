# 0018. Exchange rates, derived prices and price steps (Stage 3c)

- Status: Accepted
- Date: 2026-12-07
- Refines: [ADR 0002](0002-money-and-currencies.md), [ADR 0009](0009-money-kernel-rules.md),
  [ADR 0017](0017-catalogue-products-prices-and-vat-rates.md); slice 3c of Stage 3 in [ROADMAP.md](../ROADMAP.md)
- Spec: CUR-02, CUR-03, CUR-04, CUR-05, PRD-09
- Code: `apps/platform/app/Domain/Currency`, `app/Domain/Money/{Pricing,PricingMode,PriceStep,FoundPrice}.php`,
  `app/Domain/Catalogue/DerivedPrices.php`, `app/Http/Controllers/Business/{ExchangeRateController,CurrencyController}.php`,
  `app/Policies/ExchangeRatePolicy.php`, `database/migrations/2026_12_02_000001_create_exchange_rates_table.php`,
  `packages/core/src/pricing.ts`, `test-vectors/{derived-prices,price-lookup}.json`

## Context

ADR 0002 set the rules for rates (dated rows, stored on every sale and tender) and the money
kernel already had `Pricing::derive`, but nothing stored a rate or set the pricing mode. The product
owner decided on 2026-12-07:

1. **RBZ is left out of 3c.** Only the shop's own rate (since SI 34 of 2025 the default, CUR-02).
2. **One rate per currency for the business, which a shop may override.**
3. **With derived pricing, a typed price in another currency overrides the worked-out one.**
4. **Prices per shop move to slice 3e** (no requirement asks for them; they sit with bulk edit).
5. **A new `rates.manage` permission**, given to owners and managers by default.
6. **A rate starts now, or at a later time** the owner chooses, in Harare time.
7. **The price step rounds only worked-out prices.** Typed prices are taken as typed.

## Decision

### Exchange rates

| Table | Kind | Notes |
| --- | --- | --- |
| `exchange_rates` | Tenant, append-only | Business or shop, currency, rate `numeric(18,6)` per 1 base unit, `effective_at`, who saved it, `seq` |

- **Never edited.** A new rate is a new row; a mistake is fixed with another. A shop goes back to the
  business rate with a shop row without a rate (a check constraint allows a missing rate only on a
  shop row).
- **The rate in force** for a currency is worked out from the rows, with no job: the newest row whose
  `effective_at` has passed. A shop's own rate wins over the business's. Of two rows for the same
  time, the one saved last wins (`seq`, an identity column, because two saves can share a
  timestamp). `App\Domain\Currency\CurrentRates` is the one place that answers it and hands the
  money kernel an `ExchangeRates`.
- **Later rates:** a time after now and within 90 days, entered in Harare time and stored in UTC. To
  change a scheduled rate, save another for the same time. There is no "cancel".
- **Only currencies the business accepts now**, other than the base, have rates; rows of a disabled
  currency are kept and ignored. ZAR (cash only) has a rate but no prices.
- **A rate more than 20% away from the one it replaces** is refused once with a message, and saved
  when the person confirms. A slipped decimal point would otherwise reprice every sale in that
  currency.
- **Access:** `rates.manage` and a plan with Selling (ADR 0016); read-only while suspended like
  every back-office write. Existing Owner and Manager roles got the permission in the migration.
  Every save is audited (`exchange_rate.set`: currency, shop code, rate, start, scheduled).
- **Setup checklist:** "Exchange rates" is done when every other accepted currency has a business
  rate; it is not shown for a business that sells in one currency or does not sell.

### Pricing mode and price step

- `businesses.pricing_mode` (fixed or derived, CUR-04) is set on the Currencies page by people who
  manage settings, audited as `business.pricing_mode_changed`. Switching changes no price.
- **One lookup rule in both modes** (`Pricing::lookup`, mirrored by `lookupPrice` in `@pos/core`):
  for a price level and currency, use the price typed for them; with derived pricing, else the
  level's base-currency price worked out at the rate and rounded to the step; else the Retail level
  by the same two rules. No price means the item cannot be sold in that currency (fixed mode without
  a typed price, or derived mode without a rate). A Wholesale price in USD is never converted under
  fixed pricing.
- **The product form** takes optional typed prices in every priced-in currency in both modes. With
  derived pricing it shows the worked-out price, at the business rate in force, in grey where none is
  typed, and names currencies that have no rate. Nothing worked out is stored.
- **Price step (CUR-05):** `business_currencies.price_step_minor` and `price_rounding` (nearest by
  default, or up or down), set per currency on the Currencies page, not for the base currency. Only
  worked-out prices are rounded to it. Change and cash rounding keep using the smallest denomination
  (ADR 0009).
- **A price above zero never works out as free**: if rounding gives zero, the price is one step (or
  one minor unit). A free item stays free. New shared cases in `test-vectors/derived-prices.json` and
  `price-lookup.json` pass in PHP and in `@pos/core`.

### Offline, delayed sync and two devices

Rates and the catalogue are not synced to tills yet (Stage 2.5 is paused; the spike app keeps its own
rates on the phone). When the streams are added:

- **Offline:** a till uses the newest rate it has received for its shop, including rates scheduled
  ahead, and works out derived prices itself with `@pos/core`. Every sale and tender stores the rate
  it used (CUR-03), so a later rate never changes a stored sale.
- **Sync delayed by days:** the till keeps selling at the last rate it knows. The server never
  rejects such a sale and never recomputes it; Stage 4 flags a sale whose rate differs from the rate
  in force at its device time, for the owner to review. Scheduling a rate ahead (for example the
  next morning) lets a till that syncs the evening before switch on time while offline.
- **Two devices, two people:** rates are append-only, so two saves never overwrite each other; the
  later save wins for the same start time, and both are in the history and the audit log. Two tills
  in the same shop that synced at different times may use different rates for a while; each sale
  records its own.

## Consequences

- The RBZ reference rate (fetched daily, adopted with one tap, optional margin) is still to come,
  behind an interface in `Contracts/` with a fake. `exchange_rates` will then carry the source.
- Prices per shop (`store_id` on prices) move to slice 3e.
- Open question Q2 (whether ZiG prices must be shown) is unanswered; derived pricing makes showing
  them cheap whichever way it goes.
- The till's rates screen in `apps/pos-mobile` is replaced by the synced rates after the spike.

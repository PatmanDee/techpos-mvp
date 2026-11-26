# 0009. Money kernel rules settled during Stage 1

- Status: Accepted
- Date: 2026-11-26
- Refines: [ADR 0002](0002-money-and-currencies.md)
- Code: `apps/platform/app/Domain/Money`; cases in `test-vectors/`

## Context

Building the money kernel test-first raised questions ADR 0002 did not answer. These are
the answers the code now implements. `@pos/core` must implement the same rules.

## Decision

### Conversion and rounding

- Conversion goes through the base currency at full precision (exact fractions) and is
  rounded **once**, half up, to the target's minor unit. Never round an intermediate value.
- All rounding lives in `Rounding`: `toMinor` (half up) and `toIncrement` (to a cash
  denomination or price step, in a direction: Up, Down or Nearest).

### Cart and tax

- Line amount = unit price x quantity, rounded half up. Quantities have up to 3 decimals.
- A fixed discount is capped at the amount it applies to; a percentage is 0 to 100.
- The cart discount is allocated across lines in proportion to their amounts after line
  discounts, by largest remainder.
- Tax is calculated per group of (tax category, tax-inclusive or not) on the group total,
  then allocated to the group's lines by largest remainder. Zero-rated and exempt stay
  separate categories with rate 0.

### Tenders

- Only cash may exceed the balance. Electronic, wallet and account tenders may not exceed
  what is left (including their own method surcharge).
- No tender is accepted once the sale is paid.
- Payment fees (PAY-12) apply to non-cash tenders only and are stored in the tender currency.

### Price per payment method

- A method surcharge (or discount) is calculated on the portion that method pays and is
  added to the sale as its own line. That line is **always tax-inclusive**, whatever the
  business's pricing mode, because the customer is quoted a gross amount at the till.
- A method discount never exceeds the portion it applies to.

### Change and refunds (one engine: `Payout`)

- Change is given as cash or wallet credit, never electronically. Refunds may also go back
  electronically, and then need the method.
- Cash parts are whole multiples of the currency's smallest denomination and may not exceed
  what is owed rounded **up** to that denomination. Wallet and electronic parts are exact
  and may not exceed what is owed.
- The rounding line equals what is still owed when the sale or refund completes:
  negative when the customer received more, positive when the shop kept a remainder.
- With the default Up rounding the shop never keeps anything: a sale cannot complete while
  change is owed. With Down or Nearest, the shop may keep only a remainder smaller than
  its smallest coin **in any enabled currency**; otherwise change is still owed.
- Refunds use the rates stored on the original sale; a currency the sale did not involve
  uses today's rate, which is then stored on the refund.

### Other

- Weighted average cost: when stock on hand is zero or negative (offline overselling), the
  received cost becomes the new cost.
- Receipt numbers: `PREFIX-SEQUENCE` with uppercase letters, digits and dashes in the prefix
  and the sequence zero-padded to at least 6 digits, starting at 1.
- Property-based tests use a small seeded generator in Pest rather than a library, so a
  failure names the run and replays exactly. `MONEY_PROPERTY_RUNS` raises the run count.

## Consequences

- The POS change screen must offer the other enabled currencies when the chosen one cannot
  settle the remainder (its smallest coin is too large); the property tests do the same.
- **Open:** the FDMS mapping of foreign-currency tenders, change and rounding lines, once the
  FDMS documentation is in `docs/fdms/`.

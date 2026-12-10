# 0008. Testing and quality gates

- Status: Accepted
- Date: 2026-11-24
- Spec: section 15.2

## Decision

- Test first: write the failing test, make it pass, refactor.
- Pest for PHP. Feature and integration tests run on real PostgreSQL (`techpos_test`), never
  SQLite, because row-level security, triggers and `numeric` behaviour must be exercised.
- Money and tax rules are specified as JSON test vectors in `test-vectors/`; the PHP suite and
  later the `@pos/core` Vitest suite must both pass every vector.
- Property-based tests on the money kernel: thousands of random carts, tenders and change splits
  must always satisfy the balance invariant in ADR 0002.
- Mutation testing (Pest's mutation plugin; see the amendment below) runs on `app/Domain/Money`
  only, with a minimum score enforced in CI.
- Larastan at the highest level that is practical: `max` for `app/Domain`, and the starter-kit
  code raised as it is replaced.
- Pint, `vp check` and TypeScript strict mode in CI, plus `composer audit` and `pnpm audit`.
- Every pull request passes the review checklist: money, tenant scope, offline, permissions,
  audit log, translated strings.

## Amendment, 2026-12-10: Pest mutation testing replaces Infection

Infection 0.35 dropped its Pest adapter, so `composer mutate` could no longer run and the CI step
failed on every push. Mutation testing now uses Pest's own plugin:
`pest --testsuite=Unit --mutate --everything --covered-only --path=app/Domain/Money --min=95`.

- The gate is the covered-only score, at 95 % (Infection's `minCoveredMsi`). The mutants that
  are never covered are all on class-constant lines (`QuickCash::BANKNOTES`, the scale
  constants), which no coverage driver reports as executed, so counting them would measure the
  driver, not the tests. Every other uncovered line found in the switch got a test.
- Infection, its extension installer and `infection.json5` are removed.

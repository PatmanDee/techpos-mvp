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
- Mutation testing (Infection) runs on `app/Domain/Money` only, with a minimum MSI enforced in
  CI.
- Larastan at the highest level that is practical: `max` for `app/Domain`, and the starter-kit
  code raised as it is replaced.
- Pint, `vp check` and TypeScript strict mode in CI, plus `composer audit` and `pnpm audit`.
- Every pull request passes the review checklist: money, tenant scope, offline, permissions,
  audit log, translated strings.

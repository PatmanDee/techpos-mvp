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

## Amendment, 2026-12-11: surviving mutants, and the audit script

The first CI run of the new gate scored 92.2 %. Of the 43 surviving mutants:

- Most were real gaps and now have tests or test vectors. Examples: a `Currency` object passed
  where tests only passed ISO codes; two cash tenders in one currency; receipt sequence 1;
  quick cash for USD 2.01; a derived price whose step rounds up.
- Code that no mutant could change was removed: a redundant `ksort`, a sign flip that cannot
  change a share, a `sort` of notes that are already listed in order, and a `(string)` cast.
- Seven are equivalent mutants: the code behaves the same with or without the change. Each is
  marked on its line with `// @pest-mutate-ignore: <Mutator>` (the colon is required) and a
  comment saying why. Use this only when no test could tell the two versions apart. Never use
  it to make a real gap pass.

`composer mutate` does not run in `composer test`, and it needs PCOV or Xdebug. Run it before
pushing a change to `app/Domain/Money`.

The Composer script `audit` clashed with Composer's built-in `audit` command, so Composer
skipped it, and `pnpm audit` never ran in `ci:check`. It is now `composer deps:audit`.

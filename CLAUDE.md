# CLAUDE.md

Offline-first, multi-currency POS SaaS for small Zimbabwean retailers.
Spec: `docs/POS_SaaS_Specification_v3.0.docx`. Plan: `docs/ROADMAP.md`. Decisions: `docs/adr/`.
UI work: follow ADR 0024 and tick `docs/SNEAT_UI_CHECKLIST.md` as items land.
When the spec and an ADR disagree, the ADR wins.

## Layout

- `apps/platform/` Laravel 13: the API, queue workers and the Inertia React back-office dashboard.
  Run PHP commands from here.
- `apps/` will also hold `pos-web` (browser POS), `pos-mobile` (Expo) and `website` (public site).
- `packages/` shared TypeScript: `@pos/core` (money rules), generated API types, UI tokens.
- `test-vectors/` JSON money and tax cases shared by PHP and TypeScript.
- Laravel code is organised by business area: `apps/platform/app/Domain/<Area>/{Actions,Models,Data,...}`.
  Controllers are thin; use Actions, Form Requests and Policies.

## Commands (from `apps/platform/`)

- `php artisan test` (Pest, against PostgreSQL `techpos_test`)
- `composer test` (Pint check, Larastan, tests)
- `composer ci:check` (everything CI runs, including `composer deps:audit`: `composer audit` and `pnpm audit`)
- `composer mutate` (Pest mutation testing on `app/Domain/Money`, covered-only score >= 95; needs PCOV or Xdebug;
  not part of `composer test`, so run it before pushing a money change. Mark only true equivalent
  mutants with `// @pest-mutate-ignore: <Mutator>` and say why)
- New code is analysed at Larastan level max via `phpstan-strict.neon`: add each new area's
  path there. `phpstan.neon` (level 7) only covers starter-kit code until Stage 2 replaces it.
- API errors use `App\Support\Http\ProblemDetails`; never build error JSON by hand.
- `vendor/bin/pint` to format PHP; `pnpm exec vp check --fix` to format TS
- Package manager is **pnpm**, never npm or yarn.

## Workflow

- Test first. Write the failing Pest test, then the code.
- **Never run `git commit` or `git push`.** The user stages and commits every change themselves.
  Leave changes in the working tree and summarise them.
- Every change references a spec requirement ID (for example CUR-07) where one applies.

## Money rules (ADR 0002)

- Money is integer minor units plus an ISO currency code, via `brick/money`. **Never floats**,
  including in JSON, casts and tests.
- Rounding, tax, conversion, denomination rounding, surcharges, fees and weighted average cost
  each live in **one** function in `app/Domain/Money`. Never do money arithmetic inline.
- A sale has one transaction currency. Tenders and change can be in any enabled currency; each
  stores its rate and its converted amount. Stored rates and amounts are never recomputed.
- Every sale must satisfy: tenders converted - change converted = total + rounding lines.
- Money changes need new test vectors and must keep the mutation score.

## Tenant scope (ADR 0003)

- Every tenant table has `business_id` and uses the `BelongsToBusiness` scope. Never filter by
  `business_id` by hand and never use `withoutGlobalScopes()` on tenant models outside tests.
- PostgreSQL row-level security is the second guard. Every new tenant table needs
  `RowLevelSecurity::enableFor()` in its migration and a cross-tenant test that expects failure.
- `App\Domain\Tenancy\TenantContext` holds the current business; in tests use the
  `createBusiness()` and `inBusiness()` helpers from `tests/Pest.php`.
- Back-office web routes go in the `auth, phone.verified, business, owner.2fa, licence.writable`
  middleware group in `routes/web.php` (ADR 0011, ADR 0016). `SetTenantContext` sets the business
  from the session.
- What a business may use (modules, shop/device/staff limits, suspension) comes only from
  `App\Domain\Licensing\Entitlements` (ADR 0016); never read the plan directly.

## Never-delete tables (ADR 0004)

Sales, sale lines, tenders, change parts, stock movements, cash movements, account and wallet
entries, fiscal receipts and the audit log are append-only. No `update()` or `delete()` on them,
ever. Correct mistakes with a reversing row. A database trigger enforces this.

## Offline and sync (ADR 0006)

- Primary keys are UUIDv7. Every upload, webhook and payment callback is idempotent.
- Never reject a completed sale; flag it.
- Every feature answers: what happens offline, what if sync is delayed by days, what if two
  devices change the same thing.

## Other rules

- External services (Paynow, EcoCash, WhatsApp, SMS, FDMS, PowerSync) only behind interfaces
  in `Contracts/`, with fakes in tests.
- FDMS: store every request and response, versioned. Follow `docs/fdms/` exactly.
- Schema changes are expand then contract across releases; no destructive migration.
- Phase 2 and unfinished features behind Pennant flags.
- All user-facing strings go through translation files.
- Write an audit log entry for every money, stock or permission change.
- Never commit secrets or `.env`.

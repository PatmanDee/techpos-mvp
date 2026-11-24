# 0001. Repository and code layout

- Status: Accepted
- Date: 2026-11-24
- Spec: sections 4, 15.1

## Context

The product has one server and several user-facing apps: the back-office dashboard, the browser
POS, the mobile POS and a public website. Grouping the repository into "backend" and "frontend"
would put four separately deployed apps into one folder, so we group by app instead.

## Decision

One monorepo with pnpm workspaces, organised by deployable app.

| Path | Contents |
|---|---|
| `apps/platform` | Laravel: API, queue workers and the Inertia back-office dashboard (`@pos/platform`) |
| `apps/pos-web` | Browser POS: Vite React PWA |
| `apps/pos-mobile` | Expo React Native POS (from Stage 2.5) |
| `apps/website` | Public marketing site: pricing, sign-up, help (when built) |
| `packages/core` | `@pos/core`: money, tax, rounding, currency, pricing, receipt numbers |
| `packages/api-types` | Types and clients generated from the OpenAPI document |
| `packages/ui` | Shared design tokens and components |
| `test-vectors/` | JSON cases run by both the PHP and TypeScript suites |
| `docs/` | Spec, roadmap, ADRs, runbooks, FDMS documentation |

Folders are created when their app is started, not before.

The back-office dashboard stays inside `apps/platform` (Inertia), so the API and dashboard ship
as one deployable, as the spec intends. If it ever needs to scale or release separately, it can
move to its own app, because every operation it needs is also exposed through the API.

Laravel code is organised by business area, not by framework layer:

```
apps/platform/app/Domain/<Area>/   Money, Tenancy, Identity, Devices, Catalogue, Sales,
                                   Inventory, Payments, Customers, Cash, Fiscal, Messaging,
                                   Sync, Reporting
    Actions/   one class per use case, single public handle() method
    Models/    Eloquent models for the area
    Data/      value objects and DTOs
    Events/, Policies/, Enums/, Contracts/ (interfaces for external services)
apps/platform/app/Http/Controllers/Api/V1/<Area>/   thin controllers
apps/platform/app/Http/Requests/Api/V1/<Area>/      Form Requests
```

`app/Domain/Money` is plain PHP with no Laravel dependency.

External services (Paynow, EcoCash, WhatsApp, SMS, FDMS, PowerSync) sit behind interfaces in
`Contracts/` with fakes used in tests and local development until credentials exist.

## Consequences

Turborepo is added when there is more than one TypeScript package to orchestrate.

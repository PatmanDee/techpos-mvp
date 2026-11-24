# 0007. API versioning and old app versions

- Status: Accepted
- Date: 2026-11-24

## Decision

- Base path `/api/v1`. Errors are RFC 9457 problem details (`application/problem+json`).
- Every client sends `X-App-Version` and `X-App-Platform`. The API supports the current app
  version and the two before it.
- A configurable minimum version per platform. Below it the API answers `426 Upgrade Required`
  with a problem document; the app blocks selling only after it has uploaded its pending writes.
  Used only when it really matters, for example a fiscal rule change.
- The upload endpoint always accepts pending sales from an unsupported version so no sale is
  lost; it flags them instead.
- OpenAPI 3.1 is generated from the code; TypeScript types and clients are generated from it
  into `packages/api-types`.
- Unfinished and Phase 2 features sit behind Laravel Pennant feature flags; the fiscal module is
  a per-business flag.
- Fiscal logic changes ship only in store releases, never over-the-air updates.

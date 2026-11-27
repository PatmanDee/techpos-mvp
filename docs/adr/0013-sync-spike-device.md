# 0013. Sync spike, device side: @pos/core, the Expo app, registration options

- Status: Accepted for the build. The measurements section is filled in after the run on a
  2 GB phone.
- Date: 2026-11-27
- Refines: [ADR 0005](0005-authentication.md), [ADR 0009](0009-money-kernel-rules.md),
  [ADR 0012](0012-sync-spike-server-side.md)
- Spec: DEV-01, EMP-03, RCP-06, 5.4
- Code: `packages/core`, `apps/pos-mobile`, `apps/platform/app/Domain/Devices/Actions/ListRegistrationOptions.php`,
  `apps/platform/app/Console/Commands/SetOwnPin.php`

## Decision

### @pos/core

- A TypeScript port of the PHP money kernel: exact fractions with BigInt, rounded once, half
  up (a tie away from zero, as brick/money does). Money is `{ currency, minor }` with integer
  minor units, exactly as it travels in JSON and sits in SQLite. Never a float.
- It covers conversion, tax, allocation, cart totals, settlement and change, fees and the
  balance check, and passes every case in `/test-vectors`, as the PHP kernel does. Both run
  in CI.
- Currencies are an explicit list (USD, ZWG, ZAR, BWP and a few neighbours). An unknown
  code is refused, not guessed.

### Registering a phone

- `POST /api/v1/devices/register/options` takes phone and password. It returns the
  businesses, stores and counters where the person may manage devices, and whether the
  second factor will be an authenticator code or a code sent to the phone. Registering still
  needs that second factor.
- It shares the registration rate limit, and fails the same way as registration for an
  unknown number, a wrong password, or staff with no password (`CheckPassword`). Someone who
  knows the password but not the second factor learns only the names of the businesses
  they belong to.

### The app

- Expo SDK 58 with pnpm isolated installs, built as a development build with EAS (cloud).
  The SDK 58 monorepo guide needs no Metro changes.
- PowerSync React Native 2.4 with op-sqlite **18.2.0**. PowerSync 2.4 supports op-sqlite
  from 17.1 up to, but not including, 19. The local database is encrypted with SQLCipher,
  with a random key in `expo-secure-store` (Android Keystore). The device token and server
  address are kept there too.
- **PIN check offline:** PBKDF2-SHA256 through `react-native-quick-crypto` (native), against
  every active member's synced hash until one matches (ADR 0005: the PIN identifies the
  person). After 5 wrong PINs the phone waits 30 seconds, doubling each time. Failed PINs
  are not yet written to the server's audit log from the phone.
- **One sale = one local write transaction** of the sale, its line, tenders and change, so it
  uploads as one batch (ADR 0012). The idempotency key is
  `table:id:op:clientId`: the same on every retry of a write, unique per write. Every item
  carries the sale's device time. Booleans are converted from SQLite's 1/0 to JSON
  true/false before upload.
- **Receipt numbers:** device prefix plus a local sequence that only goes up. After a
  reinstall it continues from the highest number this device has synced.
- **Spike shortcuts, each removed by a later stage:**
  - shop rates typed on the phone (Stage 3 brings dated server rates)
  - one free-text item with a fixed tax category (Stage 3 catalogue)
  - cash tenders only (Stage 7 payments)
  - plain HTTP to this PC's address (`usesCleartextTraffic`); production uses HTTPS only
  - screens switched by state rather than Expo Router
- **PINs:** `php artisan pos:set-pin` sets your own PIN through `SetPin`, with its rules and
  audit, until the employee pages exist.
- Spike measurements are kept in a local-only table and shown in the app: PIN check, sale
  write and upload times, and upload payload size.

## Measurements (to fill in after the run)

| Measure | Target | Result |
|---|---|---|
| PIN check, 1 member, 60,000 iterations | < 300 ms | |
| Sale write (one transaction) | | |
| Upload of one sale (round trip) | | |
| Upload payload, one sale | | |
| Time for a sale to appear on the second phone | | |
| App memory while selling (PSS) | | |
| Phone | 2 GB RAM, Android ? | |

## Consequences

- The PBKDF2 iteration count stays at 60,000 only if the PIN check meets the target on the
  2 GB phone; otherwise ADR 0010's setting is lowered and recorded here.
- Stages 3 to 8 start only after the measurements are recorded and the spike passes
  (ROADMAP).

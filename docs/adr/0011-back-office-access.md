# 0011. Back office access: phone verification, password reset, owner 2FA, current business, onboarding

- Status: Accepted
- Date: 2026-11-27
- Refines: [ADR 0003](0003-tenancy.md), [ADR 0005](0005-authentication.md),
  [ADR 0010](0010-tenancy-devices-and-pins-implementation.md)
- Spec: ONB-01 to ONB-05, 13.6
- Code: `apps/platform/app/Http/Middleware`, `app/Http/Controllers/{Auth,Business}`,
  `app/Domain/Identity/{Actions,BackOfficeAccess.php}`

## Decision

### The gates, in order

A back-office page is reached through four checks, each a middleware:

1. `auth`: signed in with phone and password (and the 2FA challenge, if 2FA is on).
2. `phone.verified`: the sign-up code has been entered.
3. `business`: a business is chosen; otherwise go to the chooser, or to onboarding when the
   person has none.
4. `owner.2fa`: an owner of the chosen business has 2FA turned on.

Personal settings, the business chooser and onboarding need only 1 and 2, so an owner can
always reach the page that turns 2FA on.

### Phone verification (ONB-01)

- Signing up sends a sign-up code. Until it is entered the person can only see the
  verification page or sign out.
- An unverified account still reserves its phone number. The real holder of the number takes
  it over with a password reset, which proves the phone.

### Password reset

- By one-time code only; there is no email reset.
- Asking for a code always gives the same answer, whether or not the number has an account.
- Only people who already have a password can reset it. Staff who use a PIN never gain a
  back-office password this way.
- A successful reset marks the phone verified, signs out every other browser, and does not
  sign the person in. 2FA is left as it was, so a reset never bypasses it.
- The new password is validated before the code is checked, so a typing mistake does not
  use up the code.

### Owner 2FA (13.6)

- For now 2FA means an authenticator app plus recovery codes (Fortify). **Codes by WhatsApp or
  SMS at sign-in are deferred** until a real messaging provider is configured: the spec allows
  either, and a factor that cannot be delivered would lock owners out.
- It is enforced per business: the rule applies when the person is an owner of the business
  they are working in. A person who owns one business and manages another needs 2FA only to
  open the one they own. Registering a device already needs a second factor (ADR 0010).
- 2FA that was started but never confirmed does not count.

### Current business

- The chosen business id is kept in the session (`current_business_id`) and is never trusted:
  `SetTenantContext` checks it on every request against the person's memberships, then sets
  the tenant context (business and person). A choice that is no longer valid is dropped.
- A business can be opened when the membership is active and its role grants
  `backoffice.access`. Cashiers and stock clerks cannot open the back office even if they have
  a password from another business.
- Someone with exactly one such business gets it without choosing.
- Each web request starts by clearing any tenant context left on the connection.
- Roles are only visible inside their own business, so each membership is checked in that
  business's context (`BackOfficeAccess`).

### Onboarding (ONB-02 to ONB-05)

- One form: business details, VAT registration, currencies, first store. It calls
  `CreateBusiness`, and the new business becomes the current one. A person may add more
  businesses later.
- Currencies offered: USD, ZWG and ZAR. The base currency is USD or ZWG and is always
  enabled. One currency alone is allowed (CUR-11).
- **TIN: 10 digits. VAT number: 9 digits.** Digits only; spaces and dashes typed by the person
  are removed. Asked for, and stored, only when the business is VAT-registered. The lengths
  are in `config/pos.php` (`tax_ids`), confirmed by the product owner on 2026-11-27 but not
  yet by an official ZIMRA document; no check digit is validated.

## Consequences

- Every new back-office route goes in the `auth, phone.verified, business, owner.2fa` group.
- Password resets and phone verification are not in the audit log, because that log belongs
  to a business and these events belong to a person. They need an account-level security log
  before launch.
- When the official FDMS document arrives, re-check the TIN and VAT formats; a change is a
  config change unless a check digit is required.
- WhatsApp or SMS 2FA at sign-in needs its own one-time-code purpose and a challenge screen
  when it is built.

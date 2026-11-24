# 0005. Authentication: back office accounts, registered devices and PINs

- Status: Accepted (supersedes the phone-OTP login in spec 9.2)
- Date: 2026-11-24
- Spec: ONB-01, EMP-03, EMP-05, RET-06, 7.1, 13.6

## Context

95% of use is on the POS phone, by staff who share it. The model follows Loyverse: a full
account signs the device in once, then staff use a short PIN.

## Decision

### Back office and owner view

- Owners and managers sign in with **phone number + password**.
- Owners must use 2FA: authenticator app or OTP, plus recovery codes.
- OTPs are sent by WhatsApp with SMS fallback, and only for sign-up, password reset and signing
  in on a new device. OTP requests and verifications are rate-limited per phone and per IP;
  codes are stored hashed and expire quickly.

### Registering a POS device

- The owner (or a permitted manager) signs the POS app in once with phone + password, plus 2FA
  the first time on that device, and binds it to a store and counter.
- The server returns a device token (Sanctum, device-scoped abilities) and the device prefix.
- After that the app never asks for the account password again. Everyone uses their PIN.

### PINs

- Exactly 4 digits, unique within the business: the PIN identifies the employee.
- Obvious PINs are rejected (all same digit, ascending or descending runs such as 1234 and 4321,
  and a short deny list).
- Set and reset by an owner or manager from the back office or owner view.
- Stored on the server as salted hashes; synced to devices only as salted hashes inside the
  SQLCipher database whose key is in the device keystore.
- A PIN only unlocks a registered device. It never authenticates to the back office or the API
  on its own; API calls use the device token, and the PIN identifies the acting employee.
- Lockout on the device: after 5 wrong PINs wait 30 seconds, doubling each time; after 10, a
  manager PIN is required. Every failure is written to the audit log; repeated failures alert
  the owner.
- Auto-lock after a configurable idle time; quick PIN to resume.
- Voids, refunds above the limit, price overrides and no-sale drawer opens require a manager PIN.

## Consequences

- Fortify's email login and registration are replaced by phone-number equivalents; Fortify's
  2FA (TOTP and recovery codes) is kept.
- Because 4-digit PIN hashes are brute-forceable if the device database leaks, the security of
  the PIN rests on SQLCipher plus the keystore, and on remote deactivation. The hash algorithm
  and cost are chosen in Stage 2 so a low-end phone verifies a PIN in under 300 ms.

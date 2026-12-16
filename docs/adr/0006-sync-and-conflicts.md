# 0006. Sync upload and conflict resolution

- Status: Accepted (amends spec 9.3 and 7.6)
- Date: 2026-11-24
- Spec: sections 5.3, 7, 9.3

## Decision

- Downloads go through PowerSync sync rules; every upload goes through
  `POST /api/v1/sync/upload` as an ordered batch.
- Every item carries an idempotency key. A repeated key returns the original result.
- Append-only tables accept PUT only; PATCH or DELETE on them is refused for that item and
  logged as a client defect.
- Completed sales are never refused. The server recomputes totals with the PHP money rules and
  stores a mismatch flag for the owner (LPV-07).
- **Mutable tables: per-field last-write-wins on the device timestamp** of each field change, not
  the server receive time, so a stale offline edit arriving days later does not overwrite a newer
  one. If the device's clock is flagged (more than 5 minutes from server time), its changes fall
  back to server receive time. Overwritten values are logged.
- **Deactivated devices** (changed 2026-12-16, ADR 0025 slice 19): deactivation revokes the token,
  so the till cannot upload by itself. Someone who may manage devices signs in on that till and gets
  a one-hour, upload-only token. Their sign-in is the approval: everything is stored under the till
  that made it, counts at once, and each sale, refund and void is flagged `device_retired`. A sale
  made after the deactivation is kept and flagged too, because a completed sale is never refused.
  (Before: held for owner approval, and refused when timestamped after deactivation. Never built.)
- Devices with more than 7 days offline must sync before opening a new shift (configurable).

## Consequences

- Each mutable field change must carry its own device timestamp in the upload payload.
- Clock skew is measured on every upload and stored on the device record.

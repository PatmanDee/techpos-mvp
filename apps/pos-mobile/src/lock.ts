/**
 * ADR 0025 section 2: the till locks to the PIN screen after the business's
 * idle time (2 minutes by default) and whenever it has been in the
 * background for more than 30 seconds, because a personal phone also holds
 * the person's own apps.
 */
export const IDLE_LOCK_MS = 2 * 60_000;
export const BACKGROUND_LOCK_MS = 30_000;

export function idleTooLong(
    lastActivity: number,
    now: number,
    idleMs: number = IDLE_LOCK_MS,
): boolean {
    return now - lastActivity >= idleMs;
}

/** On coming back to the app: locked if it was away for more than 30 s. */
export function awayTooLong(
    wentToBackground: number | null,
    now: number,
): boolean {
    return (
        wentToBackground !== null && now - wentToBackground > BACKGROUND_LOCK_MS
    );
}

import { ApiError } from '../api';
import type { MessageKey } from '../i18n';

/**
 * DEV-02, ADR 0025 slice 19: taking a till out of a business. The steps
 * come in as functions, so every order of events is tested on Node.
 *
 * - The phone is marked "leaving" before the server is asked, so a lost
 *   answer is settled later, even after a restart.
 * - The phone is cleared only when the server no longer knows its token
 *   and nothing is waiting to upload.
 */

/** May it sell? "leaving": sign-out asked, answer lost. "retired": the server refused its token. */
export type Standing = 'active' | 'leaving' | 'retired';

/** What is stored on the phone; "clearing" is finished at the next start. */
export type Mark = 'leaving' | 'retired' | 'clearing';

export type Blocker = 'offline' | 'waiting' | 'shift';

export type LeaveSteps = {
    /** Everything in the upload queue, and whether this till's shift is open. */
    facts: () => Promise<{ waiting: number; shiftOpen: boolean }>;
    mark: (mark: Mark | null) => Promise<void>;
    /** GET /api/v1/device: whether the server still knows this till. */
    ask: () => Promise<void>;
    /** POST /api/v1/devices/{id}/deactivate, with the PIN. */
    deactivate: () => Promise<void>;
    /** Clears the database, pictures and token. */
    wipe: () => Promise<void>;
};

export type SignOutResult =
    | { kind: 'done' }
    | { kind: 'blocked'; blockers: Blocker[] }
    | { kind: 'refused'; message: string }
    | { kind: 'unknown' };

export function signOutBlockers(facts: {
    connected: boolean;
    waiting: number;
    shiftOpen: boolean;
}): Blocker[] {
    const blockers: Blocker[] = [];

    if (!facts.connected) {
        blockers.push('offline');
    }

    if (facts.waiting > 0) {
        blockers.push('waiting');
    }

    if (facts.shiftOpen) {
        blockers.push('shift');
    }

    return blockers;
}

/**
 * Whether our API said this device's token is no good. A bare 401 from a
 * proxy or a Wi-Fi sign-in page is not enough to stop a till selling.
 */
export function tokenRefused(error: unknown): boolean {
    return (
        error instanceof ApiError &&
        error.status === 401 &&
        typeof error.problem === 'object' &&
        error.problem !== null &&
        (error.problem as { status?: unknown }).status === 401
    );
}

type Known = 'yes' | 'gone' | 'unknown';

async function known(steps: Pick<LeaveSteps, 'ask'>): Promise<Known> {
    try {
        await steps.ask();

        return 'yes';
    } catch (error) {
        return tokenRefused(error) ? 'gone' : 'unknown';
    }
}

async function clear(steps: LeaveSteps): Promise<boolean> {
    try {
        await steps.wipe();

        return true;
    } catch {
        return false;
    }
}

export async function signOut(steps: LeaveSteps): Promise<SignOutResult> {
    const facts = await steps.facts();
    const blockers = signOutBlockers({ connected: true, ...facts });

    if (blockers.length > 0) {
        return { kind: 'blocked', blockers };
    }

    const before = await known(steps);

    if (before === 'unknown') {
        return { kind: 'blocked', blockers: ['offline'] };
    }

    if (before === 'yes') {
        await steps.mark('leaving');

        try {
            await steps.deactivate();
        } catch (error) {
            if (!tokenRefused(error)) {
                // A clear "no" (a wrong PIN, no right): nothing changed.
                if (
                    error instanceof ApiError &&
                    error.status >= 400 &&
                    error.status < 500
                ) {
                    await steps.mark(null);

                    return { kind: 'refused', message: error.message };
                }

                return { kind: 'unknown' };
            }
        }
    }

    return (await clear(steps)) ? { kind: 'done' } : { kind: 'unknown' };
}

/** Settles a sign-out whose answer was lost. */
export async function finishSignOut(
    steps: LeaveSteps,
): Promise<Standing | 'done' | 'unknown'> {
    const now = await known(steps);

    if (now === 'unknown') {
        return 'unknown';
    }

    if (now === 'yes') {
        await steps.mark(null);

        return 'active';
    }

    if ((await steps.facts()).waiting > 0) {
        await steps.mark('retired');

        return 'retired';
    }

    return (await clear(steps)) ? 'done' : 'unknown';
}

/** "Check again": whether the back office has retired this till. Clears nothing. */
export async function checkStanding(
    steps: Pick<LeaveSteps, 'ask' | 'mark'>,
): Promise<Standing | 'unknown'> {
    const now = await known(steps);

    if (now === 'unknown') {
        return 'unknown';
    }

    await steps.mark(now === 'yes' ? null : 'retired');

    return now === 'yes' ? 'active' : 'retired';
}

/** What Unlock says when there is nobody to pick. */
export function noStaffMessage(sync: {
    hasSynced: boolean;
    connected: boolean;
}): MessageKey {
    if (!sync.hasSynced) {
        return sync.connected ? 'unlock.downloading' : 'unlock.waiting';
    }

    return sync.connected ? 'unlock.noPins' : 'unlock.noPinsOffline';
}

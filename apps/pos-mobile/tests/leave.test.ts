import { beforeEach, describe, expect, it } from 'vite-plus/test';
import { ApiError } from '../src/api';
import {
    checkStanding,
    finishSignOut,
    noStaffMessage,
    signOut,
    signOutBlockers,
    tokenRefused,
    type LeaveSteps,
} from '../src/leave/leave';
import { deviceManagers } from '../src/till/rights';

/*
| DEV-02, ADR 0025 slice 19: signing a till out, finishing a sign-out whose
| answer was lost, and a till the back office retired. Nothing unsent is
| ever cleared.
*/

const gone = () => new ApiError(401, 'Unauthorized', { status: 401 });
const offline = () => new TypeError('Network request failed');

let log: string[];
let waiting: number;
let shiftOpen: boolean;
let deactivate: () => Promise<void>;
let ask: () => Promise<void>;
let wipe: () => Promise<void>;

const steps = (): LeaveSteps => ({
    facts: async () => ({ waiting, shiftOpen }),
    mark: async (mark) => void log.push(`mark:${mark ?? 'none'}`),
    ask: async () => {
        log.push('ask');
        await ask();
    },
    deactivate: async () => {
        log.push('deactivate');
        await deactivate();
    },
    wipe: async () => {
        log.push('wipe');
        await wipe();
    },
});

beforeEach(() => {
    log = [];
    waiting = 0;
    shiftOpen = false;
    ask = async () => undefined;
    deactivate = async () => undefined;
    wipe = async () => undefined;
});

describe('signOutBlockers', () => {
    it('names everything in the way', () => {
        expect(
            signOutBlockers({ connected: true, waiting: 0, shiftOpen: false }),
        ).toEqual([]);
        expect(
            signOutBlockers({ connected: false, waiting: 2, shiftOpen: true }),
        ).toEqual(['offline', 'waiting', 'shift']);
    });
});

describe('signOut', () => {
    it('marks the till before it asks, then clears it', async () => {
        expect(await signOut(steps())).toEqual({ kind: 'done' });
        expect(log).toEqual(['ask', 'mark:leaving', 'deactivate', 'wipe']);
    });

    it('does not ask the server while something is unsent or a shift is open', async () => {
        waiting = 1;
        shiftOpen = true;
        expect(await signOut(steps())).toEqual({
            kind: 'blocked',
            blockers: ['waiting', 'shift'],
        });
        expect(log).toEqual([]);
    });

    it('stays as it was when the server cannot be reached', async () => {
        ask = () => Promise.reject(offline());
        expect(await signOut(steps())).toEqual({
            kind: 'blocked',
            blockers: ['offline'],
        });
        expect(log).toEqual(['ask']);
    });

    it('goes back to selling when the server refuses the PIN', async () => {
        deactivate = () =>
            Promise.reject(new ApiError(403, 'PIN not accepted.', null));
        expect(await signOut(steps())).toEqual({
            kind: 'refused',
            message: 'PIN not accepted.',
        });
        expect(log.at(-1)).toBe('mark:none');
    });

    it('keeps the mark when the answer is lost, or the server fails', async () => {
        for (const error of [offline(), new ApiError(502, 'Bad', null)]) {
            log = [];
            deactivate = () => Promise.reject(error);
            expect(await signOut(steps())).toEqual({ kind: 'unknown' });
            expect(log).toEqual(['ask', 'mark:leaving', 'deactivate']);
        }
    });

    it('clears a till the server had already retired', async () => {
        ask = () => Promise.reject(gone());
        expect(await signOut(steps())).toEqual({ kind: 'done' });
        expect(log).toEqual(['ask', 'wipe']);
    });

    it('can be finished later if clearing fails', async () => {
        wipe = () => Promise.reject(new Error('disk'));
        expect(await signOut(steps())).toEqual({ kind: 'unknown' });
    });
});

describe('finishSignOut', () => {
    it('clears once the server no longer knows the token', async () => {
        ask = () => Promise.reject(gone());
        expect(await finishSignOut(steps())).toBe('done');
        expect(log).toEqual(['ask', 'wipe']);
    });

    it('never clears unsent records', async () => {
        ask = () => Promise.reject(gone());
        waiting = 3;
        expect(await finishSignOut(steps())).toBe('retired');
        expect(log).toEqual(['ask', 'mark:retired']);
    });

    it('goes back to selling if the request never arrived', async () => {
        expect(await finishSignOut(steps())).toBe('active');
        expect(log).toEqual(['ask', 'mark:none']);
    });

    it('waits while the server cannot be reached', async () => {
        ask = () => Promise.reject(offline());
        expect(await finishSignOut(steps())).toBe('unknown');
        expect(log).toEqual(['ask']);
    });
});

describe('checkStanding', () => {
    it('finds that the back office retired the till, and clears nothing', async () => {
        ask = () => Promise.reject(gone());
        expect(await checkStanding(steps())).toBe('retired');
        expect(log).toEqual(['ask', 'mark:retired']);
    });

    it('finds that the till is still registered', async () => {
        expect(await checkStanding(steps())).toBe('active');
        expect(log).toEqual(['ask', 'mark:none']);
    });
});

describe('tokenRefused', () => {
    it('believes only our own API', () => {
        expect(tokenRefused(gone())).toBe(true);
        // A Wi-Fi sign-in page or a proxy, not a problem document.
        expect(tokenRefused(new ApiError(401, 'HTTP 401', null))).toBe(false);
        expect(tokenRefused(new ApiError(403, 'No', { status: 403 }))).toBe(
            false,
        );
        expect(tokenRefused(offline())).toBe(false);
    });
});

describe('noStaffMessage', () => {
    it('says whether PINs are still to come or nobody has one', () => {
        expect(noStaffMessage({ hasSynced: false, connected: false })).toBe(
            'unlock.waiting',
        );
        expect(noStaffMessage({ hasSynced: false, connected: true })).toBe(
            'unlock.downloading',
        );
        expect(noStaffMessage({ hasSynced: true, connected: true })).toBe(
            'unlock.noPins',
        );
        expect(noStaffMessage({ hasSynced: true, connected: false })).toBe(
            'unlock.noPinsOffline',
        );
    });
});

describe('deviceManagers', () => {
    it('lists staff with a PIN who may manage devices, approver or not', () => {
        const person = (id: string, role_id: string, pin: string | null) => ({
            id,
            role_id,
            display_name: id,
            pin_hash: pin,
        });
        const roles = [
            { id: 'r1', permissions: '["devices.manage"]', limits: '{}' },
            { id: 'r2', permissions: '["approvals.give"]', limits: '{}' },
        ];

        expect(
            deviceManagers(
                [
                    person('a', 'r1', 'h'),
                    person('b', 'r2', 'h'),
                    person('c', 'r1', null),
                ],
                roles,
            ).map((p) => p.id),
        ).toEqual(['a']);
    });
});

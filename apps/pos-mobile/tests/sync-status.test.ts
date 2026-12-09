import { expect, it } from 'vite-plus/test';
import { syncPill } from '../src/sync/status';

// ADR 0025 section 5: calm, never alarming; sales, not rows.
const base = { connected: true, uploading: false, salesWaiting: 0, flagged: 0 };

it('is green and says Online when nothing is waiting', () => {
    expect(syncPill(base)).toEqual({ tone: 'online', label: 'Online' });
});

it('is grey offline, with the sales still to upload', () => {
    expect(syncPill({ ...base, connected: false })).toEqual({
        tone: 'offline',
        label: 'Offline',
    });
    expect(syncPill({ ...base, connected: false, salesWaiting: 1 }).label).toBe(
        'Offline · 1 sale to upload',
    );
    expect(syncPill({ ...base, connected: false, salesWaiting: 3 }).label).toBe(
        'Offline · 3 sales to upload',
    );
});

it('is blue while sales upload', () => {
    expect(syncPill({ ...base, salesWaiting: 3 })).toEqual({
        tone: 'uploading',
        label: 'Uploading 3…',
    });
    expect(syncPill({ ...base, uploading: true }).tone).toBe('uploading');
});

it('is amber only when the server flagged a sale', () => {
    expect(syncPill({ ...base, connected: false, flagged: 1 })).toEqual({
        tone: 'attention',
        label: 'Needs attention',
    });
});

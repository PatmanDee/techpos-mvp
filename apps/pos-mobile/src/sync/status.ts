import { plural, t } from '../i18n';

/**
 * ADR 0025 section 5: the sync pill is calm. Offline is grey, never red; the
 * count is of sales, not database rows; amber only when the server flagged
 * a sale or refused a batch.
 */
export type SyncTone = 'online' | 'offline' | 'uploading' | 'attention';

export type SyncFacts = {
    connected: boolean;
    uploading: boolean;
    /** Sales made on this till that the server has not confirmed yet. */
    salesWaiting: number;
    /** Sales the server stored with a flag, not yet seen by anyone. */
    flagged: number;
};

export function syncPill(facts: SyncFacts): { tone: SyncTone; label: string } {
    if (facts.flagged > 0) {
        return { tone: 'attention', label: t('sync.attention') };
    }

    if (facts.connected && (facts.uploading || facts.salesWaiting > 0)) {
        return {
            tone: 'uploading',
            label:
                facts.salesWaiting > 0
                    ? t('sync.uploading', { count: facts.salesWaiting })
                    : t('sync.uploadingNone'),
        };
    }

    if (!facts.connected) {
        return {
            tone: 'offline',
            label:
                facts.salesWaiting > 0
                    ? plural(
                          'sync.offlineWaitingOne',
                          'sync.offlineWaiting',
                          facts.salesWaiting,
                      )
                    : t('sync.offline'),
        };
    }

    return { tone: 'online', label: t('sync.online') };
}

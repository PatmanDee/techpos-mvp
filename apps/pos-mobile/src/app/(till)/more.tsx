import { router } from 'expo-router';
import { useEffect } from 'react';
import { ScrollView, StyleSheet, View } from 'react-native';
import { useApp, useSession } from '../../app-state';
import { SignOutCard } from '../../components/SignOutCard';
import { SyncPill } from '../../components/SyncPill';
import { ZimOrbitLogo } from '../../components/ZimOrbitLogo';
import { APP_VERSION } from '../../config';
import { useRows } from '../../db/hooks';
import { t } from '../../i18n';
import {
    countFlagText,
    flagText,
    stockFlagText,
    ticketFlagText,
} from '../../receipt/receipt';
import { useShift } from '../../shifts/useShift';
import { useSync } from '../../sync/SyncProvider';
import { spacing, type Appearance } from '../../theme';
import { Button, Card, Chip, Row, Text } from '../../ui';
import { when } from '../../when';

/**
 * ADR 0025 section 6: Sync status, Lock, Switch cashier, Appearance, About,
 * and the spike measurements while the 2 GB phone check is open.
 */
type Flag = {
    sale_id: string;
    kind: string | null;
    reason: string;
    receipt_number: string | null;
    adjusted_at: string | null;
};
type Metric = { kind: string; count: number; average: number; worst: number };

export default function More() {
    const { db, lock, appearance, setAppearance } = useApp();
    const session = useSession();
    const sync = useSync();
    const shifts = useShift();
    const flags = useRows<Flag>(
        db,
        `SELECT f.sale_id, f.kind, f.reason, s.receipt_number, COALESCE(a.occurred_at, e.occurred_at, v.occurred_at) AS adjusted_at FROM sync_flags f
         LEFT JOIN sales s ON s.id = f.sale_id
         LEFT JOIN stock_adjustments a ON a.id = f.sale_id
         LEFT JOIN stock_count_entries e ON e.id = f.sale_id
         LEFT JOIN open_ticket_versions v ON v.id = f.sale_id
         ORDER BY f.created_at DESC LIMIT 20`,
    );
    const metrics = useRows<Metric>(
        db,
        'SELECT kind, count(*) AS count, avg(value) AS average, max(value) AS worst FROM spike_metrics GROUP BY kind ORDER BY kind',
    );

    // Opening this screen is how someone sees the flags; the pill calms down.
    useEffect(() => {
        if (sync.flagged > 0) {
            void db.execute(
                'UPDATE sync_flags SET seen_at = ? WHERE seen_at IS NULL',
                [new Date().toISOString()],
            );
        }
    }, [db, sync.flagged]);

    const detail =
        flags.length > 0 && sync.tone === 'attention'
            ? t('sync.detail.attention', { count: sync.flagged })
            : sync.tone === 'offline'
              ? t('sync.detail.offline')
              : sync.tone === 'uploading'
                ? t('sync.detail.uploading')
                : t('sync.detail.online');

    const appearances: Appearance[] = ['system', 'light', 'dark'];

    return (
        <ScrollView contentContainerStyle={styles.screen}>
            <Card>
                <Row>
                    <Text variant="heading">{t('more.sync')}</Text>
                    <SyncPill />
                </Row>
                <Text>{detail}</Text>
                <Text variant="muted">
                    {t('sync.detail.lastUpload', {
                        when:
                            sync.lastUpload === null
                                ? t('when.never')
                                : when(sync.lastUpload),
                    })}
                </Text>
                {flags.map((flag) => (
                    <Text
                        key={`${flag.sale_id}:${flag.reason}`}
                        variant="muted"
                    >
                        {flag.kind === 'ticket'
                            ? t('sync.detail.ticket', {
                                  when:
                                      flag.adjusted_at === null
                                          ? flag.sale_id.slice(0, 8)
                                          : when(flag.adjusted_at),
                                  reason: ticketFlagText(flag.reason),
                              })
                            : flag.kind === 'count'
                              ? t('sync.detail.count', {
                                    when:
                                        flag.adjusted_at === null
                                            ? flag.sale_id.slice(0, 8)
                                            : when(flag.adjusted_at),
                                    reason: countFlagText(flag.reason),
                                })
                              : flag.kind === 'adjustment'
                                ? t('sync.detail.adjustment', {
                                      when:
                                          flag.adjusted_at === null
                                              ? flag.sale_id.slice(0, 8)
                                              : when(flag.adjusted_at),
                                      reason: stockFlagText(flag.reason),
                                  })
                                : t('sync.detail.reason', {
                                      receipt:
                                          flag.receipt_number ??
                                          flag.sale_id.slice(0, 8),
                                      reason: flagText(flag.reason),
                                  })}
                    </Text>
                ))}
            </Card>

            {shifts.on && (
                <Card>
                    <Button
                        kind="outline"
                        label={t('more.shift')}
                        onPress={() => router.push('/shift')}
                    />
                </Card>
            )}

            <Card>
                <Button kind="outline" label={t('more.lock')} onPress={lock} />
                <Button
                    kind="text"
                    label={t('more.switchCashier')}
                    onPress={lock}
                />
                <Text variant="muted">{t('more.lockHint')}</Text>
            </Card>

            <Card>
                <Text variant="heading">{t('more.appearance')}</Text>
                <Row>
                    {appearances.map((a) => (
                        <Chip
                            key={a}
                            label={t(`more.appearance.${a}`)}
                            selected={appearance === a}
                            onPress={() => setAppearance(a)}
                        />
                    ))}
                </Row>
            </Card>

            <Card>
                <Text variant="heading">{t('more.about')}</Text>
                <ZimOrbitLogo size="small" />
                <Text>{t('more.version', { version: APP_VERSION })}</Text>
                <Text variant="muted">
                    {t('more.device', {
                        code: session.device.code,
                        name: session.device.name,
                    })}
                </Text>
            </Card>

            <SignOutCard />

            {metrics.length > 0 && (
                <Card>
                    <Text variant="heading">{t('more.metrics')}</Text>
                    {metrics.map((m) => (
                        <View key={m.kind}>
                            <Text variant="muted">
                                {t('more.metric', {
                                    kind: m.kind,
                                    average: Math.round(m.average),
                                    worst: Math.round(m.worst),
                                    count: m.count,
                                })}
                            </Text>
                        </View>
                    ))}
                </Card>
            )}
        </ScrollView>
    );
}

const styles = StyleSheet.create({
    screen: { padding: spacing.md, gap: spacing.md },
});

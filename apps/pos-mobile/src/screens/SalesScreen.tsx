import { format, money } from '@pos/core';
import type { PowerSyncDatabase } from '@powersync/react-native';
import { useEffect, useState } from 'react';
import { ScrollView, Text, View } from 'react-native';
import { t } from '../i18n';
import { Body, styles, Title } from '../ui';

/**
 * Sales from every phone of the business: this one's straight away, the
 * others' once they have synced. Plus the spike's measurements (ADR 0013).
 */
type SaleSummary = {
    id: string;
    receipt_number: string;
    currency: string;
    total_minor: number;
    device_id: string;
    device_created_at: string;
    server_received_at: string | null;
};

type Metric = {
    kind: string;
    count: number;
    average: number;
    worst: number;
    last_detail: string | null;
};

export function SalesScreen({
    db,
    deviceId,
}: {
    db: PowerSyncDatabase;
    deviceId: string;
}) {
    const [sales, setSales] = useState<SaleSummary[]>([]);
    const [metrics, setMetrics] = useState<Metric[]>([]);

    useEffect(() => {
        const abort = new AbortController();

        db.watch(
            `SELECT id, receipt_number, currency, total_minor, device_id, device_created_at, server_received_at
             FROM sales ORDER BY device_created_at DESC LIMIT 50`,
            [],
            {
                onResult: (r) =>
                    setSales((r.rows?._array ?? []) as SaleSummary[]),
            },
            { signal: abort.signal },
        );

        db.watch(
            `SELECT kind, COUNT(*) AS count, AVG(value) AS average, MAX(value) AS worst,
                    (SELECT detail FROM spike_metrics m2 WHERE m2.kind = m.kind ORDER BY created_at DESC LIMIT 1) AS last_detail
             FROM spike_metrics m GROUP BY kind ORDER BY kind`,
            [],
            { onResult: (r) => setMetrics((r.rows?._array ?? []) as Metric[]) },
            { signal: abort.signal },
        );

        return () => abort.abort();
    }, [db]);

    return (
        <ScrollView contentContainerStyle={styles.screen}>
            <Title>{t('sales.title')}</Title>
            {sales.length === 0 && <Body>{t('sales.empty')}</Body>}
            {sales.map((sale) => (
                <View key={sale.id} style={styles.card}>
                    <Text style={styles.body}>
                        {sale.receipt_number}{' '}
                        {format(money(sale.currency, sale.total_minor))}
                    </Text>
                    <Text style={styles.small}>
                        {sale.device_id === deviceId
                            ? t('sales.thisPhone')
                            : t('sales.otherPhone')}{' '}
                        · {sale.device_created_at}
                        {sale.server_received_at === null
                            ? ` · ${t('sales.pending')}`
                            : ''}
                    </Text>
                </View>
            ))}

            <Title>{t('metrics.title')}</Title>
            {metrics.map((m) => (
                <View key={m.kind} style={styles.card}>
                    <Text style={styles.body}>
                        {m.kind}: avg {Math.round(m.average)} · worst{' '}
                        {Math.round(m.worst)} · n={m.count}
                    </Text>
                    {m.last_detail !== null && (
                        <Text style={styles.small}>{m.last_detail}</Text>
                    )}
                </View>
            ))}
        </ScrollView>
    );
}

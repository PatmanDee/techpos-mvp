import type { PowerSyncDatabase } from '@powersync/react-native';
import { StatusBar } from 'expo-status-bar';
import { useEffect, useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { SafeAreaProvider, SafeAreaView } from 'react-native-safe-area-context';
import { openDatabase } from './src/db/database';
import { t } from './src/i18n';
import { RatesScreen } from './src/screens/RatesScreen';
import { RegisterScreen } from './src/screens/RegisterScreen';
import { SalesScreen } from './src/screens/SalesScreen';
import { SellScreen } from './src/screens/SellScreen';
import { UnlockScreen, type Cashier } from './src/screens/UnlockScreen';
import { loadSession, type Session } from './src/session';
import { TechposConnector } from './src/sync/connector';
import { Choice, Row } from './src/ui';

/**
 * Stage 2.5 spike app: register once, unlock with a PIN, sell offline,
 * sync through PowerSync and /api/v1/sync/upload (ADR 0012, ADR 0013).
 */
type Tab = 'sell' | 'sales' | 'rates';

export default function App() {
    const [db, setDb] = useState<PowerSyncDatabase | null>(null);
    const [session, setSession] = useState<Session | null | undefined>(
        undefined,
    );
    const [cashier, setCashier] = useState<Cashier | null>(null);
    const [tab, setTab] = useState<Tab>('sell');
    const [status, setStatus] = useState({ connected: false, queue: 0 });
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        Promise.all([openDatabase(), loadSession()])
            .then(([opened, saved]) => {
                setDb(opened);
                setSession(saved);
            })
            .catch((e: unknown) =>
                setError(e instanceof Error ? e.message : String(e)),
            );
    }, []);

    // Sync whenever the phone is registered; PowerSync retries on its own
    // while offline and uploads the queue when the network returns.
    useEffect(() => {
        if (db === null || session == null) {
            return;
        }

        void db.connect(new TechposConnector(session, db));

        const dispose = db.registerListener({
            statusChanged: (s) => {
                void db.getUploadQueueStats().then((stats) =>
                    setStatus({
                        connected: s.connected,
                        queue: stats.count,
                    }),
                );
            },
        });

        return () => {
            dispose();
            void db.disconnect();
        };
    }, [db, session]);

    let screen;

    if (error !== null) {
        screen = (
            <Text style={styles.message}>
                {t('common.error', { message: error })}
            </Text>
        );
    } else if (db === null || session === undefined) {
        screen = <Text style={styles.message}>…</Text>;
    } else if (session === null) {
        screen = <RegisterScreen onRegistered={setSession} />;
    } else if (cashier === null) {
        screen = <UnlockScreen db={db} onUnlocked={setCashier} />;
    } else if (tab === 'sell') {
        screen = <SellScreen db={db} session={session} cashier={cashier} />;
    } else if (tab === 'sales') {
        screen = <SalesScreen db={db} deviceId={session.device.id} />;
    } else {
        screen = <RatesScreen db={db} />;
    }

    return (
        <SafeAreaProvider>
            <SafeAreaView style={styles.app}>
                <StatusBar style="dark" />
                {session != null && (
                    <View style={styles.header}>
                        <Text style={styles.headerText}>
                            {session.device.business_name} ·{' '}
                            {session.device.receipt_prefix} ·{' '}
                            {status.connected
                                ? t('sync.online')
                                : t('sync.offline')}
                            {status.queue > 0
                                ? ` · ${t('sync.queue', { count: status.queue })}`
                                : ''}
                        </Text>
                        {cashier !== null && (
                            <Row>
                                <Choice
                                    label={t('tabs.sell')}
                                    selected={tab === 'sell'}
                                    onPress={() => setTab('sell')}
                                />
                                <Choice
                                    label={t('tabs.sales')}
                                    selected={tab === 'sales'}
                                    onPress={() => setTab('sales')}
                                />
                                <Choice
                                    label={t('tabs.rates')}
                                    selected={tab === 'rates'}
                                    onPress={() => setTab('rates')}
                                />
                                <Choice
                                    label={t('common.lock')}
                                    selected={false}
                                    onPress={() => setCashier(null)}
                                />
                            </Row>
                        )}
                    </View>
                )}
                <View style={styles.body}>{screen}</View>
            </SafeAreaView>
        </SafeAreaProvider>
    );
}

const styles = StyleSheet.create({
    app: { flex: 1, backgroundColor: '#ffffff' },
    header: {
        padding: 12,
        gap: 8,
        borderBottomWidth: 1,
        borderBottomColor: '#e5e7eb',
    },
    headerText: { fontSize: 13, color: '#374151' },
    body: { flex: 1 },
    message: { padding: 20, fontSize: 16 },
});

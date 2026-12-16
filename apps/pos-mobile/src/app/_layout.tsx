import {
    PublicSans_400Regular,
    PublicSans_500Medium,
    PublicSans_600SemiBold,
    PublicSans_700Bold,
    useFonts,
} from '@expo-google-fonts/public-sans';
import type { PowerSyncDatabase } from '@powersync/react-native';
import { Stack } from 'expo-router';
import { StatusBar } from 'expo-status-bar';
import * as SystemUI from 'expo-system-ui';
import { useEffect, useState } from 'react';
import { colors, type Scheme } from '@pos/tokens';
import { StyleSheet, useColorScheme, View } from 'react-native';
import { SafeAreaProvider } from 'react-native-safe-area-context';
import { AppProvider, useApp } from '../app-state';
import { getSetting, openDatabase } from '../db/database';
import { t } from '../i18n';
import { wipeTill } from '../leave/device';
import type { Standing } from '../leave/leave';
import { loadMark, loadSession, type Session } from '../session';
import { CartProvider } from '../cart/CartProvider';
import { BrandImage } from '../components/ZimOrbitLogo';
import { ExchangeProvider } from '../exchange/ExchangeProvider';
import { LeftScreen } from '../screens/LeftScreen';
import { StockProvider } from '../stock/StockProvider';
import { SyncProvider } from '../sync/SyncProvider';
import { TillProvider } from '../till/TillProvider';
import { ThemeProvider, useTheme, type Appearance } from '../theme';
import { Text } from '../ui';

/**
 * The till app (ADR 0025): opens the encrypted database and the saved
 * session, loads Public Sans, then hands over to Expo Router.
 */
type Boot = {
    db: PowerSyncDatabase;
    session: Session | null;
    appearance: Appearance;
    standing: Standing;
    /** Goes up when the till is cleared, so nothing of the old business stays in memory. */
    life: number;
};

export default function RootLayout() {
    const [fontsLoaded] = useFonts({
        PublicSans_400Regular,
        PublicSans_500Medium,
        PublicSans_600SemiBold,
        PublicSans_700Bold,
    });
    const [boot, setBoot] = useState<Boot | null>(null);
    const systemScheme: Scheme = useColorScheme() === 'dark' ? 'dark' : 'light';
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        Promise.all([openDatabase(), loadSession(), loadMark()])
            .then(async ([db, stored, mark]) => {
                // DEV-02: a clear the phone did not finish, finished now.
                if (mark === 'clearing') {
                    await wipeTill(db);
                }

                const session = mark === 'clearing' ? null : stored;
                const saved = await getSetting(db, 'appearance');
                const appearance: Appearance =
                    saved === 'light' || saved === 'dark' ? saved : 'system';

                setBoot({
                    db,
                    session,
                    appearance,
                    standing:
                        session !== null &&
                        (mark === 'leaving' || mark === 'retired')
                            ? mark
                            : 'active',
                    life: 0,
                });
            })
            .catch((e: unknown) =>
                setError(e instanceof Error ? e.message : String(e)),
            );
    }, []);

    if (error !== null) {
        return (
            <View style={styles.boot}>
                <Text>{t('common.error', { message: error })}</Text>
            </View>
        );
    }

    if (boot === null || !fontsLoaded) {
        // ADR 0025 slice 6: the same centred logo as the native splash,
        // while the encrypted database opens, so there is no blank frame.
        return (
            <View
                style={[
                    styles.boot,
                    { backgroundColor: colors[systemScheme].background },
                ]}
            >
                <BrandImage variant="launch" scheme={systemScheme} />
            </View>
        );
    }

    return (
        <SafeAreaProvider>
            <AppProvider
                key={boot.life}
                db={boot.db}
                initialSession={boot.session}
                initialAppearance={boot.appearance}
                initialStanding={boot.standing}
                onCleared={() =>
                    setBoot({
                        db: boot.db,
                        session: null,
                        appearance: 'system',
                        standing: 'active',
                        life: boot.life + 1,
                    })
                }
            >
                <Themed />
            </AppProvider>
        </SafeAreaProvider>
    );
}

function Themed() {
    const { appearance, touch } = useApp();

    return (
        <ThemeProvider appearance={appearance}>
            <Shell onTouch={touch} />
        </ThemeProvider>
    );
}

function Shell({ onTouch }: { onTouch: () => void }) {
    const { c, scheme } = useTheme();

    useEffect(() => {
        void SystemUI.setBackgroundColorAsync(c.background);
    }, [c.background]);

    return (
        // Every touch anywhere restarts the idle lock timer (ADR 0025 section 2).
        <View
            style={[styles.app, { backgroundColor: c.background }]}
            onStartShouldSetResponderCapture={() => {
                onTouch();

                return false;
            }}
        >
            <StatusBar style={scheme === 'dark' ? 'light' : 'dark'} />
            <SyncProvider>
                <TillProvider>
                    <StockProvider>
                        <CartProvider>
                            <ExchangeProvider>
                                <Stack
                                    screenOptions={{
                                        headerShown: false,
                                        contentStyle: {
                                            backgroundColor: c.background,
                                        },
                                        animation: 'fade',
                                    }}
                                />
                                <LeftScreen />
                            </ExchangeProvider>
                        </CartProvider>
                    </StockProvider>
                </TillProvider>
            </SyncProvider>
        </View>
    );
}

const styles = StyleSheet.create({
    app: { flex: 1 },
    boot: {
        flex: 1,
        alignItems: 'center',
        justifyContent: 'center',
        padding: 24,
    },
});

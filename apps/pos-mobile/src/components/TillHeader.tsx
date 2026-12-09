import { StyleSheet, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { useApp } from '../app-state';
import { t } from '../i18n';
import { spacing, useTheme } from '../theme';
import { useTill } from '../till/TillProvider';
import { Avatar, IconButton, Text } from '../ui';
import { SyncPill } from './SyncPill';

/**
 * ADR 0025 section 4: shop and till name, the sync pill, and the cashier's
 * initials (tap to lock or switch cashier).
 */
export function TillHeader() {
    const { c, shadow } = useTheme();
    const { cashier, lock, session } = useApp();
    const { shopName } = useTill();
    const insets = useSafeAreaInsets();

    return (
        <View
            style={[
                styles.header,
                {
                    paddingTop: insets.top + spacing.sm,
                    backgroundColor: c.card,
                    boxShadow: shadow.navbar,
                },
            ]}
        >
            <View style={styles.names}>
                <Text variant="label" numberOfLines={1}>
                    {`${shopName} · ${session?.device.name ?? ''}`}
                </Text>
            </View>
            <SyncPill compact />
            {cashier !== null && (
                <IconButton label={t('header.lockHint')} onPress={lock}>
                    <Avatar
                        id={cashier.membershipId}
                        name={cashier.name}
                        size={36}
                    />
                </IconButton>
            )}
        </View>
    );
}

const styles = StyleSheet.create({
    header: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: spacing.sm,
        paddingHorizontal: spacing.lg,
        paddingBottom: spacing.sm,
        zIndex: 1,
    },
    names: { flex: 1, minWidth: 0 },
});

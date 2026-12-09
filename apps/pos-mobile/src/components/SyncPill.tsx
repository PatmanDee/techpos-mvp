import { router } from 'expo-router';
import { Pressable, StyleSheet, View } from 'react-native';
import { useSync } from '../sync/SyncProvider';
import type { SyncTone } from '../sync/status';
import { radius, spacing, useTheme } from '../theme';
import { Text } from '../ui';

/** ADR 0025 section 5: green, grey, blue or amber; never red. */
export function SyncPill({ compact = false }: { compact?: boolean }) {
    const { c } = useTheme();
    const { tone, label } = useSync();
    const dot: Record<SyncTone, string> = {
        online: c.success,
        offline: c.mutedForeground,
        uploading: c.info,
        attention: c.warning,
    };

    return (
        <Pressable
            accessibilityRole="button"
            accessibilityLabel={label}
            onPress={() => router.push('/more')}
            style={[styles.pill, { backgroundColor: c.muted }]}
            hitSlop={8}
        >
            <View style={[styles.dot, { backgroundColor: dot[tone] }]} />
            {!compact || tone !== 'online' ? (
                <Text variant="small" color={c.foreground} numberOfLines={1}>
                    {label}
                </Text>
            ) : null}
        </Pressable>
    );
}

const styles = StyleSheet.create({
    pill: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: spacing.xs + 2,
        borderRadius: radius.pill,
        paddingHorizontal: spacing.md,
        minHeight: 32,
        flexShrink: 1,
    },
    dot: { width: 8, height: 8, borderRadius: 4 },
});

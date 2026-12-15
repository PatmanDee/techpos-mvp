import { router } from 'expo-router';
import { Clock } from 'lucide-react-native';
import { StyleSheet, View } from 'react-native';
import { t } from '../i18n';
import { isStale } from '../shifts/shift';
import { useShift } from '../shifts/useShift';
import { radius, spacing, useTheme } from '../theme';
import { when } from '../when';
import { Button, Text } from '../ui';

/**
 * ADR 0034, behind TillShifts: Sell says when no shift is open, or when
 * the open one has run for more than a day. It never stops a sale (ADR
 * 0006): a sale with no shift goes up and the server flags it no_shift.
 */
export function ShiftBanner() {
    const { on, shift } = useShift();
    const { tint } = useTheme();

    if (!on || (shift !== null && !isStale(shift.openedAt, new Date()))) {
        return null;
    }

    return (
        <View
            style={[
                styles.banner,
                { backgroundColor: tint.warning.background },
            ]}
            accessibilityRole="summary"
        >
            <Clock color={tint.warning.foreground} size={20} />
            <Text
                variant="label"
                color={tint.warning.foreground}
                style={styles.flex}
            >
                {shift === null
                    ? t('shift.banner')
                    : t('shift.stale', { time: when(shift.openedAt) })}
            </Text>
            <Button
                kind="text"
                label={t(shift === null ? 'shift.banner.open' : 'shift.title')}
                onPress={() => router.push('/shift')}
            />
        </View>
    );
}

const styles = StyleSheet.create({
    banner: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: spacing.sm,
        marginHorizontal: spacing.md,
        marginTop: spacing.sm,
        paddingHorizontal: spacing.md,
        paddingVertical: spacing.xs,
        borderRadius: radius.md,
    },
    flex: { flex: 1 },
});

import { Delete } from 'lucide-react-native';
import { useEffect, useRef } from 'react';
import { Animated, Pressable, StyleSheet, View } from 'react-native';
import { t } from '../i18n';
import { fonts, sizes, spacing, useTheme } from '../theme';
import { Text } from '../ui';

/**
 * ADR 0025 section 6: four dots and a large keypad. A wrong PIN shakes the
 * dots (the only animation besides short fades).
 */
const KEYS = [
    '1',
    '2',
    '3',
    '4',
    '5',
    '6',
    '7',
    '8',
    '9',
    '',
    '0',
    'delete',
] as const;

export function PinPad({
    length,
    onDigit,
    onDelete,
    shake,
    disabled,
}: {
    length: number;
    onDigit: (digit: string) => void;
    onDelete: () => void;
    /** Changes on every wrong PIN. */
    shake: number;
    disabled: boolean;
}) {
    const { c } = useTheme();
    const offset = useRef(new Animated.Value(0)).current;

    useEffect(() => {
        if (shake === 0) {
            return;
        }

        Animated.sequence(
            [10, -10, 8, -8, 0].map((toValue) =>
                Animated.timing(offset, {
                    toValue,
                    duration: 50,
                    useNativeDriver: true,
                }),
            ),
        ).start();
    }, [shake, offset]);

    return (
        <View style={styles.pad}>
            <Animated.View
                style={[styles.dots, { transform: [{ translateX: offset }] }]}
            >
                {[0, 1, 2, 3].map((i) => (
                    <View
                        key={i}
                        style={[
                            styles.dot,
                            { borderColor: c.primary },
                            i < length && { backgroundColor: c.primary },
                        ]}
                    />
                ))}
            </Animated.View>
            <View style={styles.keys}>
                {KEYS.map((key) =>
                    key === '' ? (
                        <View key="blank" style={styles.key} />
                    ) : (
                        <Pressable
                            key={key}
                            accessibilityRole="button"
                            accessibilityLabel={
                                key === 'delete' ? t('unlock.delete') : key
                            }
                            disabled={disabled}
                            onPress={() =>
                                key === 'delete' ? onDelete() : onDigit(key)
                            }
                            style={({ pressed }) => [
                                styles.key,
                                {
                                    backgroundColor: pressed
                                        ? c.accent
                                        : c.card,
                                    borderColor: c.border,
                                },
                            ]}
                        >
                            {key === 'delete' ? (
                                <Delete color={c.foreground} size={26} />
                            ) : (
                                <Text style={styles.digit}>{key}</Text>
                            )}
                        </Pressable>
                    ),
                )}
            </View>
        </View>
    );
}

const styles = StyleSheet.create({
    pad: { alignItems: 'center', gap: spacing.xl },
    dots: { flexDirection: 'row', gap: spacing.lg },
    dot: { width: 16, height: 16, borderRadius: 8, borderWidth: 2 },
    keys: {
        flexDirection: 'row',
        flexWrap: 'wrap',
        width: 3 * 84 + 2 * spacing.md,
        gap: spacing.md,
    },
    key: {
        width: 84,
        height: 64,
        minHeight: sizes.touch,
        borderRadius: 32,
        alignItems: 'center',
        justifyContent: 'center',
        borderWidth: StyleSheet.hairlineWidth,
    },
    digit: { fontFamily: fonts.semibold, fontSize: 26 },
});

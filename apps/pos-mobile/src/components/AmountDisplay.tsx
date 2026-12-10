import { StyleSheet, View } from 'react-native';
import { amountText } from '../keypad';
import { fontSizes, fonts, spacing, useTheme } from '../theme';
import { Text } from '../ui';

/**
 * What the keypad has typed (ADR 0025 slice 5): right-aligned and large,
 * the currency code muted before it ("USD 12.30"), a caret where the next
 * digit goes and a soft primary underline. Read out as one phrase. Never
 * the system keyboard.
 */
export function AmountDisplay({
    text,
    unit,
    unitAfter = false,
    label,
}: {
    text: string;
    /** "USD", or "%" for a percentage. */
    unit: string;
    /** "12 %" rather than "USD 12". */
    unitAfter?: boolean;
    /** A muted line above, such as "Amount in ZWG". */
    label?: string;
}) {
    const { c } = useTheme();
    const value = amountText(text);
    const spoken = unitAfter ? `${value} ${unit}` : `${unit} ${value}`;

    return (
        <View
            accessible
            accessibilityRole="text"
            accessibilityLabel={
                label === undefined ? spoken : `${label}, ${spoken}`
            }
            accessibilityLiveRegion="polite"
            style={[styles.display, { borderBottomColor: `${c.primary}66` }]}
        >
            {label !== undefined && (
                <Text variant="muted" style={styles.label}>
                    {label}
                </Text>
            )}
            <View style={styles.row}>
                {!unitAfter && (
                    <Text variant="muted" style={styles.unit}>
                        {unit}
                    </Text>
                )}
                <Text
                    numberOfLines={1}
                    style={[
                        styles.value,
                        {
                            color:
                                text === '' ? c.mutedForeground : c.foreground,
                        },
                    ]}
                >
                    {value}
                </Text>
                <View style={[styles.caret, { backgroundColor: c.primary }]} />
                {unitAfter && (
                    <Text variant="muted" style={styles.unit}>
                        {unit}
                    </Text>
                )}
            </View>
        </View>
    );
}

const styles = StyleSheet.create({
    display: {
        borderBottomWidth: 2,
        paddingBottom: spacing.xs,
        gap: spacing.xxs,
    },
    label: { textAlign: 'right' },
    row: {
        flexDirection: 'row',
        alignItems: 'baseline',
        justifyContent: 'flex-end',
        gap: spacing.sm,
    },
    unit: { fontFamily: fonts.medium, fontSize: fontSizes.lg },
    value: {
        flexShrink: 1,
        fontFamily: fonts.semibold,
        fontSize: fontSizes.display,
        lineHeight: 44,
        fontVariant: ['tabular-nums'],
    },
    caret: {
        width: 2,
        height: 30,
        borderRadius: 1,
        alignSelf: 'center',
        marginLeft: -spacing.xs,
    },
});

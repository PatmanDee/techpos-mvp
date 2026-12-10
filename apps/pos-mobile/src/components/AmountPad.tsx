import { Delete } from 'lucide-react-native';
import { Pressable, StyleSheet, View } from 'react-native';
import { t } from '../i18n';
import { fonts, radius, sizes, spacing, useTheme } from '../theme';
import { Text } from '../ui';

/**
 * The Pay keypad (ADR 0025 section 6): digits, a point and delete, in a
 * 3 x 4 grid that fills its width. Keys are 52 dp tall, above the 48 dp
 * touch minimum. What a key does to the text is typeKey in amount.ts.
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
    '.',
    '0',
    'delete',
] as const;

export function AmountPad({ onKey }: { onKey: (key: string) => void }) {
    const { c } = useTheme();

    return (
        <View style={styles.keys}>
            {KEYS.map((key) => (
                <Pressable
                    key={key}
                    accessibilityRole="button"
                    accessibilityLabel={
                        key === 'delete' ? t('unlock.delete') : key
                    }
                    onPress={() => onKey(key)}
                    style={({ pressed }) => [
                        styles.key,
                        {
                            backgroundColor: pressed ? c.accent : c.card,
                            borderColor: c.border,
                        },
                    ]}
                >
                    {key === 'delete' ? (
                        <Delete color={c.foreground} size={22} />
                    ) : (
                        <Text style={styles.digit}>{key}</Text>
                    )}
                </Pressable>
            ))}
        </View>
    );
}

const styles = StyleSheet.create({
    keys: {
        flexDirection: 'row',
        flexWrap: 'wrap',
        gap: spacing.sm,
    },
    key: {
        // Three keys and two gaps per row.
        flexBasis: '30%',
        flexGrow: 1,
        height: sizes.button,
        borderRadius: radius.md,
        alignItems: 'center',
        justifyContent: 'center',
        borderWidth: StyleSheet.hairlineWidth,
    },
    digit: { fontFamily: fonts.semibold, fontSize: 22 },
});

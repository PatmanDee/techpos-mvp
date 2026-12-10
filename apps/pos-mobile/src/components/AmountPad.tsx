import { StyleSheet, View } from 'react-native';
import { padKeys, type PadKey } from '../keypad';
import { spacing } from '../theme';
import { KeypadKey } from './KeypadKey';

/**
 * The amount keypad on Pay, "+ Amount", the cart discount and the line
 * sheet (ADR 0025 slice 5): a 3 × 4 grid of 56 dp keys, evenly spaced,
 * that fills its width, from a 360 dp phone to the Pay side pane. The
 * bottom row is the point (or 00 when the field takes no decimals), 0 and
 * delete. What a key does to the text stays in typeKey, typeQuantity and
 * typePercent; "00" arrives as two "0" presses (pressKey in keypad.ts).
 */
export function AmountPad({
    onKey,
    decimal = true,
}: {
    onKey: (key: PadKey) => void;
    /** False shows 00 in place of the point. */
    decimal?: boolean;
}) {
    const keys = padKeys(decimal);

    return (
        <View style={styles.keys}>
            {[0, 1, 2, 3].map((row) => (
                <View key={row} style={styles.row}>
                    {keys.slice(row * 3, row * 3 + 3).map((key) => (
                        <KeypadKey
                            key={key}
                            keyName={key}
                            onPress={onKey}
                            height={KEY_HEIGHT}
                            fontSize={24}
                        />
                    ))}
                </View>
            ))}
        </View>
    );
}

/** ADR 0025 slice 5: at least 56 dp, above the 48 dp touch minimum. */
export const KEY_HEIGHT = 56;

const styles = StyleSheet.create({
    keys: { gap: spacing.sm },
    row: { flexDirection: 'row', gap: spacing.sm },
});

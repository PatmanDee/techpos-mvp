import { useEffect, useRef } from 'react';
import { Animated, StyleSheet, View } from 'react-native';
import type { PadKey } from '../keypad';
import { spacing, useTheme } from '../theme';
import { KeypadKey } from './KeypadKey';

/**
 * ADR 0025 section 6 and slice 5: four dots and a large round keypad in
 * the Sneat look, the same keys as the amount pad. A wrong PIN shakes the
 * dots (the only animation besides short fades). The bottom row is a
 * blank, 0 and delete.
 */
const ROWS: readonly (readonly (PadKey | null)[])[] = [
    ['1', '2', '3'],
    ['4', '5', '6'],
    ['7', '8', '9'],
    [null, '0', 'delete'],
];

/** 3 keys of 76 dp and two 16 dp gaps: 260 dp, inside a 360 dp phone. */
const KEY = 76;
const KEY_HEIGHT = 64;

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

    const press = (key: PadKey): void => {
        if (key === 'delete') {
            onDelete();
        } else {
            onDigit(key);
        }
    };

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
                {ROWS.map((row, r) => (
                    <View key={r} style={styles.row}>
                        {row.map((key, i) =>
                            key === null ? (
                                <View key={`blank${i}`} style={styles.blank} />
                            ) : (
                                <View key={key} style={styles.cell}>
                                    <KeypadKey
                                        keyName={key}
                                        onPress={press}
                                        disabled={disabled}
                                        shape="round"
                                        height={KEY_HEIGHT}
                                        fontSize={28}
                                    />
                                </View>
                            ),
                        )}
                    </View>
                ))}
            </View>
        </View>
    );
}

const styles = StyleSheet.create({
    pad: { alignItems: 'center', gap: spacing.xl },
    dots: { flexDirection: 'row', gap: spacing.lg },
    dot: { width: 16, height: 16, borderRadius: 8, borderWidth: 2 },
    keys: { gap: spacing.md },
    row: { flexDirection: 'row', gap: spacing.lg },
    cell: { width: KEY, flexDirection: 'row' },
    blank: { width: KEY, height: KEY_HEIGHT },
});

import { Delete } from 'lucide-react-native';
import { memo } from 'react';
import { Pressable, StyleSheet, type ViewStyle } from 'react-native';
import { tapFeedback } from '../haptics';
import { t } from '../i18n';
import type { PadKey } from '../keypad';
import { fonts, radius, useTheme } from '../theme';
import { Text } from '../ui';

/**
 * One key of the amount and PIN pads (ADR 0025 slice 5), in the Sneat look:
 * a white card key with a hairline border that turns the soft primary tint
 * with primary text while pressed, and a short haptic tap. At least 56 dp
 * tall; digits scale with the system font up to 1.3×.
 */
export const KeypadKey = memo(function KeypadKey({
    keyName,
    onPress,
    disabled = false,
    shape = 'rounded',
    height,
    fontSize,
}: {
    keyName: PadKey;
    onPress: (key: PadKey) => void;
    disabled?: boolean;
    /** Rounded rectangles on the amount pad, circles on the PIN pad. */
    shape?: 'rounded' | 'round';
    height: number;
    fontSize: number;
}) {
    const { c, tint, shadow } = useTheme();
    const frame: ViewStyle = {
        height,
        borderRadius: shape === 'round' ? height / 2 : radius.lg,
    };

    return (
        <Pressable
            accessibilityRole="button"
            accessibilityLabel={
                keyName === 'delete'
                    ? t('unlock.delete')
                    : keyName === '.'
                      ? t('keypad.point')
                      : keyName
            }
            accessibilityState={{ disabled }}
            disabled={disabled}
            onPress={() => {
                tapFeedback();
                onPress(keyName);
            }}
            style={({ pressed }) => [
                styles.key,
                frame,
                {
                    backgroundColor: pressed ? tint.primary.background : c.card,
                    borderColor: pressed ? c.primary : c.border,
                    boxShadow: pressed ? undefined : shadow.navbar,
                    opacity: disabled ? 0.5 : 1,
                },
            ]}
        >
            {({ pressed }) =>
                keyName === 'delete' ? (
                    <Delete
                        color={pressed ? c.primary : c.mutedForeground}
                        size={Math.round(fontSize * 1.05)}
                        strokeWidth={1.75}
                    />
                ) : (
                    <Text
                        color={pressed ? c.primary : c.foreground}
                        style={[
                            styles.digit,
                            {
                                fontSize,
                                lineHeight: Math.round(fontSize * 1.25),
                            },
                        ]}
                    >
                        {keyName}
                    </Text>
                )
            }
        </Pressable>
    );
});

const styles = StyleSheet.create({
    key: {
        flex: 1,
        alignItems: 'center',
        justifyContent: 'center',
        borderWidth: StyleSheet.hairlineWidth,
    },
    digit: { fontFamily: fonts.medium },
});

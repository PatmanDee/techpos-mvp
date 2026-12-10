import { initials, tintFor } from '@pos/tokens';
import type { ReactNode } from 'react';
import {
    Pressable,
    StyleSheet,
    Text as NativeText,
    TextInput,
    View,
    type StyleProp,
    type TextInputProps,
    type TextStyle,
    type ViewStyle,
} from 'react-native';
import { fonts, fontSizes, radius, sizes, spacing, useTheme } from './theme';

/**
 * The till's building blocks in the Sneat look (ADR 0025 section 3): white
 * cards on the soft grey page, one filled button per screen, touch targets
 * of at least 48 dp.
 */

type TextVariant =
    | 'display'
    | 'title'
    | 'heading'
    | 'body'
    | 'label'
    | 'muted'
    | 'small';

const TEXT: Record<
    TextVariant,
    { size: number; font: string; muted?: boolean }
> = {
    display: { size: fontSizes.display, font: fonts.bold },
    title: { size: fontSizes.xl, font: fonts.semibold },
    heading: { size: fontSizes.lg, font: fonts.semibold },
    body: { size: fontSizes.md, font: fonts.regular },
    label: { size: fontSizes.md, font: fonts.medium },
    muted: { size: fontSizes.sm, font: fonts.regular, muted: true },
    small: { size: fontSizes.xs, font: fonts.medium, muted: true },
};

export function Text({
    variant = 'body',
    color,
    style,
    numberOfLines,
    children,
}: {
    variant?: TextVariant;
    color?: string;
    style?: StyleProp<TextStyle>;
    numberOfLines?: number;
    children: ReactNode;
}) {
    const { c } = useTheme();
    const v = TEXT[variant];

    return (
        <NativeText
            numberOfLines={numberOfLines}
            maxFontSizeMultiplier={1.3}
            style={[
                {
                    fontFamily: v.font,
                    fontSize: v.size,
                    color:
                        color ??
                        (v.muted === true ? c.mutedForeground : c.foreground),
                },
                style,
            ]}
        >
            {children}
        </NativeText>
    );
}

export function Title({ children }: { children: ReactNode }) {
    return <Text variant="title">{children}</Text>;
}

export function Body({ children }: { children: ReactNode }) {
    return <Text>{children}</Text>;
}

export function ErrorText({ message }: { message: string | null }) {
    const { c } = useTheme();

    return message === null ? null : (
        <Text color={c.destructiveForeground}>{message}</Text>
    );
}

export function Card({
    children,
    style,
}: {
    children: ReactNode;
    style?: StyleProp<ViewStyle>;
}) {
    const { c, shadow } = useTheme();

    return (
        <View
            style={[
                styles.card,
                {
                    backgroundColor: c.card,
                    borderColor: c.border,
                    boxShadow: shadow.card,
                },
                style,
            ]}
        >
            {children}
        </View>
    );
}

export function Field({ label, ...input }: TextInputProps & { label: string }) {
    const { c } = useTheme();

    return (
        <View style={styles.field}>
            <Text variant="label">{label}</Text>
            <TextInput
                style={[
                    styles.input,
                    {
                        borderColor: c.input,
                        color: c.foreground,
                        backgroundColor: c.card,
                    },
                ]}
                placeholderTextColor={c.mutedForeground}
                maxFontSizeMultiplier={1.3}
                {...input}
            />
        </View>
    );
}

export function Button({
    label,
    onPress,
    disabled = false,
    secondary = false,
    kind,
    icon,
    style,
}: {
    label: string;
    onPress: () => void;
    disabled?: boolean;
    /** Kept for the register screen: an outlined button. */
    secondary?: boolean;
    kind?: 'primary' | 'outline' | 'text';
    icon?: ReactNode;
    style?: StyleProp<ViewStyle>;
}) {
    const { c, shadow } = useTheme();
    const look = kind ?? (secondary ? 'outline' : 'primary');
    const filled = look === 'primary';

    return (
        <Pressable
            accessibilityRole="button"
            accessibilityState={{ disabled }}
            onPress={onPress}
            disabled={disabled}
            style={({ pressed }) => [
                styles.button,
                filled && {
                    backgroundColor: pressed ? c.primaryHover : c.primary,
                    boxShadow: shadow.primary,
                },
                look === 'outline' && {
                    borderWidth: 1,
                    borderColor: c.primary,
                },
                disabled && styles.disabled,
                style,
            ]}
        >
            {icon}
            <Text
                variant="label"
                color={filled ? c.primaryForeground : c.primary}
            >
                {label}
            </Text>
        </Pressable>
    );
}

export function Chip({
    label,
    selected,
    onPress,
    icon,
    disabled = false,
}: {
    label: string;
    selected: boolean;
    onPress: () => void;
    /** Drawn before the label, in the chip's text colour. */
    icon?: (color: string) => ReactNode;
    disabled?: boolean;
}) {
    const { c, tint } = useTheme();

    return (
        <Pressable
            accessibilityRole="button"
            accessibilityState={{ selected, disabled }}
            onPress={onPress}
            disabled={disabled}
            style={[
                styles.chip,
                disabled && styles.disabled,
                selected
                    ? {
                          backgroundColor: tint.primary.background,
                          borderColor: c.primary,
                      }
                    : { backgroundColor: c.card, borderColor: c.border },
            ]}
        >
            {icon?.(selected ? c.primary : c.foreground)}
            <Text variant="label" color={selected ? c.primary : c.foreground}>
                {label}
            </Text>
        </Pressable>
    );
}

/** Kept for the register screen. */
export const Choice = Chip;

export function IconButton({
    label,
    onPress,
    children,
    disabled = false,
}: {
    label: string;
    onPress: () => void;
    children: ReactNode;
    disabled?: boolean;
}) {
    const { c } = useTheme();

    return (
        <Pressable
            accessibilityRole="button"
            accessibilityLabel={label}
            onPress={onPress}
            disabled={disabled}
            hitSlop={4}
            style={({ pressed }) => [
                styles.iconButton,
                pressed && { backgroundColor: c.accent },
                disabled && styles.disabled,
            ]}
        >
            {children}
        </Pressable>
    );
}

/** Initials on one of the five tints, the same for an id everywhere. */
export function Avatar({
    id,
    name,
    size = 40,
}: {
    id: string;
    name: string;
    size?: number;
}) {
    const { tint } = useTheme();
    const colour = tint[tintFor(id)];

    return (
        <View
            style={{
                width: size,
                height: size,
                borderRadius: size / 2,
                backgroundColor: colour.background,
                alignItems: 'center',
                justifyContent: 'center',
            }}
        >
            <NativeText
                maxFontSizeMultiplier={1.3}
                style={{
                    fontFamily: fonts.semibold,
                    fontSize: size * 0.38,
                    color: colour.foreground,
                }}
            >
                {initials(name)}
            </NativeText>
        </View>
    );
}

export function Row({ children }: { children: ReactNode }) {
    return <View style={styles.row}>{children}</View>;
}

export const styles = StyleSheet.create({
    screen: { flexGrow: 1, padding: spacing.lg, gap: spacing.md },
    card: {
        borderRadius: radius.lg,
        borderWidth: StyleSheet.hairlineWidth,
        padding: spacing.lg,
        gap: spacing.sm,
    },
    field: { gap: spacing.xs },
    input: {
        borderWidth: 1,
        borderRadius: radius.md,
        paddingHorizontal: spacing.md,
        minHeight: sizes.touch,
        fontSize: fontSizes.lg,
        fontFamily: fonts.regular,
    },
    button: {
        minHeight: sizes.button,
        borderRadius: radius.md,
        paddingHorizontal: spacing.lg,
        alignItems: 'center',
        justifyContent: 'center',
        flexDirection: 'row',
        gap: spacing.sm,
    },
    disabled: { opacity: 0.5 },
    chip: {
        minHeight: 40,
        borderRadius: radius.pill,
        borderWidth: 1,
        paddingHorizontal: spacing.lg,
        alignItems: 'center',
        justifyContent: 'center',
        flexDirection: 'row',
        gap: spacing.xs,
    },
    iconButton: {
        width: sizes.touch,
        height: sizes.touch,
        borderRadius: sizes.touch / 2,
        alignItems: 'center',
        justifyContent: 'center',
    },
    row: {
        flexDirection: 'row',
        flexWrap: 'wrap',
        gap: spacing.sm,
        alignItems: 'center',
    },
});

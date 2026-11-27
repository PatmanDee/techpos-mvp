import type { ReactNode } from 'react';
import {
    Pressable,
    StyleSheet,
    Text,
    TextInput,
    View,
    type TextInputProps,
} from 'react-native';

/**
 * The few building blocks the spike screens need. Large touch targets:
 * the till is used standing up, often one-handed.
 */

export function Title({ children }: { children: ReactNode }) {
    return <Text style={styles.title}>{children}</Text>;
}

export function Body({ children }: { children: ReactNode }) {
    return <Text style={styles.body}>{children}</Text>;
}

export function ErrorText({ message }: { message: string | null }) {
    return message === null ? null : (
        <Text style={styles.error}>{message}</Text>
    );
}

export function Field({ label, ...input }: TextInputProps & { label: string }) {
    return (
        <View style={styles.field}>
            <Text style={styles.label}>{label}</Text>
            <TextInput
                style={styles.input}
                placeholderTextColor="#9ca3af"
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
}: {
    label: string;
    onPress: () => void;
    disabled?: boolean;
    secondary?: boolean;
}) {
    return (
        <Pressable
            accessibilityRole="button"
            onPress={onPress}
            disabled={disabled}
            style={({ pressed }) => [
                styles.button,
                secondary && styles.secondary,
                (pressed || disabled) && styles.dimmed,
            ]}
        >
            <Text
                style={[styles.buttonText, secondary && styles.secondaryText]}
            >
                {label}
            </Text>
        </Pressable>
    );
}

export function Choice({
    label,
    selected,
    onPress,
}: {
    label: string;
    selected: boolean;
    onPress: () => void;
}) {
    return (
        <Pressable
            accessibilityRole="radio"
            accessibilityState={{ selected }}
            onPress={onPress}
            style={[styles.choice, selected && styles.choiceSelected]}
        >
            <Text
                style={[
                    styles.choiceText,
                    selected && styles.choiceTextSelected,
                ]}
            >
                {label}
            </Text>
        </Pressable>
    );
}

export function Row({ children }: { children: ReactNode }) {
    return <View style={styles.row}>{children}</View>;
}

export const styles = StyleSheet.create({
    screen: { flexGrow: 1, padding: 20, gap: 14, backgroundColor: '#ffffff' },
    title: { fontSize: 24, fontWeight: '600', color: '#111827' },
    body: { fontSize: 16, color: '#374151' },
    error: { fontSize: 16, color: '#b91c1c' },
    field: { gap: 6 },
    label: { fontSize: 14, fontWeight: '500', color: '#374151' },
    input: {
        borderWidth: 1,
        borderColor: '#d1d5db',
        borderRadius: 10,
        paddingHorizontal: 14,
        paddingVertical: 12,
        fontSize: 18,
        color: '#111827',
    },
    button: {
        backgroundColor: '#1d4ed8',
        borderRadius: 10,
        paddingVertical: 16,
        alignItems: 'center',
    },
    buttonText: { color: '#ffffff', fontSize: 18, fontWeight: '600' },
    secondary: { backgroundColor: '#e5e7eb' },
    secondaryText: { color: '#111827' },
    dimmed: { opacity: 0.6 },
    choice: {
        borderWidth: 1,
        borderColor: '#d1d5db',
        borderRadius: 10,
        paddingVertical: 12,
        paddingHorizontal: 16,
    },
    choiceSelected: { borderColor: '#1d4ed8', backgroundColor: '#eff6ff' },
    choiceText: { fontSize: 16, color: '#374151' },
    choiceTextSelected: { color: '#1d4ed8', fontWeight: '600' },
    row: {
        flexDirection: 'row',
        flexWrap: 'wrap',
        gap: 8,
        alignItems: 'center',
    },
    amount: { fontSize: 28, fontWeight: '700', color: '#111827' },
    small: { fontSize: 13, color: '#6b7280' },
    card: {
        borderWidth: 1,
        borderColor: '#e5e7eb',
        borderRadius: 10,
        padding: 12,
        gap: 4,
    },
});

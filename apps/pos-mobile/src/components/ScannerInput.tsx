import { useEffect, useRef, useState } from 'react';
import { StyleSheet, TextInput, type TextInputInstance } from 'react-native';
import { cleanScan, splitScans } from '../scan/resolve';

/**
 * A scanner that sends no Enter has finished after this pause. Long enough
 * that a slow Bluetooth scanner's gaps never split a code in two.
 */
const IDLE_MS = 600;
/** A pause ends only a code at least as long as EAN-8; shorter ones need Enter. */
const MIN_IDLE_CODE = 8;

/**
 * POS-02 (ADR 0025 slice 7): keyboard-wedge, Bluetooth and USB scanners,
 * and a terminal's built-in scanner, type into this input. It cannot be
 * seen, never opens the soft keyboard, and holds focus while `active`:
 * the Sell screen is in view, no dialog is open and the search box is not
 * being used. A code ends with Enter or Tab, or a short pause.
 */
export function ScannerInput({
    active,
    onCode,
}: {
    active: boolean;
    onCode: (code: string) => void;
}) {
    const ref = useRef<TextInputInstance>(null);
    const [text, setText] = useState('');
    const latest = useRef(onCode);
    latest.current = onCode;
    // Read when a timer fires: the search box may have taken focus since.
    const isActive = useRef(active);
    isActive.current = active;

    useEffect(() => {
        if (!active) {
            ref.current?.blur();

            return;
        }

        // After a dialog closes, its window gives focus back a moment later.
        const timer = setTimeout(() => {
            if (isActive.current) {
                ref.current?.focus();
            }
        }, 80);

        return () => clearTimeout(timer);
    }, [active]);

    useEffect(() => {
        if (text === '') {
            return;
        }

        const timer = setTimeout(() => {
            const code = cleanScan(text);
            setText('');

            if (code !== null && code.length >= MIN_IDLE_CODE) {
                latest.current(code);
            }
        }, IDLE_MS);

        return () => clearTimeout(timer);
    }, [text]);

    return (
        <TextInput
            ref={ref}
            value={text}
            onChangeText={(next) => {
                const { codes, rest } = splitScans(next);
                setText(rest);
                codes.forEach((code) => latest.current(code));
            }}
            onSubmitEditing={() => {
                const code = cleanScan(text);
                setText('');

                if (code !== null) {
                    latest.current(code);
                }
            }}
            onBlur={() => {
                setTimeout(() => {
                    if (isActive.current) {
                        ref.current?.focus();
                    }
                }, 80);
            }}
            submitBehavior="submit"
            showSoftInputOnFocus={false}
            caretHidden
            contextMenuHidden
            autoCorrect={false}
            autoCapitalize="none"
            autoComplete="off"
            importantForAutofill="no"
            accessible={false}
            importantForAccessibility="no-hide-descendants"
            style={styles.hidden}
        />
    );
}

const styles = StyleSheet.create({
    hidden: {
        position: 'absolute',
        width: 1,
        height: 1,
        opacity: 0,
        left: -10,
        top: -10,
    },
});

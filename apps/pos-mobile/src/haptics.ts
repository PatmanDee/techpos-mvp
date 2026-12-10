import { Platform } from 'react-native';

/**
 * A short tap on each keypad key (ADR 0025 slice 5). Android's own
 * "virtual key" feedback, so the system's Touch feedback setting turns it
 * off. expo-haptics is loaded lazily and any failure is ignored: a build
 * made before slice 5 has no native module, and the keypad must still work.
 */
type Haptics = typeof import('expo-haptics');

let loading: Promise<Haptics | null> | null = null;

function haptics(): Promise<Haptics | null> {
    loading ??= import('expo-haptics').catch(() => null);

    return loading;
}

export function tapFeedback(): void {
    void haptics()
        .then((h) => {
            if (h === null) {
                return;
            }

            return Platform.OS === 'android'
                ? h.performAndroidHapticsAsync(h.AndroidHaptics.Virtual_Key)
                : h.selectionAsync();
        })
        .catch(() => undefined);
}

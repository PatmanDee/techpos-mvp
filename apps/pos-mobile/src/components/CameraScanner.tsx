import { requireOptionalNativeModule } from 'expo';
import { Flashlight, FlashlightOff, ScanBarcode, X } from 'lucide-react-native';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Linking, Modal, StyleSheet, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { tapFeedback } from '../haptics';
import { plural, t } from '../i18n';
import { repeatGuard } from '../scan/resolve';
import { radius, spacing, useTheme } from '../theme';
import { Button, Card, IconButton, Text } from '../ui';

type CameraModule = typeof import('expo-camera');

let loading: Promise<CameraModule | null> | null = null;

/**
 * expo-camera is a native module (ADR 0025 slice 7). Loaded only when the
 * cashier opens the scanner, and a build made before slice 7 has none: the
 * sheet then says so and the other ways to scan still work.
 */
function cameraModule(): Promise<CameraModule | null> {
    // Importing expo-camera without its native module logs an error
    // before the import fails, so ask for the module first.
    loading ??=
        requireOptionalNativeModule('ExpoCamera') === null
            ? Promise.resolve(null)
            : import('expo-camera').catch(() => null);

    return loading;
}

/** What the till did with a scanned code, shown under the camera. */
export type ScanFeedback =
    | { ok: true; text: string }
    | { ok: false; text: string }
    /** The till needs the cashier (a price, a choice): close the camera. */
    | { close: true };

/** The codes shops print: retail, inner and outer cases, and in-store labels. */
const BARCODE_TYPES = [
    'ean13',
    'ean8',
    'upc_a',
    'upc_e',
    'code128',
    'code39',
    'code93',
    'itf14',
    'codabar',
] as const;

type Permission = 'loading' | 'missing' | 'ask' | 'blocked' | 'granted';

/**
 * POS-02: the camera scanner. It stays open so a basket can be scanned in
 * one go: each new code adds its item with a short tap and a count. The
 * same code is taken again only after it has left the camera's view.
 * The till asks for the camera the first time, with one line saying why
 * (ADR 0025 section 2); no photo is taken or kept.
 */
export function CameraScanner({
    visible,
    onScan,
    onClose,
}: {
    visible: boolean;
    onScan: (code: string) => Promise<ScanFeedback>;
    onClose: () => void;
}) {
    const { c, tint } = useTheme();
    const insets = useSafeAreaInsets();
    const [camera, setCamera] = useState<CameraModule | null>(null);
    const [permission, setPermission] = useState<Permission>('loading');
    const [torch, setTorch] = useState(false);
    const [count, setCount] = useState(0);
    const [feedback, setFeedback] = useState<{
        ok: boolean;
        text: string;
    } | null>(null);
    const accept = useMemo(() => repeatGuard(1500), []);
    const busy = useRef(false);

    useEffect(() => {
        if (!visible) {
            setTorch(false);
            setCount(0);
            setFeedback(null);

            return;
        }

        let current = true;

        void cameraModule().then(async (mod) => {
            if (!current) {
                return;
            }

            if (mod === null) {
                setPermission('missing');

                return;
            }

            setCamera(mod);
            const status = await mod.Camera.getCameraPermissionsAsync().catch(
                () => null,
            );

            if (status === null) {
                setPermission('missing');
            } else if (current) {
                setPermission(
                    status.granted
                        ? 'granted'
                        : status.canAskAgain
                          ? 'ask'
                          : 'blocked',
                );
            }
        });

        return () => {
            current = false;
        };
    }, [visible]);

    const ask = async (): Promise<void> => {
        if (camera === null) {
            return;
        }

        const status = await camera.Camera.requestCameraPermissionsAsync();
        setPermission(
            status.granted ? 'granted' : status.canAskAgain ? 'ask' : 'blocked',
        );
    };

    const scanned = (code: string): void => {
        if (busy.current || !accept(code, Date.now())) {
            return;
        }

        busy.current = true;
        void onScan(code)
            .then((result) => {
                if ('close' in result) {
                    onClose();

                    return;
                }

                setFeedback(result);

                if (result.ok) {
                    tapFeedback();
                    setCount((n) => n + 1);
                }
            })
            .finally(() => {
                busy.current = false;
            });
    };

    const Camera = camera?.CameraView;

    return (
        <Modal
            visible={visible}
            animationType="fade"
            onRequestClose={onClose}
            statusBarTranslucent
        >
            <View style={[styles.screen, { backgroundColor: '#000' }]}>
                {permission === 'granted' && Camera !== undefined && (
                    <Camera
                        style={StyleSheet.absoluteFill}
                        facing="back"
                        active={visible}
                        enableTorch={torch}
                        barcodeScannerSettings={{
                            barcodeTypes: [...BARCODE_TYPES],
                        }}
                        onBarcodeScanned={(result) => scanned(result.data)}
                    />
                )}

                <View
                    style={[
                        styles.top,
                        { paddingTop: insets.top + spacing.sm },
                    ]}
                >
                    <IconButton label={t('common.close')} onPress={onClose}>
                        <X color="#fff" size={26} />
                    </IconButton>
                    <Text variant="heading" color="#fff" style={styles.flex}>
                        {t('camera.title')}
                    </Text>
                    {permission === 'granted' && (
                        <IconButton
                            label={
                                torch
                                    ? t('camera.lightOff')
                                    : t('camera.lightOn')
                            }
                            onPress={() => setTorch((on) => !on)}
                        >
                            {torch ? (
                                <FlashlightOff color="#fff" size={24} />
                            ) : (
                                <Flashlight color="#fff" size={24} />
                            )}
                        </IconButton>
                    )}
                </View>

                {permission === 'granted' ? (
                    <View style={styles.middle} pointerEvents="none">
                        <View style={styles.frame} />
                        <Text color="#fff" style={styles.centre}>
                            {t('camera.hint')}
                        </Text>
                    </View>
                ) : (
                    <View style={styles.middle}>
                        {permission !== 'loading' && (
                            <Card style={styles.card}>
                                <View style={styles.icon}>
                                    <ScanBarcode color={c.primary} size={40} />
                                </View>
                                <Text variant="heading" style={styles.centre}>
                                    {t('camera.title')}
                                </Text>
                                <Text variant="muted" style={styles.centre}>
                                    {permission === 'missing'
                                        ? t('camera.needsUpdate')
                                        : permission === 'blocked'
                                          ? t('camera.blocked')
                                          : t('camera.why')}
                                </Text>
                                {permission === 'ask' && (
                                    <Button
                                        label={t('camera.allow')}
                                        onPress={() => void ask()}
                                    />
                                )}
                                {permission === 'blocked' && (
                                    <Button
                                        label={t('camera.openSettings')}
                                        onPress={() =>
                                            void Linking.openSettings()
                                        }
                                    />
                                )}
                                <Button
                                    kind="text"
                                    label={t('common.cancel')}
                                    onPress={onClose}
                                />
                            </Card>
                        )}
                    </View>
                )}

                {permission === 'granted' && (
                    <View
                        style={[
                            styles.bottom,
                            { paddingBottom: insets.bottom + spacing.md },
                        ]}
                    >
                        {feedback !== null && (
                            <View
                                accessibilityLiveRegion="polite"
                                style={[
                                    styles.toast,
                                    {
                                        backgroundColor: feedback.ok
                                            ? tint.success.background
                                            : tint.warning.background,
                                    },
                                ]}
                            >
                                <Text
                                    variant="label"
                                    color={
                                        feedback.ok
                                            ? tint.success.foreground
                                            : tint.warning.foreground
                                    }
                                    style={styles.centre}
                                >
                                    {feedback.text}
                                </Text>
                            </View>
                        )}
                        {count > 0 && (
                            <Text color="#fff" style={styles.centre}>
                                {plural('camera.one', 'camera.many', count)}
                            </Text>
                        )}
                        <Button label={t('camera.done')} onPress={onClose} />
                    </View>
                )}
            </View>
        </Modal>
    );
}

const styles = StyleSheet.create({
    screen: { flex: 1 },
    flex: { flex: 1 },
    top: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: spacing.sm,
        paddingHorizontal: spacing.sm,
        backgroundColor: 'rgba(0, 0, 0, 0.45)',
        paddingBottom: spacing.sm,
    },
    middle: {
        flex: 1,
        alignItems: 'center',
        justifyContent: 'center',
        padding: spacing.lg,
        gap: spacing.md,
    },
    frame: {
        width: '80%',
        maxWidth: 360,
        aspectRatio: 2,
        borderWidth: 2,
        borderColor: '#fff',
        borderRadius: radius.md,
    },
    card: {
        width: '100%',
        maxWidth: 420,
        alignItems: 'stretch',
        gap: spacing.md,
    },
    centre: { textAlign: 'center' },
    icon: { alignItems: 'center' },
    bottom: {
        gap: spacing.sm,
        paddingHorizontal: spacing.lg,
        paddingTop: spacing.md,
        backgroundColor: 'rgba(0, 0, 0, 0.45)',
    },
    toast: {
        borderRadius: radius.md,
        paddingHorizontal: spacing.md,
        paddingVertical: spacing.sm,
    },
});

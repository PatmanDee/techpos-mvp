import { Redirect, router } from 'expo-router';
import { useState } from 'react';
import {
    ScrollView,
    StyleSheet,
    useWindowDimensions,
    View,
    Pressable,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useApp } from '../app-state';
import { PinPad } from '../components/PinPad';
import { SyncPill } from '../components/SyncPill';
import { ZimOrbitLogo } from '../components/ZimOrbitLogo';
import { recordMetric } from '../db/database';
import { leaveSteps } from '../leave/device';
import { checkStanding, noStaffMessage } from '../leave/leave';
import { useSync } from '../sync/SyncProvider';
import { useRows } from '../db/hooks';
import { t } from '../i18n';
import { widthClass } from '../layout';
import { verifyPin } from '../pin';
import { radius, spacing, useTheme } from '../theme';
import { useTill } from '../till/TillProvider';
import { Avatar, Button, ErrorText, Text } from '../ui';

/**
 * ADR 0005, ADR 0025 section 6: staff pick their initials tile, then type a
 * 4-digit PIN on a large pad, offline. The PIN is checked against that
 * person's synced hash only. After 5 wrong PINs the till waits 30 seconds,
 * doubling each time; a wrong PIN shakes the dots and says how many tries
 * are left.
 */
type Member = { id: string; display_name: string | null; pin_hash: string };

const FREE_TRIES = 5;

export default function Unlock() {
    const { db, session, cashier, unlock, setStanding } = useApp();
    const sync = useSync();
    const { c } = useTheme();
    const { businessName, shopName } = useTill();
    const { width } = useWindowDimensions();
    const members = useRows<Member>(
        db,
        'SELECT id, display_name, pin_hash FROM memberships WHERE deactivated_at IS NULL AND pin_hash IS NOT NULL ORDER BY display_name COLLATE NOCASE',
    );
    // Undefined until read, so the empty message never flashes.
    const [staff] = useRows<{ n: number }>(
        db,
        'SELECT count(*) AS n FROM memberships WHERE deactivated_at IS NULL AND pin_hash IS NOT NULL',
    );
    const [chosenId, setChosenId] = useState<string | null>(null);
    const [pin, setPin] = useState('');
    const [failures, setFailures] = useState(0);
    const [lockedUntil, setLockedUntil] = useState(0);
    const [checking, setChecking] = useState(false);
    const [shake, setShake] = useState(0);
    const [message, setMessage] = useState<string | null>(null);

    if (session === null) {
        return <Redirect href="/register" />;
    }

    if (cashier !== null) {
        return <Redirect href="/sell" />;
    }

    const chosen =
        members.find((m) => m.id === chosenId) ??
        (members.length === 1 ? members[0] : undefined);
    const nameOf = (m: Member) => m.display_name ?? '?';

    const check = async (entered: string, member: Member): Promise<void> => {
        const now = Date.now();

        if (now < lockedUntil) {
            setPin('');
            setMessage(
                t('unlock.lockedFor', {
                    seconds: Math.ceil((lockedUntil - now) / 1000),
                }),
            );

            return;
        }

        setChecking(true);
        const started = Date.now();
        const ok = await verifyPin(entered, member.pin_hash);
        await recordMetric(db, 'pin_check_ms', Date.now() - started, {
            members: members.length,
            matched: ok,
        });
        setChecking(false);
        setPin('');

        if (ok) {
            setFailures(0);
            setMessage(null);
            unlock({ membershipId: member.id, name: nameOf(member) });
            router.replace('/sell');

            return;
        }

        const count = failures + 1;
        setFailures(count);
        setShake((s) => s + 1);

        if (count >= FREE_TRIES) {
            const wait = 30_000 * 2 ** (count - FREE_TRIES);
            setLockedUntil(Date.now() + wait);
            setMessage(t('unlock.lockedFor', { seconds: wait / 1000 }));
        } else {
            const left = FREE_TRIES - count;
            setMessage(
                left === 1
                    ? t('unlock.triesLeftOne')
                    : t('unlock.triesLeft', { count: left }),
            );
        }
    };

    const onDigit = (digit: string): void => {
        if (chosen === undefined || checking || pin.length >= 4) {
            return;
        }

        const next = pin + digit;
        setPin(next);

        if (next.length === 4) {
            void check(next, chosen);
        }
    };

    // The way out for a till nobody can unlock (DEV-02): retire it in the
    // back office, then check here.
    const checkTill = async (): Promise<void> => {
        setChecking(true);
        setMessage(null);
        const result = await checkStanding(leaveSteps(db, session));
        setChecking(false);

        if (result === 'retired') {
            setStanding('retired');
        } else {
            setMessage(
                result === 'active'
                    ? t('unlock.stillRegistered', { business: businessName })
                    : t('retired.offline'),
            );
        }
    };

    const side = widthClass(width) !== 'compact';
    const showTiles = members.length > 1 && (side || chosen === undefined);
    const showPad = chosen !== undefined;
    return (
        <SafeAreaView style={styles.safe}>
            <View style={styles.top}>
                <View style={styles.names}>
                    <Text variant="heading" numberOfLines={1}>
                        {businessName}
                    </Text>
                    <Text variant="muted" numberOfLines={1}>
                        {`${shopName} · ${session.device.name}`}
                    </Text>
                </View>
                <SyncPill />
            </View>

            {members.length === 0 ? (
                <View style={styles.center}>
                    {staff?.n === 0 && (
                        <>
                            <Text style={styles.centerText}>
                                {t(noStaffMessage(sync), {
                                    business: businessName,
                                })}
                            </Text>
                            {sync.hasSynced && (
                                <Text variant="muted" style={styles.centerText}>
                                    {t('unlock.wrongBusiness', {
                                        code: session.device.code,
                                    })}
                                </Text>
                            )}
                            <Button
                                kind="outline"
                                label={t('common.checkAgain')}
                                disabled={checking}
                                onPress={() => void checkTill()}
                            />
                            <ErrorText message={message} />
                        </>
                    )}
                </View>
            ) : (
                <View style={[styles.body, side && styles.bodySide]}>
                    {showTiles && (
                        <ScrollView
                            contentContainerStyle={styles.tiles}
                            style={side ? styles.tilesSide : undefined}
                        >
                            {/* Slice 6: centred, as the splash shows it. */}
                            {!showPad && (
                                <View style={styles.launchLogo}>
                                    <ZimOrbitLogo size="launch" width={120} />
                                </View>
                            )}
                            <Text variant="title" style={styles.fullWidth}>
                                {t('unlock.whoIsSelling')}
                            </Text>
                            {members.map((m) => {
                                const selected = chosen?.id === m.id;

                                return (
                                    <Pressable
                                        key={m.id}
                                        accessibilityRole="button"
                                        accessibilityState={{ selected }}
                                        onPress={() => {
                                            setChosenId(m.id);
                                            setPin('');
                                            setMessage(null);
                                        }}
                                        style={[
                                            styles.tile,
                                            {
                                                backgroundColor: c.card,
                                                borderColor: selected
                                                    ? c.primary
                                                    : c.border,
                                            },
                                        ]}
                                    >
                                        <Avatar
                                            id={m.id}
                                            name={nameOf(m)}
                                            size={56}
                                        />
                                        <Text variant="label" numberOfLines={1}>
                                            {nameOf(m)}
                                        </Text>
                                    </Pressable>
                                );
                            })}
                        </ScrollView>
                    )}

                    {showPad && (
                        <View style={styles.padArea}>
                            {/* Slice 6: the logo centred over the PIN, in
                                place of the avatar; the heading names who. */}
                            <ZimOrbitLogo size="large" />
                            <Text variant="heading">
                                {t('unlock.pinFor', { name: nameOf(chosen) })}
                            </Text>
                            <PinPad
                                length={pin.length}
                                onDigit={onDigit}
                                onDelete={() => setPin((p) => p.slice(0, -1))}
                                shake={shake}
                                disabled={checking}
                            />
                            <View style={styles.message}>
                                {checking ? (
                                    <Text variant="muted">
                                        {t('unlock.checking')}
                                    </Text>
                                ) : (
                                    <ErrorText message={message} />
                                )}
                            </View>
                            {!side && members.length > 1 && (
                                <Button
                                    kind="text"
                                    label={t('unlock.otherPerson')}
                                    onPress={() => {
                                        setChosenId(null);
                                        setPin('');
                                        setMessage(null);
                                    }}
                                />
                            )}
                        </View>
                    )}
                </View>
            )}
        </SafeAreaView>
    );
}

const styles = StyleSheet.create({
    safe: { flex: 1 },
    top: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: spacing.md,
        paddingHorizontal: spacing.lg,
        paddingVertical: spacing.md,
    },
    names: { flex: 1, minWidth: 0 },
    launchLogo: {
        width: '100%',
        alignItems: 'center',
        paddingTop: spacing.lg,
        paddingBottom: spacing.sm,
    },
    center: {
        flex: 1,
        alignItems: 'center',
        justifyContent: 'center',
        padding: spacing.xl,
        gap: spacing.md,
    },
    centerText: { textAlign: 'center' },
    body: { flex: 1 },
    bodySide: { flexDirection: 'row' },
    tiles: {
        flexDirection: 'row',
        flexWrap: 'wrap',
        gap: spacing.md,
        padding: spacing.lg,
        justifyContent: 'center',
    },
    tilesSide: { flex: 1 },
    fullWidth: { width: '100%', textAlign: 'center' },
    tile: {
        width: 140,
        minHeight: 120,
        borderRadius: radius.lg,
        borderWidth: 1.5,
        alignItems: 'center',
        justifyContent: 'center',
        gap: spacing.sm,
        padding: spacing.md,
    },
    padArea: {
        flex: 1,
        alignItems: 'center',
        justifyContent: 'center',
        gap: spacing.md,
        padding: spacing.lg,
    },
    message: { minHeight: 24 },
});

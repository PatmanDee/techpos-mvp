import { useState } from 'react';
import { ScrollView, StyleSheet } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { api, ApiError } from '../api';
import { useApp } from '../app-state';
import { t } from '../i18n';
import { leaveSteps, sendUnsent, useUnsent, wipeTill } from '../leave/device';
import { checkStanding, finishSignOut } from '../leave/leave';
import type { Session } from '../session';
import { useSync } from '../sync/SyncProvider';
import { spacing, useTheme } from '../theme';
import { Button, ErrorText, Field, Text } from '../ui';

/**
 * DEV-02, ADR 0025 slice 19: covers the till once it may not sell. Either a
 * sign-out whose answer was lost, or a till the back office retired. A
 * retired till with nothing unsent can be registered again; one with
 * unsent records keeps them until someone signs in to send them.
 */
export function LeftScreen() {
    const { c } = useTheme();
    const { standing, session } = useApp();

    if (standing === 'active' || session === null) {
        return null;
    }

    return (
        <SafeAreaView
            style={[StyleSheet.absoluteFill, { backgroundColor: c.background }]}
        >
            <ScrollView
                contentContainerStyle={styles.screen}
                keyboardShouldPersistTaps="handled"
            >
                {standing === 'leaving' ? (
                    <Leaving session={session} />
                ) : (
                    <Retired session={session} />
                )}
            </ScrollView>
        </SafeAreaView>
    );
}

function Leaving({ session }: { session: Session }) {
    const { db, setStanding, onCleared } = useApp();
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState<string | null>(null);

    const finish = async (): Promise<void> => {
        setBusy(true);
        setMessage(null);

        const result = await finishSignOut(leaveSteps(db, session)).catch(
            () => 'unknown' as const,
        );

        if (result === 'done') {
            onCleared();
        } else if (result === 'unknown') {
            setMessage(t('leaving.still'));
            setBusy(false);
        } else {
            setStanding(result);
        }
    };

    return (
        <>
            <Text variant="title">{t('leaving.title')}</Text>
            <Text>{t('leaving.body')}</Text>
            <Button
                label={busy ? t('leaving.checking') : t('common.tryAgain')}
                disabled={busy}
                onPress={() => void finish()}
            />
            <ErrorText message={message} />
        </>
    );
}

function Retired({ session }: { session: Session }) {
    const { db, setStanding, onCleared } = useApp();
    const { salesWaiting } = useSync();
    const unsent = useUnsent(db);
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState<string | null>(null);

    const run = async (work: () => Promise<void>): Promise<void> => {
        setBusy(true);
        setMessage(null);

        try {
            await work();
        } catch (e) {
            setMessage(
                t('common.error', {
                    message: e instanceof Error ? e.message : String(e),
                }),
            );
        } finally {
            setBusy(false);
        }
    };

    const again = () =>
        run(async () => {
            const { waiting } = await leaveSteps(db, session).facts();

            // Counted again at the last moment: unsent records are never cleared.
            if (waiting === 0) {
                await wipeTill(db);
                onCleared();
            }
        });

    const check = () =>
        run(async () => {
            const result = await checkStanding(leaveSteps(db, session));

            if (result === 'active') {
                setStanding('active');
            } else {
                setMessage(
                    t(
                        result === 'retired'
                            ? 'retired.still'
                            : 'retired.offline',
                    ),
                );
            }
        });

    return (
        <>
            <Text variant="title">{t('retired.title')}</Text>
            <Text>
                {t('retired.body', {
                    code: session.device.code,
                    business: session.device.business_name,
                })}
            </Text>

            {unsent === 0 && (
                <>
                    <Text>{t('retired.nothingUnsent')}</Text>
                    <Button
                        label={t('retired.again')}
                        disabled={busy}
                        onPress={() => void again()}
                    />
                </>
            )}

            {unsent !== null && unsent > 0 && (
                <>
                    <Text variant="label">
                        {t('retired.unsent', {
                            count: unsent,
                            sales: salesWaiting,
                        })}
                    </Text>
                    <RecoverForm session={session} busy={busy} run={run} />
                </>
            )}

            <Button
                kind="text"
                label={t('common.checkAgain')}
                disabled={busy}
                onPress={() => void check()}
            />
            <ErrorText message={message} />
        </>
    );
}

/** Signs in like Register, for a token that can only upload. */
function RecoverForm({
    session,
    busy,
    run,
}: {
    session: Session;
    busy: boolean;
    run: (work: () => Promise<void>) => Promise<void>;
}) {
    const { db } = useApp();
    const [phone, setPhone] = useState('');
    const [password, setPassword] = useState('');
    const [code, setCode] = useState('');
    const [factor, setFactor] = useState<'authenticator' | 'phone_code' | null>(
        null,
    );

    const signIn = async <T,>(work: () => Promise<T>): Promise<T> => {
        try {
            return await work();
        } catch (e) {
            throw e instanceof ApiError && e.status === 401
                ? new Error(t('retired.wrongPassword'))
                : e;
        }
    };

    const next = () =>
        run(async () => {
            const found = await signIn(() =>
                api<{
                    second_factor: 'authenticator' | 'phone_code';
                    businesses: { id: string }[];
                }>(session.apiUrl, '/api/v1/devices/register/options', {
                    method: 'POST',
                    body: { phone, password },
                }),
            );

            if (
                !found.businesses.some(
                    (b) => b.id === session.device.business_id,
                )
            ) {
                throw new Error(
                    t('retired.notAllowed', {
                        business: session.device.business_name,
                    }),
                );
            }

            setFactor(found.second_factor);
        });

    const sendCode = () =>
        run(async () => {
            await api(session.apiUrl, '/api/v1/devices/register/code', {
                method: 'POST',
                body: { phone },
            });
        });

    const send = () =>
        run(async () => {
            const { token } = await signIn(() =>
                api<{ token: string }>(
                    session.apiUrl,
                    `/api/v1/devices/${session.device.id}/recover`,
                    {
                        method: 'POST',
                        body: {
                            phone,
                            password,
                            code,
                            business_id: session.device.business_id,
                        },
                    },
                ),
            );

            setPassword('');
            setCode('');
            setFactor(null);
            await sendUnsent(db, session, token);
        });

    return (
        <>
            <Text>{t('retired.signIn')}</Text>
            <Field
                label={t('register.phone')}
                value={phone}
                onChangeText={setPhone}
                keyboardType="phone-pad"
                autoComplete="tel"
            />
            <Field
                label={t('register.password')}
                value={password}
                onChangeText={setPassword}
                secureTextEntry
                autoComplete="current-password"
            />
            {factor === null ? (
                <Button
                    label={t('register.continue')}
                    disabled={busy || phone === '' || password === ''}
                    onPress={() => void next()}
                />
            ) : (
                <>
                    <Field
                        label={t(
                            factor === 'phone_code'
                                ? 'register.code.phone'
                                : 'register.code.authenticator',
                        )}
                        value={code}
                        onChangeText={setCode}
                        keyboardType="number-pad"
                        autoComplete="one-time-code"
                    />
                    {factor === 'phone_code' && (
                        <Button
                            secondary
                            label={t('register.sendCode')}
                            disabled={busy}
                            onPress={() => void sendCode()}
                        />
                    )}
                    <Button
                        label={t('retired.send')}
                        disabled={busy || code === '' || password === ''}
                        onPress={() => void send()}
                    />
                </>
            )}
        </>
    );
}

const styles = StyleSheet.create({
    screen: {
        padding: spacing.xl,
        gap: spacing.md,
        width: '100%',
        maxWidth: 560,
        alignSelf: 'center',
    },
});

import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { t } from '../i18n';
import { verifyPin } from '../pin';
import { spacing } from '../theme';
import type { Approver } from '../till/rights';
import { Button, Chip, ErrorText, Text } from '../ui';
import { PinPad } from './PinPad';

/**
 * A manager approves at the till with their PIN, offline (POS-05, POS-10,
 * POS-12, ADR 0025): checked against their synced hash only, as Unlock
 * does. After 5 wrong PINs it waits 30 seconds, doubling each time.
 * Only people who may approve this change are offered.
 */
const FREE_TRIES = 5;

export function ApprovalStep({
    reason,
    approvers,
    onApproved,
    onCancel,
}: {
    reason: string;
    approvers: readonly Approver[];
    /** The PIN is only for a step the server checks too (DEV-02). */
    onApproved: (membershipId: string, pin: string) => void;
    onCancel: () => void;
}) {
    const [chosenId, setChosenId] = useState<string | null>(null);
    const [pin, setPin] = useState('');
    const [failures, setFailures] = useState(0);
    const [lockedUntil, setLockedUntil] = useState(0);
    const [checking, setChecking] = useState(false);
    const [shake, setShake] = useState(0);
    const [message, setMessage] = useState<string | null>(null);

    const chosen =
        approvers.find((a) => a.id === chosenId) ??
        (approvers.length === 1 ? approvers[0] : undefined);

    const check = async (entered: string): Promise<void> => {
        if (chosen === undefined) {
            return;
        }

        const now = Date.now();

        if (now < lockedUntil) {
            setPin('');
            setMessage(
                t('approve.wait', {
                    seconds: Math.ceil((lockedUntil - now) / 1000),
                }),
            );

            return;
        }

        setChecking(true);
        const ok = await verifyPin(entered, chosen.pinHash);
        setChecking(false);
        setPin('');

        if (ok) {
            onApproved(chosen.id, entered);

            return;
        }

        const count = failures + 1;
        setFailures(count);
        setShake((s) => s + 1);

        if (count >= FREE_TRIES) {
            const wait = 30_000 * 2 ** (count - FREE_TRIES);
            setLockedUntil(Date.now() + wait);
            setMessage(t('approve.wait', { seconds: wait / 1000 }));
        } else {
            setMessage(t('approve.wrong'));
        }
    };

    return (
        <View style={styles.step}>
            <Text variant="muted">{reason}</Text>
            {approvers.length === 0 ? (
                <Text>{t('approve.nobody')}</Text>
            ) : (
                <>
                    {approvers.length > 1 && (
                        <>
                            <Text variant="label">{t('approve.who')}</Text>
                            <View style={styles.people}>
                                {approvers.map((a) => (
                                    <Chip
                                        key={a.id}
                                        label={a.name}
                                        selected={a.id === chosen?.id}
                                        onPress={() => {
                                            setChosenId(a.id);
                                            setPin('');
                                            setMessage(null);
                                        }}
                                    />
                                ))}
                            </View>
                        </>
                    )}
                    {chosen !== undefined && (
                        <>
                            <Text variant="label">
                                {t('approve.pinFor', { name: chosen.name })}
                            </Text>
                            <PinPad
                                length={pin.length}
                                shake={shake}
                                disabled={checking}
                                onDelete={() => setPin((p) => p.slice(0, -1))}
                                onDigit={(digit) => {
                                    if (checking || pin.length >= 4) {
                                        return;
                                    }

                                    const next = pin + digit;
                                    setPin(next);

                                    if (next.length === 4) {
                                        void check(next);
                                    }
                                }}
                            />
                        </>
                    )}
                    <ErrorText message={message} />
                </>
            )}
            <Button kind="text" label={t('common.cancel')} onPress={onCancel} />
        </View>
    );
}

const styles = StyleSheet.create({
    step: { gap: spacing.md },
    people: { flexDirection: 'row', flexWrap: 'wrap', gap: spacing.sm },
});

import type { PowerSyncDatabase } from '@powersync/react-native';
import { useEffect, useState } from 'react';
import { ScrollView } from 'react-native';
import { recordMetric } from '../db/database';
import type { MembershipRow } from '../db/schema';
import { t } from '../i18n';
import { verifyPin } from '../pin';
import { Body, Button, ErrorText, Field, styles, Title } from '../ui';

/**
 * ADR 0005: a 4-digit PIN unlocks the phone, offline, and identifies who is
 * selling. The PIN is checked against each active member's synced hash;
 * after 5 wrong PINs the phone waits 30 seconds, doubling each time.
 */
export type Cashier = { membershipId: string };

const FREE_TRIES = 5;

export function UnlockScreen({
    db,
    onUnlocked,
}: {
    db: PowerSyncDatabase;
    onUnlocked: (cashier: Cashier) => void;
}) {
    const [members, setMembers] = useState<MembershipRow[]>([]);
    const [pin, setPin] = useState('');
    const [failures, setFailures] = useState(0);
    const [lockedUntil, setLockedUntil] = useState(0);
    const [checking, setChecking] = useState(false);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        const abort = new AbortController();

        db.watch(
            'SELECT * FROM memberships WHERE deactivated_at IS NULL AND pin_hash IS NOT NULL',
            [],
            {
                onResult: (result) =>
                    setMembers((result.rows?._array ?? []) as MembershipRow[]),
            },
            { signal: abort.signal },
        );

        return () => abort.abort();
    }, [db]);

    const unlock = async (): Promise<void> => {
        const now = Date.now();

        if (now < lockedUntil) {
            setError(
                t('unlock.lockedFor', {
                    seconds: Math.ceil((lockedUntil - now) / 1000),
                }),
            );

            return;
        }

        setChecking(true);
        setError(null);
        const started = Date.now();
        let match: MembershipRow | undefined;

        for (const member of members) {
            if (
                member.pin_hash !== null &&
                (await verifyPin(pin, member.pin_hash))
            ) {
                match = member;
                break;
            }
        }

        const ms = Date.now() - started;
        await recordMetric(db, 'pin_check_ms', ms, {
            members: members.length,
            matched: match !== undefined,
        });
        setChecking(false);
        setPin('');

        if (match === undefined) {
            const count = failures + 1;
            setFailures(count);

            if (count >= FREE_TRIES) {
                setLockedUntil(Date.now() + 30_000 * 2 ** (count - FREE_TRIES));
            }

            setError(t('unlock.wrong'));

            return;
        }

        setFailures(0);
        onUnlocked({ membershipId: match.id });
    };

    return (
        <ScrollView
            contentContainerStyle={styles.screen}
            keyboardShouldPersistTaps="handled"
        >
            <Title>{t('unlock.title')}</Title>
            {members.length === 0 && <Body>{t('unlock.waiting')}</Body>}
            <Field
                label={t('unlock.pin')}
                value={pin}
                onChangeText={(text) =>
                    setPin(text.replace(/\D/g, '').slice(0, 4))
                }
                keyboardType="number-pad"
                secureTextEntry
                maxLength={4}
                autoFocus
            />
            <Button
                label={t('unlock.ok')}
                onPress={() => void unlock()}
                disabled={checking || pin.length !== 4 || members.length === 0}
            />
            <ErrorText message={error} />
        </ScrollView>
    );
}

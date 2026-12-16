import { useState } from 'react';
import { useApp, useSession } from '../app-state';
import { useCart } from '../cart/CartProvider';
import { t } from '../i18n';
import { leaveSteps, useUnsent } from '../leave/device';
import { signOut, signOutBlockers, type Blocker } from '../leave/leave';
import { useShift } from '../shifts/useShift';
import { useSync } from '../sync/SyncProvider';
import { useTill } from '../till/TillProvider';
import { Button, Card, ErrorText, Text } from '../ui';
import { ApprovalStep } from './ApprovalStep';
import { Sheet } from './Sheet';

/**
 * DEV-02, ADR 0025 slice 19: takes this till out of the business, kept
 * apart from Lock. Needs a connection, nothing unsent, no open shift, and
 * the PIN of someone who may manage devices, checked again on the server.
 */
export function SignOutCard() {
    const { businessName } = useTill();
    const [open, setOpen] = useState(false);

    return (
        <Card>
            <Text variant="heading">{t('signOut.title')}</Text>
            <Text variant="muted">
                {t('signOut.hint', { business: businessName })}
            </Text>
            <Button
                kind="outline"
                label={t('signOut.button')}
                onPress={() => setOpen(true)}
            />
            {open && <SignOutSheet onClose={() => setOpen(false)} />}
        </Card>
    );
}

function SignOutSheet({ onClose }: { onClose: () => void }) {
    const { db, leaving, setStanding, onCleared } = useApp();
    const session = useSession();
    const sync = useSync();
    const { shift } = useShift();
    const { lines } = useCart();
    const { businessName, deviceManagers } = useTill();
    const waiting = useUnsent(db);
    const [found, setFound] = useState<Blocker[]>([]);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const now = signOutBlockers({
        connected: sync.connected,
        waiting: waiting ?? 0,
        shiftOpen: shift !== null,
    });
    const blockers = now.length > 0 ? now : found;

    const approved = async (
        membershipId: string,
        pin: string,
    ): Promise<void> => {
        setBusy(true);
        setError(null);
        setFound([]);
        leaving.current = true;

        try {
            const result = await signOut(
                leaveSteps(db, session, { membershipId, pin }),
            );

            switch (result.kind) {
                case 'done':
                    onCleared();

                    return;
                case 'unknown':
                    setStanding('leaving');

                    return;
                case 'blocked':
                    setFound(result.blockers);
                    break;
                case 'refused':
                    setError(result.message);
                    break;
            }
        } catch (e) {
            setError(e instanceof Error ? e.message : String(e));
        } finally {
            leaving.current = false;
        }

        setBusy(false);
    };

    return (
        <Sheet
            visible
            title={t('signOut.button')}
            onClose={() => {
                if (!busy) {
                    onClose();
                }
            }}
        >
            <Text>{t('signOut.what', { business: businessName })}</Text>
            {lines.length > 0 && <Text>{t('signOut.cart')}</Text>}
            {busy ? (
                <Text variant="muted">{t('signOut.busy')}</Text>
            ) : waiting === null ? null : blockers.length > 0 ? (
                <>
                    <Text variant="label">{t('signOut.notYet')}</Text>
                    {blockers.map((blocker) => (
                        <Text key={blocker}>
                            {t(`signOut.blocked.${blocker}`, {
                                count: waiting,
                            })}
                        </Text>
                    ))}
                    {now.length === 0 && (
                        <Button
                            kind="outline"
                            label={t('common.tryAgain')}
                            onPress={() => setFound([])}
                        />
                    )}
                </>
            ) : deviceManagers.length === 0 ? (
                <Text>
                    {t('signOut.nobody', { code: session.device.code })}
                </Text>
            ) : (
                <ApprovalStep
                    reason={t('signOut.approve')}
                    approvers={deviceManagers}
                    onApproved={(id, pin) => void approved(id, pin)}
                    onCancel={onClose}
                />
            )}
            <ErrorText message={error} />
        </Sheet>
    );
}

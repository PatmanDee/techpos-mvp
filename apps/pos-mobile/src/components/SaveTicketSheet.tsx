import { useEffect, useState } from 'react';
import { StyleSheet } from 'react-native';
import { useApp } from '../app-state';
import { useCart } from '../cart/CartProvider';
import { t } from '../i18n';
import { saveTicket } from '../tickets/save';
import { ticketTitle } from '../tickets/tickets';
import { Button, ErrorText, Field, Text } from '../ui';
import { Sheet } from './Sheet';

/**
 * TKT-01 (ADR 0030, ADR 0025 slice 12): saves the cart as an open ticket
 * with an optional name, or as the next version of the ticket it came
 * from. No money is taken. The cart is cleared for the next customer.
 */
export function SaveTicketSheet({
    visible,
    onClose,
    onSaved,
}: {
    visible: boolean;
    onClose: () => void;
    /** The ticket's title, for "Saved Table 4". */
    onSaved: (title: string) => void;
}) {
    const { db, session, cashier } = useApp();
    const cart = useCart();
    const [name, setName] = useState('');
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        if (visible) {
            setName(cart.ticket?.name ?? '');
            setError(null);
            setSaving(false);
        }
        // Only when the sheet opens: typing must not be reset.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [visible]);

    const save = async (): Promise<void> => {
        const total = cart.totals?.total ?? null;

        if (session === null || cashier === null || total === null || saving) {
            return;
        }

        setSaving(true);

        try {
            const saved = await saveTicket(db, session, cashier.membershipId, {
                ticket:
                    cart.ticket === null
                        ? null
                        : {
                              id: cart.ticket.id,
                              number: cart.ticket.number,
                              basedOn: cart.ticket.basedOn,
                          },
                name,
                snapshot: cart.snapshot(),
                total,
                // TKT-02: tickets added to the cart close as merged into this one.
                merged: cart.merged.map((m) => ({
                    id: m.id,
                    basedOn: m.basedOn,
                })),
            });
            const trimmed = name.trim();

            cart.clear();
            onSaved(
                ticketTitle({
                    name: trimmed === '' ? null : trimmed,
                    number: saved.number,
                }),
            );
        } catch (e) {
            setError(
                t('common.error', {
                    message: e instanceof Error ? e.message : String(e),
                }),
            );
            setSaving(false);
        }
    };

    return (
        <Sheet
            visible={visible}
            title={
                cart.ticket === null
                    ? t('tickets.saveTitle')
                    : t('tickets.saveAgain', {
                          ticket: ticketTitle(cart.ticket),
                      })
            }
            onClose={onClose}
            footer={
                <Button
                    label={t('tickets.save')}
                    onPress={() => void save()}
                    disabled={saving || cart.totals === null}
                    style={styles.flex}
                />
            }
        >
            <Field
                label={t('tickets.name')}
                value={name}
                onChangeText={setName}
                maxLength={60}
                autoFocus
                returnKeyType="done"
                onSubmitEditing={() => void save()}
            />
            <Text variant="muted">{t('tickets.nameHint')}</Text>
            <ErrorText message={error} />
        </Sheet>
    );
}

const styles = StyleSheet.create({
    flex: { flex: 1 },
});

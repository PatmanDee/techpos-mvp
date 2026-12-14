import { format, type Money } from '@pos/core';
import { Minus, Plus } from 'lucide-react-native';
import { useEffect, useMemo, useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { useApp } from '../app-state';
import { useCart } from '../cart/CartProvider';
import { cartTotals, saleLinesOf } from '../cart/totals';
import { t } from '../i18n';
import { allowsFractions, step, thousandths } from '../quantity';
import { spacing, useTheme } from '../theme';
import { splitTicket, type SplitResult } from '../tickets/merge';
import { saveTicket, splitOffTicket } from '../tickets/save';
import { ticketTitle, type TicketSnapshot } from '../tickets/tickets';
import { useTill } from '../till/TillProvider';
import { Button, Chip, ErrorText, Field, IconButton, Text } from '../ui';
import { Sheet } from './Sheet';

/**
 * TKT-02 (ADR 0030 part 6b, ADR 0025 slice 13): moves lines, or part of an
 * item's quantity, out of the cart into a new open ticket. Items sold each
 * step by one; a measured line, or one with a fixed discount, moves whole.
 * The cart keeps what is left: for a ticket, that is saved in the same
 * transaction, so the cashier can charge it straight away.
 */
export function SplitTicketSheet({
    visible,
    onClose,
    onSplit,
}: {
    visible: boolean;
    onClose: () => void;
    /** The new ticket's title, for "Saved Ticket 9". */
    onSplit: (title: string) => void;
}) {
    const { db, session, cashier } = useApp();
    const { terms } = useTill();
    const { c } = useTheme();
    const cart = useCart();
    const [moving, setMoving] = useState<string[]>([]);
    const [name, setName] = useState('');
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        if (visible) {
            setMoving(cart.lines.map(() => '0'));
            setName('');
            setError(null);
            setSaving(false);
        }
        // Only when the sheet opens: the cart does not change under it.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [visible]);

    const result: SplitResult = useMemo(
        () => splitTicket(cart.snapshot(), moving),
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [moving, cart.lines, cart.cartDiscount, cart.level],
    );

    const totalOf = (snapshot: TicketSnapshot): Money | null => {
        try {
            return cartTotals(
                saleLinesOf(snapshot.lines),
                terms,
                snapshot.cartDiscount?.discount,
            ).total;
        } catch {
            return null;
        }
    };

    const keepTotal = 'keep' in result ? totalOf(result.keep) : null;
    const movedTotal = 'moved' in result ? totalOf(result.moved) : null;

    const set = (index: number, quantity: string): void =>
        setMoving((current) =>
            current.map((q, i) => (i === index ? quantity : q)),
        );

    const split = async (): Promise<void> => {
        if (
            session === null ||
            cashier === null ||
            !('keep' in result) ||
            keepTotal === null ||
            movedTotal === null ||
            saving
        ) {
            return;
        }

        setSaving(true);

        try {
            let number: number;

            if (cart.ticket === null) {
                // A cart that is not a ticket: the moved lines become one.
                number = (
                    await saveTicket(db, session, cashier.membershipId, {
                        ticket: null,
                        name,
                        snapshot: result.moved,
                        total: movedTotal,
                    })
                ).number;
                cart.afterSplit(result.keep, null);
            } else {
                const done = await splitOffTicket(
                    db,
                    session,
                    cashier.membershipId,
                    {
                        from: {
                            id: cart.ticket.id,
                            name: cart.ticket.name,
                            basedOn: cart.ticket.basedOn,
                        },
                        keep: { snapshot: result.keep, total: keepTotal },
                        moved: {
                            name,
                            snapshot: result.moved,
                            total: movedTotal,
                        },
                        merged: cart.merged.map((m) => ({
                            id: m.id,
                            basedOn: m.basedOn,
                        })),
                    },
                );
                number = done.number;
                cart.afterSplit(result.keep, done.keptVersionId);
            }

            const trimmed = name.trim();

            onSplit(
                ticketTitle({
                    name: trimmed === '' ? null : trimmed.slice(0, 60),
                    number,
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

    const problem =
        'problem' in result
            ? result.problem === 'everything'
                ? t('tickets.splitEverything')
                : result.problem === 'nothing'
                  ? t('tickets.splitNothing')
                  : null
            : null;

    return (
        <Sheet
            visible={visible}
            title={t('tickets.splitTitle')}
            onClose={onClose}
            footer={
                <Button
                    label={t('tickets.split')}
                    onPress={() => void split()}
                    disabled={
                        saving ||
                        !('keep' in result) ||
                        keepTotal === null ||
                        movedTotal === null
                    }
                    style={styles.flex}
                />
            }
        >
            <Text variant="muted">{t('tickets.splitExplain')}</Text>
            {cart.lines.map((line, index) => {
                const moved = moving[index] ?? '0';
                const wholeOnly =
                    allowsFractions(line.unit) ||
                    (line.discount !== undefined && 'fixed' in line.discount);

                return (
                    <View
                        key={`${line.key}-${index}`}
                        style={[styles.line, { borderBottomColor: c.border }]}
                    >
                        <View style={styles.flex}>
                            <Text variant="label" numberOfLines={2}>
                                {line.name}
                            </Text>
                            <Text variant="muted">
                                {wholeOnly
                                    ? t('tickets.splitWholeOnly')
                                    : t('tickets.splitMoving', {
                                          moved,
                                          quantity: line.quantity,
                                      })}
                            </Text>
                        </View>
                        {wholeOnly ? (
                            <Chip
                                label={t('tickets.splitWhole', {
                                    name: line.name,
                                })}
                                selected={moved !== '0'}
                                onPress={() =>
                                    set(
                                        index,
                                        moved === '0' ? line.quantity : '0',
                                    )
                                }
                            />
                        ) : (
                            <>
                                <IconButton
                                    label={t('tickets.splitLess', {
                                        name: line.name,
                                    })}
                                    disabled={moved === '0'}
                                    onPress={() =>
                                        set(index, step(moved, -1) ?? '0')
                                    }
                                >
                                    <Minus color={c.primary} size={20} />
                                </IconButton>
                                <Text variant="heading" style={styles.quantity}>
                                    {moved}
                                </Text>
                                <IconButton
                                    label={t('tickets.splitMore', {
                                        name: line.name,
                                    })}
                                    disabled={
                                        thousandths(moved) >=
                                        thousandths(line.quantity)
                                    }
                                    onPress={() => {
                                        const more = step(moved, 1);

                                        if (more !== null) {
                                            set(index, more);
                                        }
                                    }}
                                >
                                    <Plus color={c.primary} size={20} />
                                </IconButton>
                            </>
                        )}
                    </View>
                );
            })}
            {keepTotal !== null && movedTotal !== null && (
                <Text variant="label">
                    {t('tickets.splitTotals', {
                        moved: format(movedTotal),
                        keep: format(keepTotal),
                    })}
                </Text>
            )}
            {'discountStays' in result && result.discountStays && (
                <Text variant="muted">{t('tickets.splitDiscountStays')}</Text>
            )}
            {problem !== null && <Text variant="muted">{problem}</Text>}
            <Field
                label={t('tickets.splitName')}
                value={name}
                onChangeText={setName}
                maxLength={60}
                returnKeyType="done"
            />
            <ErrorText message={error} />
        </Sheet>
    );
}

const styles = StyleSheet.create({
    flex: { flex: 1 },
    line: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: spacing.sm,
        paddingVertical: spacing.sm,
        borderBottomWidth: StyleSheet.hairlineWidth,
        minHeight: 56,
    },
    quantity: { minWidth: 32, textAlign: 'center' },
});

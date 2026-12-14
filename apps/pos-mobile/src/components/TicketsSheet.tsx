import { format } from '@pos/core';
import { Copy, ListPlus, Trash2, X } from 'lucide-react-native';
import { useMemo, useState } from 'react';
import {
    FlatList,
    Modal,
    Pressable,
    ScrollView,
    StyleSheet,
    View,
} from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { useApp } from '../app-state';
import { useCart } from '../cart/CartProvider';
import { plural, t } from '../i18n';
import { shortages } from '../stock/shortages';
import { useStock } from '../stock/StockProvider';
import { radius, spacing, useTheme } from '../theme';
import { saveTicket } from '../tickets/save';
import {
    filterTickets,
    isOld,
    linesLost,
    ticketTitle,
    titleOf,
    warningText,
    type TicketFilter,
    type TicketState,
    type TicketStatus,
} from '../tickets/tickets';
import type {
    AddResult,
    LoadResult,
    TicketNotice,
} from '../tickets/useLoadTicket';
import type { Tickets } from '../tickets/useTickets';
import { Button, Chip, ErrorText, IconButton, Text } from '../ui';
import { when } from '../when';
import { DeleteTicketSheet } from './DeleteTicketSheet';
import { SaveTicketSheet } from './SaveTicketSheet';
import { Sheet } from './Sheet';

type Step =
    | { kind: 'list' }
    | { kind: 'replace'; ticket: TicketState }
    | { kind: 'save'; ticket: TicketState }
    | { kind: 'openOn'; ticket: TicketState; action: 'open' | 'add' }
    | { kind: 'delete'; ticket: TicketState };

/**
 * TKT-02, TKT-03 (ADR 0030, ADR 0025 slice 12): this shop's tickets, by
 * status, cashier and date. Tapping an open ticket puts it in the cart; a
 * cart that already has items is saved as a ticket or cleared first, and a
 * ticket another till has open asks before it opens here too.
 *
 * TKT-02 (ADR 0030 part 6b), with merging on: Add puts another open
 * ticket's lines into the cart, to be merged when it is saved or paid. A
 * merged ticket whose lines are on no open ticket (another till changed it
 * after the merge, or it went into a ticket already closed) offers Copy to
 * a new ticket.
 */
export function TicketsSheet({
    visible,
    tickets,
    load,
    add,
    onClose,
    onOpened,
    onAdded,
    onCopied,
}: {
    visible: boolean;
    tickets: Tickets;
    load: (state: TicketState) => LoadResult;
    /** TKT-02: absent while merging is off. */
    add?: (state: TicketState) => AddResult;
    onClose: () => void;
    onOpened: (notice: TicketNotice) => void;
    onAdded: (notice: TicketNotice) => void;
    /** The new ticket's title, for "Copied its lines to Ticket 12". */
    onCopied: (title: string) => void;
}) {
    const { db, session, cashier } = useApp();
    const { c, tint } = useTheme();
    const insets = useSafeAreaInsets();
    const cart = useCart();
    const stock = useStock();
    const [filter, setFilter] = useState<TicketFilter>({
        status: 'open',
        cashier: null,
        days: 'all',
    });
    const [step, setStep] = useState<Step>({ kind: 'list' });
    const [problem, setProblem] = useState<string | null>(null);
    const now = new Date();
    const shown = filterTickets(tickets.states, filter, now);
    const cashiers = useMemo(
        () =>
            [
                ...new Set(
                    tickets.states.flatMap((s) =>
                        [s.savedBy, s.createdBy].filter(
                            (id): id is string => id !== null,
                        ),
                    ),
                ),
            ]
                .map((id) => ({ id, name: tickets.names.get(id) ?? '' }))
                .filter((p) => p.name !== '')
                .sort((a, b) => a.name.localeCompare(b.name)),
        [tickets.states, tickets.names],
    );

    const close = (): void => {
        setStep({ kind: 'list' });
        setProblem(null);
        onClose();
    };

    const finish = (ticket: TicketState): void => {
        const result = load(ticket);

        if ('problem' in result) {
            setStep({ kind: 'list' });
            setProblem(
                result.problem === 'currency'
                    ? t('tickets.currency', { currency: result.currency })
                    : t('tickets.broken'),
            );

            return;
        }

        setStep({ kind: 'list' });
        setProblem(null);
        onOpened(result.notice);
    };

    /** TKT-02: the ticket's lines into the cart, to be merged into its ticket. */
    const finishAdd = (ticket: TicketState): void => {
        if (add === undefined) {
            return;
        }

        const result = add(ticket);
        const title = ticketTitle(ticket);

        setStep({ kind: 'list' });

        if ('problem' in result) {
            setProblem(
                result.problem === 'currency'
                    ? t('tickets.currency', { currency: result.currency })
                    : result.problem === 'level'
                      ? t('tickets.addLevel', { ticket: title })
                      : result.problem === 'discount'
                        ? t('tickets.addDiscount', { ticket: title })
                        : result.problem === 'customer'
                          ? t('tickets.addCustomer', { ticket: title })
                          : t('tickets.broken'),
            );

            return;
        }

        setProblem(null);
        onAdded(result.notice);
    };

    /** Asks about another till, then loads or adds. */
    const openChecked = (
        ticket: TicketState,
        action: 'open' | 'add' = 'open',
    ): void => {
        if (ticket.openOn !== null) {
            setStep({ kind: 'openOn', ticket, action });
        } else if (action === 'add') {
            finishAdd(ticket);
        } else {
            finish(ticket);
        }
    };

    /** TKT-02: lines on no open ticket, saved again as a new one. */
    const copy = async (ticket: TicketState): Promise<void> => {
        if (
            session === null ||
            cashier === null ||
            ticket.snapshot === null ||
            ticket.total === null ||
            ticket.snapshot.lines.length === 0
        ) {
            setProblem(t('tickets.broken'));

            return;
        }

        try {
            const saved = await saveTicket(db, session, cashier.membershipId, {
                ticket: null,
                name: ticket.name,
                snapshot: ticket.snapshot,
                total: ticket.total,
            });

            setProblem(null);
            onCopied(ticketTitle({ name: ticket.name, number: saved.number }));
        } catch (e) {
            setProblem(
                t('common.error', {
                    message: e instanceof Error ? e.message : String(e),
                }),
            );
        }
    };

    /** TKT-02: another open ticket the cart could take in. */
    const mayAdd = (ticket: TicketState): boolean =>
        add !== undefined &&
        ticket.status === 'open' &&
        cart.lines.length > 0 &&
        cart.ticket?.id !== ticket.id &&
        !cart.merged.some((m) => m.id === ticket.id);

    const statuses: TicketStatus[] =
        tickets.merge || tickets.states.some((s) => s.status === 'merged')
            ? ['open', 'paid', 'deleted', 'merged']
            : ['open', 'paid', 'deleted'];

    const pick = (ticket: TicketState): void => {
        setProblem(null);

        // Already in the cart: keep what the cashier changed since.
        if (cart.ticket?.id === ticket.id) {
            close();

            return;
        }

        if (cart.lines.length > 0) {
            setStep({ kind: 'replace', ticket });
        } else {
            openChecked(ticket);
        }
    };

    const short = (ticket: TicketState): boolean =>
        stock.ready &&
        ticket.snapshot !== null &&
        shortages(
            ticket.snapshot.lines.map((line) => ({
                variantId: line.kind === 'item' ? line.variantId : null,
                packFactor:
                    line.packId === null
                        ? null
                        : (stock.packFactors.get(line.packId) ?? null),
                quantity: line.quantity,
            })),
            stock.items,
            stock.levels,
        ).some((s) => !stock.hidden.has(s.variantId));

    const pill = (text: string, background: string, foreground: string) => (
        <View key={text} style={[styles.pill, { backgroundColor: background }]}>
            <Text variant="small" color={foreground}>
                {text}
            </Text>
        </View>
    );

    return (
        <Modal visible={visible} animationType="slide" onRequestClose={close}>
            <View
                style={[
                    styles.screen,
                    {
                        backgroundColor: c.background,
                        paddingTop: insets.top,
                        paddingBottom: insets.bottom,
                    },
                ]}
            >
                <View style={styles.header}>
                    <Text variant="heading" style={styles.flex}>
                        {t('tickets.title')}
                    </Text>
                    <IconButton label={t('common.close')} onPress={close}>
                        <X color={c.foreground} size={22} />
                    </IconButton>
                </View>

                <ScrollView
                    horizontal
                    showsHorizontalScrollIndicator={false}
                    style={styles.chipRow}
                    contentContainerStyle={styles.chips}
                >
                    {statuses.map((status) => (
                        <Chip
                            key={status}
                            label={t(`tickets.status.${status}`)}
                            selected={filter.status === status}
                            onPress={() => setFilter({ ...filter, status })}
                        />
                    ))}
                    {(['today', 'week', 'all'] as const).map((days) => (
                        <Chip
                            key={days}
                            label={t(`tickets.days.${days}`)}
                            selected={filter.days === days}
                            onPress={() => setFilter({ ...filter, days })}
                        />
                    ))}
                </ScrollView>
                {cashiers.length > 1 && (
                    <ScrollView
                        horizontal
                        showsHorizontalScrollIndicator={false}
                        style={styles.chipRow}
                        contentContainerStyle={styles.chips}
                    >
                        <Chip
                            label={t('tickets.everyone')}
                            selected={filter.cashier === null}
                            onPress={() =>
                                setFilter({ ...filter, cashier: null })
                            }
                        />
                        {cashiers.map((person) => (
                            <Chip
                                key={person.id}
                                label={person.name}
                                selected={filter.cashier === person.id}
                                onPress={() =>
                                    setFilter({ ...filter, cashier: person.id })
                                }
                            />
                        ))}
                    </ScrollView>
                )}

                {problem !== null && (
                    <View style={styles.problem}>
                        <ErrorText message={problem} />
                    </View>
                )}

                <FlatList
                    data={shown}
                    keyExtractor={(s) => s.id}
                    contentContainerStyle={styles.list}
                    ListEmptyComponent={
                        <Text variant="muted">{t('tickets.empty')}</Text>
                    }
                    renderItem={({ item }) => {
                        const title = ticketTitle(item);
                        const savedBy =
                            item.savedBy === null
                                ? ''
                                : (tickets.names.get(item.savedBy) ?? '');
                        const open = item.status === 'open';

                        return (
                            <View
                                style={[
                                    styles.row,
                                    { borderBottomColor: c.border },
                                ]}
                            >
                                <Pressable
                                    accessibilityRole="button"
                                    accessibilityLabel={t(
                                        'tickets.openTicket',
                                        {
                                            ticket: title,
                                        },
                                    )}
                                    disabled={!open}
                                    onPress={() => pick(item)}
                                    style={styles.rowMain}
                                >
                                    <View style={styles.rowTop}>
                                        <Text
                                            variant="label"
                                            numberOfLines={1}
                                            style={styles.flex}
                                        >
                                            {title}
                                        </Text>
                                        <Text variant="label">
                                            {item.total === null
                                                ? ''
                                                : format(item.total)}
                                        </Text>
                                    </View>
                                    <Text variant="muted" numberOfLines={2}>
                                        {[
                                            item.name === null
                                                ? null
                                                : t('tickets.number', {
                                                      number: item.number,
                                                  }),
                                            plural(
                                                'tickets.lineOne',
                                                'tickets.lines',
                                                item.lineCount,
                                            ),
                                            item.mergedInto === null
                                                ? null
                                                : t('tickets.mergedInto', {
                                                      ticket: titleOf(
                                                          tickets.states,
                                                          item.mergedInto,
                                                      ),
                                                  }),
                                            item.splitFrom === null
                                                ? null
                                                : t('tickets.splitFrom', {
                                                      ticket: titleOf(
                                                          tickets.states,
                                                          item.splitFrom,
                                                      ),
                                                  }),
                                            open
                                                ? savedBy === ''
                                                    ? t('tickets.savedWhen', {
                                                          when: when(
                                                              item.savedAt,
                                                              now,
                                                          ),
                                                      })
                                                    : t('tickets.savedBy', {
                                                          when: when(
                                                              item.savedAt,
                                                              now,
                                                          ),
                                                          name: savedBy,
                                                      })
                                                : t('tickets.closedWhen', {
                                                      status: t(
                                                          `tickets.status.${item.status}`,
                                                      ),
                                                      when: when(
                                                          item.closedAt ??
                                                              item.savedAt,
                                                          now,
                                                      ),
                                                  }),
                                        ]
                                            .filter((p) => p !== null)
                                            .join(' · ')}
                                    </Text>
                                    {open && (
                                        <View style={styles.badges}>
                                            {isOld(item, now) &&
                                                pill(
                                                    t('tickets.old'),
                                                    c.secondary,
                                                    c.secondaryForeground,
                                                )}
                                            {short(item) &&
                                                pill(
                                                    t('tickets.short'),
                                                    tint.warning.background,
                                                    tint.warning.foreground,
                                                )}
                                            {item.openOn !== null &&
                                                pill(
                                                    t('tickets.openOn', {
                                                        till: item.openOn.till,
                                                        when: when(
                                                            item.openOn.at,
                                                            now,
                                                        ),
                                                    }),
                                                    tint.info.background,
                                                    tint.info.foreground,
                                                )}
                                            {item.other !== null &&
                                                pill(
                                                    t('tickets.twoTills'),
                                                    tint.warning.background,
                                                    tint.warning.foreground,
                                                )}
                                        </View>
                                    )}
                                    {item.warnings.length > 0 && (
                                        <View style={styles.badges}>
                                            {item.warnings.map((warning) =>
                                                pill(
                                                    warningText(
                                                        warning,
                                                        tickets.states,
                                                    ),
                                                    tint.warning.background,
                                                    tint.warning.foreground,
                                                ),
                                            )}
                                        </View>
                                    )}
                                </Pressable>
                                {mayAdd(item) && (
                                    <IconButton
                                        label={t('tickets.add', {
                                            ticket: title,
                                        })}
                                        onPress={() => {
                                            setProblem(null);
                                            openChecked(item, 'add');
                                        }}
                                    >
                                        <ListPlus color={c.primary} size={20} />
                                    </IconButton>
                                )}
                                {!open && linesLost(item) && (
                                    <IconButton
                                        label={t('tickets.copyLabel', {
                                            ticket: title,
                                        })}
                                        onPress={() => void copy(item)}
                                    >
                                        <Copy color={c.primary} size={20} />
                                    </IconButton>
                                )}
                                {open && (
                                    <IconButton
                                        label={t('tickets.delete', {
                                            ticket: title,
                                        })}
                                        onPress={() =>
                                            setStep({
                                                kind: 'delete',
                                                ticket: item,
                                            })
                                        }
                                    >
                                        <Trash2
                                            color={c.mutedForeground}
                                            size={20}
                                        />
                                    </IconButton>
                                )}
                            </View>
                        );
                    }}
                />
            </View>

            {step.kind === 'replace' && (
                <Sheet
                    visible
                    title={t('tickets.replaceTitle')}
                    onClose={() => setStep({ kind: 'list' })}
                    footer={
                        <View style={styles.footer}>
                            <Button
                                label={t('tickets.replaceSave')}
                                onPress={() =>
                                    setStep({
                                        kind: 'save',
                                        ticket: step.ticket,
                                    })
                                }
                            />
                            {mayAdd(step.ticket) && (
                                <Button
                                    kind="outline"
                                    label={t('tickets.replaceAdd')}
                                    onPress={() =>
                                        openChecked(step.ticket, 'add')
                                    }
                                />
                            )}
                            <Button
                                kind="outline"
                                label={t('tickets.replaceClear')}
                                onPress={() => {
                                    cart.clear();
                                    openChecked(step.ticket);
                                }}
                            />
                        </View>
                    }
                >
                    <Text>
                        {t('tickets.replaceExplain', {
                            ticket: ticketTitle(step.ticket),
                        })}
                    </Text>
                </Sheet>
            )}

            <SaveTicketSheet
                visible={step.kind === 'save'}
                onClose={() => setStep({ kind: 'list' })}
                onSaved={() => {
                    if (step.kind === 'save') {
                        openChecked(step.ticket);
                    }
                }}
            />

            {step.kind === 'openOn' && step.ticket.openOn !== null && (
                <Sheet
                    visible
                    title={t('tickets.openOnTitle', {
                        till: step.ticket.openOn.till,
                    })}
                    onClose={() => setStep({ kind: 'list' })}
                    footer={
                        <Button
                            label={t('tickets.openAnyway')}
                            onPress={() =>
                                step.action === 'add'
                                    ? finishAdd(step.ticket)
                                    : finish(step.ticket)
                            }
                            style={styles.flex}
                        />
                    }
                >
                    <Text>
                        {t('tickets.openOnExplain', {
                            till: step.ticket.openOn.till,
                            ticket: ticketTitle(step.ticket),
                            when: when(step.ticket.openOn.at, now),
                        })}
                    </Text>
                </Sheet>
            )}

            {step.kind === 'delete' && (
                <DeleteTicketSheet
                    ticket={step.ticket}
                    onClose={() => setStep({ kind: 'list' })}
                    onDeleted={() => {
                        if (cart.ticket?.id === step.ticket.id) {
                            cart.clear();
                        }

                        setStep({ kind: 'list' });
                    }}
                />
            )}
        </Modal>
    );
}

const styles = StyleSheet.create({
    screen: { flex: 1 },
    flex: { flex: 1 },
    header: {
        flexDirection: 'row',
        alignItems: 'center',
        paddingHorizontal: spacing.lg,
        minHeight: 56,
    },
    chipRow: { flexGrow: 0 },
    chips: {
        gap: spacing.sm,
        paddingHorizontal: spacing.lg,
        paddingBottom: spacing.sm,
        alignItems: 'center',
    },
    problem: { paddingHorizontal: spacing.lg },
    list: { paddingHorizontal: spacing.lg, paddingBottom: spacing.lg },
    row: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: spacing.sm,
        paddingVertical: spacing.sm,
        minHeight: 64,
        borderBottomWidth: StyleSheet.hairlineWidth,
    },
    rowMain: { flex: 1, gap: 2 },
    rowTop: { flexDirection: 'row', alignItems: 'center', gap: spacing.sm },
    badges: { flexDirection: 'row', flexWrap: 'wrap', gap: spacing.xs },
    pill: {
        borderRadius: radius.pill,
        paddingHorizontal: spacing.sm,
        paddingVertical: 2,
    },
    footer: { flex: 1, gap: spacing.sm },
});

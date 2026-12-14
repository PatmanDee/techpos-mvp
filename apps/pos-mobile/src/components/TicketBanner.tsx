import { format } from '@pos/core';
import { ClipboardList, X } from 'lucide-react-native';
import { StyleSheet, View } from 'react-native';
import { t } from '../i18n';
import { radius, spacing, useTheme } from '../theme';
import type { TicketNotice } from '../tickets/useLoadTicket';
import { Button, IconButton, Text } from '../ui';

/**
 * ADR 0030 (ADR 0025 slice 12): after a ticket is put in the cart, Sell
 * says what changed since it was saved: prices (TKT-02, repriced at
 * today's), and whether two tills saved it at once, with the other
 * version a tap away. A notice that a ticket was saved has no details.
 */
export function TicketBanner({
    notice,
    onUseOther,
    onClose,
}: {
    notice: { text: string; ticket: TicketNotice | null };
    onUseOther: () => void;
    onClose: () => void;
}) {
    const { tint } = useTheme();
    const ticket = notice.ticket;
    const tone =
        ticket !== null && (ticket.changes.length > 0 || ticket.other !== null)
            ? tint.warning
            : tint.info;

    return (
        <View
            style={[styles.banner, { backgroundColor: tone.background }]}
            accessibilityRole="summary"
            accessibilityLiveRegion="polite"
        >
            <ClipboardList color={tone.foreground} size={20} />
            <View style={styles.flex}>
                <Text variant="label" color={tone.foreground}>
                    {notice.text}
                </Text>
                {ticket !== null && ticket.changes.length > 0 && (
                    <Text variant="small" color={tone.foreground}>
                        {t('tickets.priceChanged', {
                            changes: ticket.changes
                                .map((change) =>
                                    t('tickets.priceChange', {
                                        name: change.name,
                                        from: format(change.from),
                                        to: format(change.to),
                                    }),
                                )
                                .join(', '),
                        })}
                    </Text>
                )}
                {ticket !== null && ticket.other !== null && (
                    <>
                        <Text variant="small" color={tone.foreground}>
                            {t('tickets.twoTillsNotice')}
                        </Text>
                        <Button
                            kind="text"
                            label={t('tickets.useOther', {
                                till: ticket.other.device_name ?? '',
                            })}
                            onPress={onUseOther}
                            style={styles.other}
                        />
                    </>
                )}
            </View>
            <IconButton label={t('common.close')} onPress={onClose}>
                <X color={tone.foreground} size={18} />
            </IconButton>
        </View>
    );
}

const styles = StyleSheet.create({
    banner: {
        flexDirection: 'row',
        alignItems: 'flex-start',
        gap: spacing.sm,
        marginHorizontal: spacing.md,
        marginTop: spacing.sm,
        paddingHorizontal: spacing.md,
        paddingVertical: spacing.xs,
        borderRadius: radius.md,
    },
    flex: { flex: 1, gap: 2, paddingTop: spacing.xs },
    other: { alignSelf: 'flex-start', paddingHorizontal: 0 },
});

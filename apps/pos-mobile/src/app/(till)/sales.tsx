import { format, money } from '@pos/core';
import { SectionList, StyleSheet, View } from 'react-native';
import { useApp, useSession } from '../../app-state';
import { MethodIcon } from '../../components/MethodIcon';
import { useRows } from '../../db/hooks';
import { t } from '../../i18n';
import { radius, spacing, useTheme } from '../../theme';
import { Card, Text } from '../../ui';
import { dayKey, dayLabel, when } from '../../when';

/**
 * ADR 0025 section 6: today's sales first, grouped by day, in local time,
 * with the icons of the methods paid by and an "Uploading" or "Needs
 * attention" tag when it applies. Receipt view
 * and reprint come with their slices.
 */
type SaleRow = {
    id: string;
    receipt_number: string;
    currency: string;
    total_minor: number;
    device_id: string;
    device_created_at: string;
    server_received_at: string | null;
    flagged: number;
    /** The methods paid by, comma separated, in tender order. */
    methods: string | null;
};

export default function Sales() {
    const { db } = useApp();
    const session = useSession();
    const { c, tint } = useTheme();
    const sales = useRows<SaleRow>(
        db,
        `SELECT s.id, s.receipt_number, s.currency, s.total_minor, s.device_id, s.device_created_at, s.server_received_at,
                EXISTS (SELECT 1 FROM sync_flags f WHERE f.sale_id = s.id) AS flagged,
                (SELECT group_concat(t.method) FROM (SELECT method FROM sale_tenders
                    WHERE sale_id = s.id GROUP BY method ORDER BY MIN(position)) t) AS methods
         FROM sales s WHERE s.store_id = ? ORDER BY s.device_created_at DESC LIMIT 200`,
        [session.device.store_id],
    );

    const sections: { title: string; data: SaleRow[] }[] = [];
    for (const sale of sales) {
        const key = dayKey(sale.device_created_at);
        const last = sections[sections.length - 1];

        if (
            last !== undefined &&
            dayKey(last.data[0]?.device_created_at ?? '') === key
        ) {
            last.data.push(sale);
        } else {
            sections.push({
                title: dayLabel(sale.device_created_at),
                data: [sale],
            });
        }
    }

    return (
        <SectionList
            sections={sections}
            keyExtractor={(sale) => sale.id}
            contentContainerStyle={styles.list}
            ListEmptyComponent={<Text variant="muted">{t('sales.empty')}</Text>}
            renderSectionHeader={({ section }) => (
                <Text variant="small" style={styles.section}>
                    {section.title}
                </Text>
            )}
            renderItem={({ item: sale }) => {
                const mine = sale.device_id === session.device.id;
                const tag =
                    sale.flagged === 1
                        ? { text: t('sales.attention'), colour: tint.warning }
                        : mine && sale.server_received_at === null
                          ? { text: t('sales.uploading'), colour: tint.info }
                          : !mine
                            ? {
                                  text: t('sales.otherTill'),
                                  colour: {
                                      background: c.muted,
                                      foreground: c.mutedForeground,
                                  },
                              }
                            : null;

                return (
                    <Card style={styles.row}>
                        <View style={styles.flex}>
                            <View style={styles.receipt}>
                                <Text variant="label">
                                    {sale.receipt_number}
                                </Text>
                                {(sale.methods ?? '')
                                    .split(',')
                                    .filter((m) => m !== '')
                                    .map((m) => (
                                        <MethodIcon
                                            key={m}
                                            methodKey={m}
                                            color={c.mutedForeground}
                                            size={16}
                                        />
                                    ))}
                            </View>
                            <Text variant="muted">
                                {when(sale.device_created_at)}
                            </Text>
                        </View>
                        <View style={styles.right}>
                            <Text variant="heading">
                                {format(money(sale.currency, sale.total_minor))}
                            </Text>
                            {tag !== null && (
                                <View
                                    style={[
                                        styles.tag,
                                        {
                                            backgroundColor:
                                                tag.colour.background,
                                        },
                                    ]}
                                >
                                    <Text
                                        variant="small"
                                        color={tag.colour.foreground}
                                    >
                                        {tag.text}
                                    </Text>
                                </View>
                            )}
                        </View>
                    </Card>
                );
            }}
        />
    );
}

const styles = StyleSheet.create({
    list: { padding: spacing.md, gap: spacing.sm },
    section: { marginTop: spacing.md, textTransform: 'uppercase' },
    row: { flexDirection: 'row', alignItems: 'center', padding: spacing.md },
    flex: { flex: 1, gap: 2 },
    receipt: { flexDirection: 'row', alignItems: 'center', gap: spacing.xs },
    right: { alignItems: 'flex-end', gap: spacing.xs },
    tag: {
        borderRadius: radius.pill,
        paddingHorizontal: spacing.sm,
        paddingVertical: 2,
    },
});

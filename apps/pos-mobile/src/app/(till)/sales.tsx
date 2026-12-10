import { format, money } from '@pos/core';
import { router } from 'expo-router';
import { useState } from 'react';
import {
    Pressable,
    SectionList,
    StyleSheet,
    View,
    useWindowDimensions,
} from 'react-native';
import { useApp, useSession } from '../../app-state';
import { MethodIcon } from '../../components/MethodIcon';
import { ReceiptView } from '../../components/ReceiptView';
import { useRows } from '../../db/hooks';
import { t } from '../../i18n';
import { widthClass } from '../../layout';
import { radius, spacing, useTheme } from '../../theme';
import { Button, Card, Text } from '../../ui';
import { dayKey, dayLabel, when } from '../../when';

/** Sales shown at first, and added by each "Show earlier sales". */
const PAGE = 100;

/**
 * ADR 0025 section 6 and slice 7 (RCP-05): this till's own sales, newest
 * first, grouped by day, in local time, with the icons of the methods
 * paid by and an "Uploading" or "Needs attention" tag when it applies.
 * Tapping one opens its receipt: full screen on phones, beside the list
 * from 840 dp.
 */
type SaleRow = {
    id: string;
    receipt_number: string;
    currency: string;
    total_minor: number;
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
    const { width } = useWindowDimensions();
    const wide = widthClass(width) === 'expanded';
    const [limit, setLimit] = useState(PAGE);
    const [selected, setSelected] = useState<string | null>(null);
    const sales = useRows<SaleRow>(
        db,
        `SELECT s.id, s.receipt_number, s.currency, s.total_minor, s.device_created_at, s.server_received_at,
                EXISTS (SELECT 1 FROM sync_flags f WHERE f.sale_id = s.id) AS flagged,
                (SELECT group_concat(t.method) FROM (SELECT method FROM sale_tenders
                    WHERE sale_id = s.id GROUP BY method ORDER BY MIN(position)) t) AS methods
         FROM sales s WHERE s.device_id = ? ORDER BY s.device_created_at DESC, s.id DESC LIMIT ?`,
        [session.device.id, limit],
    );
    const open = (id: string): void => {
        if (wide) {
            setSelected(id);
        } else {
            router.push({ pathname: '/receipt/[id]', params: { id } });
        }
    };
    const shown = selected ?? sales[0]?.id ?? null;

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

    const list = (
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
            ListFooterComponent={
                sales.length >= limit ? (
                    <Button
                        kind="text"
                        label={t('sales.earlier')}
                        onPress={() => setLimit((n) => n + PAGE)}
                    />
                ) : undefined
            }
            renderItem={({ item: sale }) => {
                const tag =
                    sale.flagged === 1
                        ? { text: t('sales.attention'), colour: tint.warning }
                        : sale.server_received_at === null
                          ? { text: t('sales.uploading'), colour: tint.info }
                          : null;
                const current = wide && sale.id === shown;

                return (
                    <Pressable
                        accessibilityRole="button"
                        accessibilityState={{ selected: current }}
                        onPress={() => open(sale.id)}
                    >
                        {({ pressed }) => (
                            <Card
                                style={[
                                    styles.row,
                                    current && {
                                        borderColor: c.primary,
                                        borderWidth: 1,
                                    },
                                    pressed && { backgroundColor: c.accent },
                                ]}
                            >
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
                                        {format(
                                            money(
                                                sale.currency,
                                                sale.total_minor,
                                            ),
                                        )}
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
                        )}
                    </Pressable>
                );
            }}
        />
    );

    if (!wide) {
        return list;
    }

    return (
        <View style={styles.split}>
            <View style={styles.listPane}>{list}</View>
            <View style={[styles.receiptPane, { borderColor: c.border }]}>
                {shown === null ? (
                    <View style={styles.pick}>
                        <Text variant="muted">{t('sales.pick')}</Text>
                    </View>
                ) : (
                    <ReceiptView key={shown} saleId={shown} />
                )}
            </View>
        </View>
    );
}

const styles = StyleSheet.create({
    split: { flex: 1, flexDirection: 'row' },
    listPane: { width: 400 },
    receiptPane: { flex: 1, borderLeftWidth: StyleSheet.hairlineWidth },
    pick: { flex: 1, alignItems: 'center', justifyContent: 'center' },
    list: { padding: spacing.md, gap: spacing.sm },
    section: { marginTop: spacing.md, textTransform: 'uppercase' },
    row: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: spacing.sm,
        padding: spacing.md,
    },
    flex: { flex: 1, minWidth: 0, gap: 2 },
    receipt: {
        flexDirection: 'row',
        flexWrap: 'wrap',
        alignItems: 'center',
        gap: spacing.xs,
    },
    right: { alignItems: 'flex-end', gap: spacing.xs },
    tag: {
        borderRadius: radius.pill,
        paddingHorizontal: spacing.sm,
        paddingVertical: 2,
    },
});

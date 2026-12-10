import { useMemo } from 'react';
import { ScrollView, StyleSheet, View } from 'react-native';
import { useApp } from '../app-state';
import { useRows } from '../db/hooks';
import { t } from '../i18n';
import {
    buildReceipt,
    type ReceiptChangeRow,
    type ReceiptLineRow,
    type ReceiptSaleRow,
    type ReceiptStatus,
    type ReceiptTenderRow,
} from '../receipt/receipt';
import { radius, spacing, useTheme } from '../theme';
import { Button, Card, Text } from '../ui';
import { when } from '../when';
import { MethodIcon } from './MethodIcon';

/**
 * RCP-05 (ADR 0025 slice 7): one sale's receipt, read from this phone's
 * database, in the Sneat invoice look: a card for who and when, a card for
 * the items and totals, a card for the payment. Works offline; nothing is
 * worked out again. Reprint (RCP-01) and resend (RCP-02) wait for their
 * stages.
 */
export function ReceiptView({ saleId }: { saleId: string }) {
    const { db } = useApp();
    const { c, tint } = useTheme();
    const [sale] = useRows<ReceiptSaleRow>(
        db,
        `SELECT s.id, s.receipt_number, s.currency, s.base_currency, s.prices_include_tax, s.subtotal_minor,
                s.discount_minor, s.cart_discount_minor, s.tax_minor, s.total_minor, s.rounding_minor,
                s.device_created_at, s.server_received_at,
                coalesce(b.trading_name, b.name) AS business_name, st.name AS store_name,
                m.display_name AS cashier_name
         FROM sales s
         LEFT JOIN businesses b ON b.id = s.business_id
         LEFT JOIN stores st ON st.id = s.store_id
         LEFT JOIN memberships m ON m.id = s.cashier_membership_id
         WHERE s.id = ?`,
        [saleId],
    );
    const lines = useRows<ReceiptLineRow>(
        db,
        `SELECT name, kind, quantity, unit_price_minor, tax_category, tax_rate, price_includes_tax,
                discount_minor, cart_discount_minor, amount_minor, tax_minor, total_minor, note
         FROM sale_lines WHERE sale_id = ? ORDER BY position`,
        [saleId],
    );
    const tenders = useRows<ReceiptTenderRow>(
        db,
        `SELECT t.method, m.name AS method_name, t.currency, t.amount_minor, t.rate,
                t.in_sale_currency_minor, t.reference
         FROM sale_tenders t LEFT JOIN payment_methods m ON m.id = t.payment_method_id
         WHERE t.sale_id = ? ORDER BY t.position`,
        [saleId],
    );
    const change = useRows<ReceiptChangeRow>(
        db,
        'SELECT currency, amount_minor, rate, in_sale_currency_minor FROM sale_change_parts WHERE sale_id = ? ORDER BY position',
        [saleId],
    );
    const flagRows = useRows<{ reason: string }>(
        db,
        'SELECT reason FROM sync_flags WHERE sale_id = ? ORDER BY created_at',
        [saleId],
    );

    const receipt = useMemo(
        () =>
            sale === undefined
                ? null
                : buildReceipt({
                      sale,
                      lines,
                      tenders,
                      change,
                      flags: flagRows.map((f) => f.reason),
                  }),
        [sale, lines, tenders, change, flagRows],
    );

    if (sale === undefined || receipt === null) {
        return (
            <View style={styles.missing}>
                <Text variant="muted">{t('receipt.missing')}</Text>
            </View>
        );
    }

    const tag = statusTag(receipt.status, c, tint);

    return (
        <ScrollView contentContainerStyle={styles.screen}>
            <Card style={styles.gap}>
                <View style={styles.headRow}>
                    <View style={styles.flex}>
                        <Text variant="heading">
                            {sale.business_name ?? ''}
                        </Text>
                        {sale.store_name !== null && (
                            <Text variant="muted">{sale.store_name}</Text>
                        )}
                    </View>
                    <View
                        style={[
                            styles.tag,
                            { backgroundColor: tag.background },
                        ]}
                    >
                        <Text variant="small" color={tag.foreground}>
                            {tag.text}
                        </Text>
                    </View>
                </View>
                <View style={[styles.rule, { backgroundColor: c.border }]} />
                <Text variant="label">
                    {t('receipt.title', { receipt: sale.receipt_number })}
                </Text>
                <Text variant="muted">{when(sale.device_created_at)}</Text>
                {sale.cashier_name !== null && (
                    <Text variant="muted">
                        {t('receipt.servedBy', { name: sale.cashier_name })}
                    </Text>
                )}
            </Card>

            {receipt.status !== 'uploaded' && (
                <Card
                    style={[
                        styles.gap,
                        {
                            backgroundColor:
                                receipt.status === 'attention'
                                    ? tint.warning.background
                                    : tint.info.background,
                            borderLeftWidth: 4,
                            borderLeftColor:
                                receipt.status === 'attention'
                                    ? c.warning
                                    : c.info,
                        },
                    ]}
                >
                    <Text>
                        {receipt.status === 'attention'
                            ? t('receipt.attention')
                            : t('receipt.uploading')}
                    </Text>
                    {receipt.flags.map((flag) => (
                        <Text key={flag} variant="label">
                            {`• ${flag}`}
                        </Text>
                    ))}
                </Card>
            )}

            <Card style={styles.gap}>
                <Text variant="small" style={styles.caps}>
                    {t('receipt.items')}
                </Text>
                {receipt.lines.map((line, i) => (
                    <View
                        key={i}
                        style={[styles.line, { borderColor: c.border }]}
                    >
                        <View style={styles.amountRow}>
                            <Text variant="label" style={styles.flex}>
                                {line.name}
                            </Text>
                            <Text variant="label">{line.amount}</Text>
                        </View>
                        <Text variant="muted">{line.detail}</Text>
                        {line.discount !== null && (
                            <View style={styles.amountRow}>
                                <Text variant="muted" style={styles.flex}>
                                    {t('receipt.discounts')}
                                </Text>
                                <Text variant="muted">{line.discount}</Text>
                            </View>
                        )}
                        {line.note !== null && (
                            <Text variant="muted" style={styles.note}>
                                {line.note}
                            </Text>
                        )}
                    </View>
                ))}
                <View style={styles.totals}>
                    {receipt.totals.map((total) => (
                        <View key={total.label} style={styles.amountRow}>
                            <Text
                                variant={total.strong ? 'label' : 'muted'}
                                style={styles.flex}
                            >
                                {total.label}
                            </Text>
                            <Text variant={total.strong ? 'heading' : 'body'}>
                                {total.value}
                            </Text>
                        </View>
                    ))}
                </View>
            </Card>

            <Card style={styles.gap}>
                <Text variant="small" style={styles.caps}>
                    {t('receipt.payment')}
                </Text>
                {receipt.tenders.map((tender, i) => (
                    <View key={i} style={styles.tender}>
                        <MethodIcon
                            methodKey={tender.methodKey}
                            color={c.mutedForeground}
                        />
                        <View style={styles.flex}>
                            <View style={styles.amountRow}>
                                <Text variant="label" style={styles.flex}>
                                    {tender.label}
                                </Text>
                                <Text variant="label">{tender.amount}</Text>
                            </View>
                            {tender.converted !== null && (
                                <Text variant="muted">
                                    {`= ${tender.converted} · ${tender.rate ?? ''}`}
                                </Text>
                            )}
                            {tender.reference !== null && (
                                <Text variant="muted">
                                    {t('receipt.reference', {
                                        reference: tender.reference,
                                    })}
                                </Text>
                            )}
                        </View>
                    </View>
                ))}
                <View style={styles.amountRow}>
                    <Text variant="muted" style={styles.flex}>
                        {t('receipt.change')}
                    </Text>
                    <View style={styles.right}>
                        {receipt.change.length === 0 ? (
                            <Text>{t('receipt.noChange')}</Text>
                        ) : (
                            receipt.change.map((part, i) => (
                                <Text key={i}>{part}</Text>
                            ))
                        )}
                    </View>
                </View>
            </Card>

            <View style={styles.buttons}>
                <Button
                    kind="outline"
                    label={t('receipt.reprint')}
                    disabled
                    onPress={() => undefined}
                    style={styles.flex}
                />
                <Button
                    kind="outline"
                    label={t('receipt.resend')}
                    disabled
                    onPress={() => undefined}
                    style={styles.flex}
                />
            </View>
            <Text variant="muted" style={styles.centre}>
                {t('receipt.later')}
            </Text>
        </ScrollView>
    );
}

type Tag = { text: string; background: string; foreground: string };

function statusTag(
    status: ReceiptStatus,
    c: ReturnType<typeof useTheme>['c'],
    tint: ReturnType<typeof useTheme>['tint'],
): Tag {
    switch (status) {
        case 'attention':
            return { text: t('sales.attention'), ...tint.warning };
        case 'uploading':
            return { text: t('sales.uploading'), ...tint.info };
        case 'uploaded':
            return {
                text: t('sales.uploaded'),
                background: c.muted,
                foreground: c.mutedForeground,
            };
    }
}

const styles = StyleSheet.create({
    screen: {
        padding: spacing.md,
        gap: spacing.md,
        maxWidth: 560,
        width: '100%',
        alignSelf: 'center',
    },
    missing: {
        flex: 1,
        alignItems: 'center',
        justifyContent: 'center',
        padding: spacing.xl,
    },
    gap: { gap: spacing.xs },
    flex: { flex: 1 },
    headRow: {
        flexDirection: 'row',
        alignItems: 'flex-start',
        gap: spacing.sm,
    },
    rule: { height: StyleSheet.hairlineWidth, marginVertical: spacing.sm },
    caps: { textTransform: 'uppercase', marginBottom: spacing.xs },
    line: {
        gap: 2,
        paddingVertical: spacing.sm,
        borderBottomWidth: StyleSheet.hairlineWidth,
    },
    amountRow: {
        flexDirection: 'row',
        alignItems: 'baseline',
        gap: spacing.sm,
    },
    note: { fontStyle: 'italic' },
    totals: { gap: spacing.xs, paddingTop: spacing.sm },
    tender: {
        flexDirection: 'row',
        alignItems: 'flex-start',
        gap: spacing.md,
        paddingVertical: spacing.xs,
    },
    right: { alignItems: 'flex-end' },
    tag: {
        borderRadius: radius.pill,
        paddingHorizontal: spacing.sm,
        paddingVertical: 2,
    },
    buttons: { flexDirection: 'row', gap: spacing.sm },
    centre: { textAlign: 'center' },
});

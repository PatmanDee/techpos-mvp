import { router } from 'expo-router';
import { useMemo, useState } from 'react';
import { Linking, ScrollView, StyleSheet, View } from 'react-native';
import { useApp } from '../app-state';
import { useRows } from '../db/hooks';
import { exchangeBlock } from '../exchange/exchange';
import { t } from '../i18n';
import {
    mayMessage,
    receiptMessage,
    sendOnWhatsApp,
    waLink,
} from '../messages/messages';
import { logMessage } from '../messages/save';
import {
    buildReceipt,
    type ReceiptChangeRow,
    type ReceiptCustomerRow,
    type ReceiptLineRow,
    type ReceiptRefundRow,
    type ReceiptVoidRow,
    type ReceiptSaleRow,
    type ReceiptStatus,
    type ReceiptTenderRow,
} from '../receipt/receipt';
import { useShift } from '../shifts/useShift';
import { radius, spacing, useTheme } from '../theme';
import { Button, Card, ErrorText, Text } from '../ui';
import { when } from '../when';
import {
    refundable,
    voidBlock,
    type PriorRefundLine,
    type RefundSaleLine,
} from '../refund/refund';
import { TILL_EXCHANGE } from '../sync/connector';
import { useTill } from '../till/TillProvider';
import { MethodIcon } from './MethodIcon';
import { useAccount } from '../credit/useAccount';
import { useWallet } from '../wallet/useWallet';
import { walletText } from '../wallet/wallet';
import { VoidSheet } from './VoidSheet';

/**
 * RCP-05 (ADR 0025 slice 7): one sale's receipt, read from this phone's
 * database, in the Sneat invoice look: a card for who and when, a card for
 * the items and totals, a card for the payment. Works offline; nothing is
 * worked out again. Reprint (RCP-01) and resend (RCP-02) wait for their
 * stages. Refunds and a void show against the sale, from any till (RET-02,
 * RET-06, ADR 0026); Refund and Void start them.
 */
export function ReceiptView({ saleId }: { saleId: string }) {
    const { db, session, cashier } = useApp();
    const { c, tint } = useTheme();
    const [voiding, setVoiding] = useState(false);
    const shifts = useShift();
    const [sale] = useRows<
        ReceiptSaleRow & { device_id: string; shift_id: string | null }
    >(
        db,
        `SELECT s.id, s.device_id, s.shift_id, s.receipt_number, s.currency, s.base_currency, s.prices_include_tax, s.subtotal_minor,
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
                t.in_sale_currency_minor, t.reference, xr.receipt_number AS exchange_receipt
         FROM sale_tenders t LEFT JOIN payment_methods m ON m.id = t.payment_method_id
         LEFT JOIN refunds xr ON xr.id = t.refund_id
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
    const refundRows = useRows<Omit<ReceiptRefundRow, 'lines' | 'payouts'>>(
        db,
        `SELECT r.id, r.receipt_number, r.total_minor, r.rounding_minor, r.device_created_at,
                m.display_name AS cashier_name
         FROM refunds r LEFT JOIN memberships m ON m.id = r.cashier_membership_id
         WHERE r.sale_id = ? ORDER BY r.device_created_at, r.id`,
        [saleId],
    );
    const refundLines = useRows<
        ReceiptRefundRow['lines'][number] & { refund_id: string }
    >(
        db,
        `SELECT l.refund_id, l.name, l.quantity, l.total_minor, l.restock
         FROM refund_lines l JOIN refunds r ON r.id = l.refund_id
         WHERE r.sale_id = ? ORDER BY l.refund_id, l.position`,
        [saleId],
    );
    const refundPayouts = useRows<
        ReceiptRefundRow['payouts'][number] & { refund_id: string }
    >(
        db,
        `SELECT p.refund_id, p.kind, p.method, pm.name AS method_name, p.currency, p.amount_minor,
                xs.receipt_number AS exchange_receipt
         FROM refund_payouts p JOIN refunds r ON r.id = p.refund_id
         LEFT JOIN payment_methods pm ON pm.id = p.payment_method_id
         LEFT JOIN sales xs ON xs.id = p.exchange_sale_id
         WHERE r.sale_id = ? ORDER BY p.refund_id, p.position`,
        [saleId],
    );
    // RET-04: what may still come back, for Exchange (ADR 0026 part 9).
    const goods = useRows<RefundSaleLine>(
        db,
        `SELECT id, kind, name, item_id, quantity, total_minor, tax_minor
         FROM sale_lines WHERE sale_id = ? ORDER BY position`,
        [saleId],
    );
    const prior = useRows<PriorRefundLine>(
        db,
        `SELECT l.sale_line_id, l.quantity FROM refund_lines l
         JOIN refunds r ON r.id = l.refund_id WHERE r.sale_id = ?`,
        [saleId],
    );
    const exchangeRows = useRows<{ value: string | null }>(
        db,
        'SELECT value FROM device_settings WHERE id = ?',
        [TILL_EXCHANGE],
    );
    const { terms } = useTill();
    const [voided] = useRows<ReceiptVoidRow>(
        db,
        `SELECT v.device_created_at, m.display_name AS approver_name, v.reason
         FROM sale_voids v LEFT JOIN memberships m ON m.id = v.approved_by_membership_id
         WHERE v.sale_id = ? ORDER BY v.device_created_at, v.id LIMIT 1`,
        [saleId],
    );
    // ADR 0031: the customer the sale names, or the one they were merged into.
    const [customer] = useRows<ReceiptCustomerRow>(
        db,
        `SELECT CASE WHEN r.id IS NULL THEN c.name ELSE r.name END AS name,
                CASE WHEN r.id IS NULL THEN c.phone ELSE r.phone END AS phone,
                CASE WHEN r.id IS NULL THEN c.tin ELSE r.tin END AS tin,
                CASE WHEN r.id IS NULL THEN c.vat_number ELSE r.vat_number END AS vat_number
         FROM sales s JOIN customers c ON c.id = s.customer_id
         LEFT JOIN customers r ON r.id = c.merged_into_id
         WHERE s.id = ?`,
        [saleId],
    );
    // WAL-04: the customer's store credit now, kept by whoever they were merged into.
    // NOT-01: their number and consent, also from whoever they were merged into.
    const [owner] = useRows<{
        id: string;
        root_id: string;
        phone: string | null;
        consents_messages: number | null;
    }>(
        db,
        `SELECT c.id, COALESCE(c.merged_into_id, c.id) AS root_id,
                CASE WHEN r.id IS NULL THEN c.phone ELSE r.phone END AS phone,
                CASE WHEN r.id IS NULL THEN c.consents_messages ELSE r.consents_messages END
                    AS consents_messages
         FROM sales s JOIN customers c ON c.id = s.customer_id
         LEFT JOIN customers r ON r.id = c.merged_into_id
         WHERE s.id = ?`,
        [saleId],
    );
    const [sendError, setSendError] = useState<string | null>(null);
    const wallet = useWallet(owner?.id ?? null, owner?.root_id ?? null);
    const walletLine = wallet.on ? walletText(wallet.balances) : null;
    // CRD-01 (ADR 0033): behind TillCredit, what the customer owes on account now.
    const credit = useAccount(owner?.id ?? null, owner?.root_id ?? null);
    const owed = credit.on ? (credit.account?.balance ?? null) : null;
    const refunds = useMemo(
        (): ReceiptRefundRow[] =>
            refundRows.map((refund) => ({
                ...refund,
                lines: refundLines.filter((l) => l.refund_id === refund.id),
                payouts: refundPayouts.filter((p) => p.refund_id === refund.id),
            })),
        [refundRows, refundLines, refundPayouts],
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
                      refunds,
                      voided: voided ?? null,
                      customer: customer ?? null,
                      wallet: walletLine,
                      account: owed,
                  }),
        [
            sale,
            lines,
            tenders,
            change,
            flagRows,
            refunds,
            voided,
            customer,
            walletLine,
            owed,
        ],
    );

    if (sale === undefined || receipt === null) {
        return (
            <View style={styles.missing}>
                <Text variant="muted">{t('receipt.missing')}</Text>
            </View>
        );
    }

    // NOT-01, WAL-04 (ADR 0032 part 9): behind TillWallet, to a customer
    // who agreed to messages, opened in the shop's own WhatsApp.
    const canSend = wallet.on && mayMessage(owner) && receipt.voided === null;
    const sendReceipt = async (): Promise<void> => {
        if (
            !canSend ||
            owner === undefined ||
            owner.phone === null ||
            session === null
        ) {
            return;
        }

        setSendError(null);
        const phone = owner.phone;
        const text = receiptMessage(receipt, {
            business: sale.business_name ?? '',
            receiptNumber: sale.receipt_number,
        });

        const sent = await sendOnWhatsApp(
            () => Linking.openURL(waLink(phone, text)),
            () =>
                logMessage(db, session, {
                    customerId: owner.root_id,
                    kind: 'receipt',
                    saleId,
                    membershipId: cashier?.membershipId ?? null,
                }),
        );

        if (sent === 'not_opened') {
            setSendError(t('receipt.sendFailed'));
        } else if (sent === 'not_logged') {
            setSendError(t('receipt.sendNotLogged'));
        }
    };

    const tag = statusTag(receipt.status, c, tint);
    const blocked = voidBlock(sale, {
        deviceId: session?.device.id ?? '',
        now: new Date(),
        voided: receipt.voided !== null,
        refunded: receipt.refunds.length > 0,
        exchanged: tenders.some((tender) => tender.method === 'exchange'),
        // ADR 0034: with shifts, the window is the sale's own open shift.
        openShiftId: shifts.shift?.id ?? null,
        saleShiftId: sale.shift_id,
    });
    const exchangeBlocked = exchangeBlock(sale, {
        on: exchangeRows[0]?.value === '1',
        tillCurrency: terms.currency,
        voided: receipt.voided !== null,
        nothingLeft: refundable(goods, prior).every(
            (item) => item.left === '0',
        ),
    });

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
                {receipt.customer !== null && (
                    <View accessibilityLabel={t('receipt.customer')}>
                        <Text>{receipt.customer.name}</Text>
                        {receipt.customer.phone !== '' && (
                            <Text variant="muted">
                                {receipt.customer.phone}
                            </Text>
                        )}
                        {receipt.customer.taxIds !== null && (
                            <Text variant="muted">
                                {receipt.customer.taxIds}
                            </Text>
                        )}
                        {receipt.customer.wallet !== null && (
                            <Text>{receipt.customer.wallet}</Text>
                        )}
                        {receipt.customer.account !== null && (
                            <Text>{receipt.customer.account}</Text>
                        )}
                    </View>
                )}
            </Card>

            {receipt.voided !== null && (
                <Card
                    style={[
                        styles.gap,
                        {
                            backgroundColor: tint.destructive.background,
                            borderLeftWidth: 4,
                            borderLeftColor: c.destructive,
                        },
                    ]}
                >
                    <Text variant="label" color={tint.destructive.foreground}>
                        {receipt.voided.approver === null
                            ? t('receipt.voidedNoName', {
                                  when: when(receipt.voided.at),
                              })
                            : t('receipt.voidedBy', {
                                  when: when(receipt.voided.at),
                                  name: receipt.voided.approver,
                              })}
                    </Text>
                    <Text>{t('receipt.voidedNote')}</Text>
                    {receipt.voided.reason !== null && (
                        <Text variant="muted" style={styles.note}>
                            {receipt.voided.reason}
                        </Text>
                    )}
                </Card>
            )}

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

            {receipt.refunds.length > 0 && (
                <Card style={styles.gap}>
                    <View style={styles.amountRow}>
                        <Text
                            variant="small"
                            style={[styles.caps, styles.flex]}
                        >
                            {t('receipt.refunds')}
                        </Text>
                        <Text variant="label">
                            {`${t('receipt.refundedTotal')} ${receipt.refunded ?? ''}`}
                        </Text>
                    </View>
                    {receipt.refunds.map((refund) => (
                        <View
                            key={refund.id}
                            style={[styles.line, { borderColor: c.border }]}
                        >
                            <View style={styles.amountRow}>
                                <Text variant="label" style={styles.flex}>
                                    {t('receipt.refundTitle', {
                                        receipt: refund.receiptNumber,
                                    })}
                                </Text>
                                <Text variant="label">{refund.total}</Text>
                            </View>
                            <Text variant="muted">
                                {refund.cashier === null
                                    ? when(refund.at)
                                    : t('receipt.refundBy', {
                                          when: when(refund.at),
                                          name: refund.cashier,
                                      })}
                            </Text>
                            {refund.lines.map((line, i) => (
                                <View key={i} style={styles.refundLine}>
                                    <View style={styles.amountRow}>
                                        <Text style={styles.flex}>
                                            {line.name}
                                        </Text>
                                        <Text>{line.amount}</Text>
                                    </View>
                                    {line.detail !== null && (
                                        <Text variant="muted">
                                            {line.detail}
                                        </Text>
                                    )}
                                    {line.damaged && (
                                        <Text
                                            variant="small"
                                            color={tint.warning.foreground}
                                        >
                                            {t('receipt.damaged')}
                                        </Text>
                                    )}
                                </View>
                            ))}
                            {refund.payouts.map((payout, i) => (
                                <Text key={i} variant="muted">
                                    {payout}
                                </Text>
                            ))}
                            {refund.rounding !== null && (
                                <Text variant="muted">
                                    {`${t('receipt.rounding')} ${refund.rounding}`}
                                </Text>
                            )}
                        </View>
                    ))}
                </Card>
            )}

            {receipt.voided === null && (
                <View style={styles.buttons}>
                    <Button
                        kind="outline"
                        label={t('receipt.refund')}
                        onPress={() =>
                            router.push({
                                pathname: '/refund/[id]',
                                params: { id: saleId },
                            })
                        }
                        style={styles.flex}
                    />
                    <Button
                        kind="outline"
                        label={t('receipt.void')}
                        disabled={blocked !== null}
                        onPress={() => setVoiding(true)}
                        style={styles.flex}
                    />
                </View>
            )}
            {receipt.voided === null && blocked !== null && (
                <Text variant="muted" style={styles.centre}>
                    {t(`void.blocked.${blocked}`)}
                </Text>
            )}
            {exchangeBlocked !== 'off' && exchangeBlocked !== 'voided' && (
                <Button
                    kind="outline"
                    label={t('receipt.exchange')}
                    disabled={exchangeBlocked !== null}
                    onPress={() =>
                        router.push({
                            pathname: '/refund/[id]',
                            params: { id: saleId, exchange: '1' },
                        })
                    }
                />
            )}
            {exchangeBlocked === 'currency' ||
            exchangeBlocked === 'nothing_left' ? (
                <Text variant="muted" style={styles.centre}>
                    {t(`exchange.blocked.${exchangeBlocked}`)}
                </Text>
            ) : null}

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
                    label={t(
                        canSend ? 'receipt.sendWhatsApp' : 'receipt.resend',
                    )}
                    disabled={!canSend}
                    onPress={() => void sendReceipt()}
                    style={styles.flex}
                />
            </View>
            <ErrorText message={sendError} />
            <Text variant="muted" style={styles.centre}>
                {t('receipt.later')}
            </Text>
            {voiding && (
                <VoidSheet
                    saleId={saleId}
                    receiptNumber={sale.receipt_number}
                    onClose={() => setVoiding(false)}
                />
            )}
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
    refundLine: { gap: 2, paddingVertical: spacing.xs },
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

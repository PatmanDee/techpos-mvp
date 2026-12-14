import {
    format,
    RefundRefused,
    type ExchangeRates,
    type RefundTotals,
} from '@pos/core';
import { Redirect, router, useLocalSearchParams } from 'expo-router';
import { ArrowLeft, Minus, Plus } from 'lucide-react-native';
import { useMemo, useState } from 'react';
import { Pressable, ScrollView, StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useApp } from '../../app-state';
import { useCart } from '../../cart/CartProvider';
import { maskPhone, rootOf, searchCustomers } from '../../customers/customers';
import { useCustomers } from '../../customers/useCustomers';
import { ApprovalStep } from '../../components/ApprovalStep';
import {
    PayBackCard,
    referencesMissing,
    type Given,
} from '../../components/PayBackCard';
import { Sheet } from '../../components/Sheet';
import { useRows } from '../../db/hooks';
import { useExchange } from '../../exchange/ExchangeProvider';
import { t } from '../../i18n';
import {
    nudge,
    payBack,
    planRefund,
    refundable,
    refundRates,
    walletBack,
    type PriorRefundLine,
    type WalletPart,
    type RefundSaleLine,
} from '../../refund/refund';
import { saveRefund, type RefundSourceLine } from '../../refund/save';
import { spacing, useTheme } from '../../theme';
import { cleanReference } from '../../till/payments';
import { mayApproveRefund, needsRefundApproval } from '../../till/rights';
import { REFUND_TO_WALLET } from '../../sync/connector';
import { useTill } from '../../till/TillProvider';
import {
    Button,
    Card,
    Chip,
    ErrorText,
    Field,
    IconButton,
    Text,
} from '../../ui';

/**
 * RET-02, RET-03, RET-06 (ADR 0026): a refund from a receipt. The cashier
 * picks lines and quantities (never more than sold minus refunded on any
 * till this phone has heard of), marks damaged items, then pays back with
 * the Payout kernel at the sale's stored rates; today's rate only for a
 * currency the sale did not use. Above their limit a manager approves
 * with their PIN, offline. The refund is a new record; the sale is never
 * changed (ADR 0004).
 *
 * With ?exchange=1 (RET-04, ADR 0026 part 9) the same pick and approval
 * start an exchange instead: the returned goods become a credit and the
 * cashier goes to Sell for the new items. Nothing is written until the new
 * sale is completed on Pay.
 */
type SaleRow = {
    id: string;
    receipt_number: string;
    currency: string;
    base_currency: string;
    rate: string;
    customer_id: string | null;
};

type LineRow = RefundSaleLine & {
    pack_id: string | null;
    pack_factor: string | null;
};

export default function RefundScreen() {
    const { db, session, cashier } = useApp();
    const { c } = useTheme();
    const { terms, rights, approvers } = useTill();
    const cart = useCart();
    const exchange = useExchange();
    const params = useLocalSearchParams<{ id?: string; exchange?: string }>();
    const saleId = params.id ?? '';
    const exchanging = params.exchange === '1';

    const [sale] = useRows<SaleRow>(
        db,
        'SELECT id, receipt_number, currency, base_currency, rate, customer_id FROM sales WHERE id = ?',
        [saleId],
    );
    const lines = useRows<LineRow>(
        db,
        `SELECT id, kind, name, item_id, pack_id, pack_factor, quantity, total_minor, tax_minor
         FROM sale_lines WHERE sale_id = ? ORDER BY position`,
        [saleId],
    );
    const prior = useRows<PriorRefundLine>(
        db,
        `SELECT l.sale_line_id, l.quantity FROM refund_lines l
         JOIN refunds r ON r.id = l.refund_id WHERE r.sale_id = ?`,
        [saleId],
    );
    const parts = useRows<{ currency: string; rate: string }>(
        db,
        `SELECT currency, rate FROM sale_tenders WHERE sale_id = ?
         UNION ALL SELECT currency, rate FROM sale_change_parts WHERE sale_id = ?`,
        [saleId, saleId],
    );
    // WAL-03: what the wallet paid for the sale and earlier refunds put back.
    const walletTenders = useRows<WalletPart>(
        db,
        'SELECT kind, in_sale_currency_minor FROM sale_tenders WHERE sale_id = ?',
        [saleId],
    );
    const walletPrior = useRows<WalletPart>(
        db,
        `SELECT p.kind, p.in_sale_currency_minor FROM refund_payouts p
         JOIN refunds r ON r.id = p.refund_id WHERE r.sale_id = ?`,
        [saleId],
    );
    const walletSetting = useRows<{ value: string | null }>(
        db,
        'SELECT value FROM device_settings WHERE id = ?',
        [REFUND_TO_WALLET],
    );
    const walletOn = walletSetting[0]?.value === '1';
    const customers = useCustomers();
    const [walletCustomer, setWalletCustomer] = useState<string | null>(null);
    const [customerQuery, setCustomerQuery] = useState('');
    const voids = useRows<{ id: string }>(
        db,
        'SELECT id FROM sale_voids WHERE sale_id = ? LIMIT 1',
        [saleId],
    );
    const [picks, setPicks] = useState<Record<string, string>>({});
    const [damaged, setDamaged] = useState<ReadonlySet<string>>(new Set());
    const [stage, setStage] = useState<'pick' | 'approve' | 'pay'>('pick');
    const [approvedBy, setApprovedBy] = useState<string | null>(null);
    const [given, setGiven] = useState<Given[]>([]);
    const [reason, setReason] = useState('');
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const items = useMemo(() => refundable(lines, prior), [lines, prior]);

    const plan = useMemo((): RefundTotals | null => {
        if (sale === undefined) {
            return null;
        }

        try {
            return planRefund(sale.currency, lines, prior, picks);
        } catch (e) {
            if (e instanceof RefundRefused) {
                return null;
            }

            throw e;
        }
    }, [sale, lines, prior, picks]);

    const rates = useMemo((): ExchangeRates | null => {
        if (sale === undefined) {
            return null;
        }

        try {
            return refundRates(sale, parts, terms.rates);
        } catch {
            return null;
        }
    }, [sale, parts, terms.rates]);

    const paying = useMemo(
        () =>
            plan === null || rates === null
                ? null
                : payBack(
                      plan.total,
                      rates,
                      terms.cash,
                      terms.changeRounding,
                      given,
                  ),
        [plan, rates, terms.cash, terms.changeRounding, given],
    );

    if (session === null || cashier === null) {
        return <Redirect href="/unlock" />;
    }

    const back = (): void => {
        if (router.canGoBack()) {
            router.back();
        } else {
            router.replace({
                pathname: '/receipt/[id]',
                params: { id: saleId },
            });
        }
    };

    const header = (
        <View
            style={[
                styles.header,
                { backgroundColor: c.card, borderColor: c.border },
            ]}
        >
            <IconButton label={t('common.back')} onPress={back}>
                <ArrowLeft color={c.foreground} size={22} />
            </IconButton>
            <Text variant="heading" style={styles.flex} numberOfLines={1}>
                {t(exchanging ? 'exchange.title' : 'refund.title', {
                    receipt: sale?.receipt_number ?? '',
                })}
            </Text>
        </View>
    );

    if (sale === undefined) {
        return (
            <SafeAreaView style={styles.flex}>
                {header}
                <View style={styles.centred}>
                    <Text variant="muted">{t('receipt.missing')}</Text>
                </View>
            </SafeAreaView>
        );
    }

    if (voids.length > 0 || rates === null) {
        return (
            <SafeAreaView style={styles.flex}>
                {header}
                <View style={styles.centred}>
                    <Text variant="muted">
                        {voids.length > 0
                            ? t('refund.blocked.voided')
                            : t('refund.rates')}
                    </Text>
                </View>
            </SafeAreaView>
        );
    }

    const missingReference = referencesMissing(given);
    // WAL-03: a wallet payout needs a customer: the sale's, or one chosen here.
    const needsWalletCustomer =
        sale.customer_id === null && given.some((g) => g.kind === 'wallet');
    const chosenCustomer =
        walletCustomer === null
            ? undefined
            : customers.byId.get(walletCustomer);
    const customerMatches = searchCustomers(customers.rows, customerQuery, 8);

    /** RET-04: hands the returned goods to Sell as a credit. */
    const startExchange = (approver: string | null): void => {
        if (plan === null) {
            return;
        }

        cart.clear();
        exchange.start({
            sale,
            lines: lines as RefundSourceLine[],
            plan,
            damaged: [...damaged],
            approvedBy: approver,
            reason: reason.trim() === '' ? null : reason.trim().slice(0, 255),
            parts: [...parts],
        });
        router.replace('/sell');
    };

    /**
     * WAL-03 (ADR 0032): on the way to paying back, the part the wallet
     * paid goes back to the wallet first. The cashier may still take it off;
     * the server then flags the refund (wallet_not_returned).
     */
    const enterPay = (): void => {
        if (plan !== null && walletOn && given.length === 0) {
            const back = walletBack(plan.total, walletTenders, walletPrior);

            if (back.minor > 0) {
                setGiven([
                    {
                        kind: 'wallet',
                        method: null,
                        amount: back,
                        paymentMethodId: null,
                        reference: '',
                        needsReference: false,
                        label: t('refund.wallet'),
                    },
                ]);
            }
        }

        setStage('pay');
    };

    const toPay = (): void => {
        if (plan === null) {
            return;
        }

        const approve = needsRefundApproval(
            rights,
            plan.total,
            sale.rate,
            sale.base_currency,
        );

        if (approve) {
            setStage('approve');
        } else if (exchanging) {
            startExchange(null);
        } else {
            enterPay();
        }
    };

    const complete = async (): Promise<void> => {
        if (
            plan === null ||
            paying === null ||
            paying.rounding === null ||
            missingReference ||
            (needsWalletCustomer && walletCustomer === null)
        ) {
            return;
        }

        setSaving(true);
        setError(null);

        try {
            await saveRefund(db, session, cashier.membershipId, {
                sale,
                lines: lines as RefundSourceLine[],
                plan,
                damaged,
                payouts: paying.parts.map((part, i) => ({
                    part,
                    paymentMethodId: given[i]?.paymentMethodId ?? null,
                    reference: cleanReference(given[i]?.reference),
                })),
                rounding: paying.rounding,
                approvedBy,
                reason:
                    reason.trim() === '' ? null : reason.trim().slice(0, 255),
                customerId: needsWalletCustomer ? walletCustomer : null,
            });
            router.replace({
                pathname: '/receipt/[id]',
                params: { id: saleId },
            });
        } catch (e) {
            setSaving(false);
            setError(
                t('common.error', {
                    message: e instanceof Error ? e.message : String(e),
                }),
            );
        }
    };

    if (stage === 'approve' && plan !== null) {
        return (
            <SafeAreaView style={styles.flex}>
                {header}
                <Sheet
                    visible
                    title={t('approve.title')}
                    onClose={() => setStage('pick')}
                >
                    <ApprovalStep
                        reason={t(
                            exchanging
                                ? 'exchange.approval'
                                : 'refund.approval',
                            { amount: format(plan.total) },
                        )}
                        approvers={approvers.filter((a) =>
                            mayApproveRefund(
                                a.rights,
                                plan.total,
                                sale.rate,
                                sale.base_currency,
                            ),
                        )}
                        onApproved={(id) => {
                            setApprovedBy(id);

                            if (exchanging) {
                                startExchange(id);
                            } else {
                                enterPay();
                            }
                        }}
                        onCancel={() => setStage('pick')}
                    />
                </Sheet>
            </SafeAreaView>
        );
    }

    if (stage === 'pay' && plan !== null && paying !== null) {
        return (
            <SafeAreaView style={styles.flex}>
                {header}
                <ScrollView contentContainerStyle={styles.screen}>
                    <Card style={styles.gap}>
                        <View style={styles.amountRow}>
                            <Text variant="muted" style={styles.flex}>
                                {t('refund.total')}
                            </Text>
                            <Text variant="heading">{format(plan.total)}</Text>
                        </View>
                        <View style={styles.amountRow}>
                            <Text variant="muted" style={styles.flex}>
                                {paying.rounding === null
                                    ? t('refund.owed')
                                    : t('refund.done')}
                            </Text>
                            <Text variant="label">
                                {format(paying.outstanding)}
                            </Text>
                        </View>
                    </Card>

                    <PayBackCard
                        saleCurrency={sale.currency}
                        rates={rates}
                        usedCurrencies={parts.map((p) => p.currency)}
                        paying={paying}
                        given={given}
                        onChange={setGiven}
                    />

                    {needsWalletCustomer && (
                        <Card style={styles.gap}>
                            <Text variant="label">
                                {t('refund.walletCustomer')}
                            </Text>
                            {chosenCustomer === undefined ? (
                                <>
                                    <Field
                                        label={t('customers.search')}
                                        value={customerQuery}
                                        onChangeText={setCustomerQuery}
                                    />
                                    {customerMatches.map((row) => (
                                        <Pressable
                                            key={row.id}
                                            accessibilityRole="button"
                                            onPress={() =>
                                                setWalletCustomer(
                                                    rootOf(row, customers.rows)
                                                        .id,
                                                )
                                            }
                                            style={[
                                                styles.line,
                                                { borderColor: c.border },
                                            ]}
                                        >
                                            <Text>{row.name}</Text>
                                            <Text variant="muted">
                                                {maskPhone(row.phone)}
                                            </Text>
                                        </Pressable>
                                    ))}
                                </>
                            ) : (
                                <View style={styles.amountRow}>
                                    <Text style={styles.flex}>
                                        {chosenCustomer.name}
                                    </Text>
                                    <Button
                                        kind="text"
                                        label={t('refund.walletCustomerChange')}
                                        onPress={() => setWalletCustomer(null)}
                                    />
                                </View>
                            )}
                        </Card>
                    )}

                    <Field
                        label={t('refund.reason')}
                        value={reason}
                        onChangeText={setReason}
                        maxLength={255}
                    />
                    <ErrorText message={error} />
                    <Button
                        label={t('refund.complete')}
                        disabled={
                            saving ||
                            paying.rounding === null ||
                            paying.problem !== null ||
                            missingReference ||
                            (needsWalletCustomer && walletCustomer === null)
                        }
                        onPress={() => void complete()}
                    />
                </ScrollView>
            </SafeAreaView>
        );
    }

    const nothingLeft = items.every((item) => item.left === '0');

    return (
        <SafeAreaView style={styles.flex}>
            {header}
            <ScrollView contentContainerStyle={styles.screen}>
                <Card style={styles.gap}>
                    <Text variant="small" style={styles.caps}>
                        {t(exchanging ? 'exchange.pick' : 'refund.pick')}
                    </Text>
                    {nothingLeft && (
                        <Text variant="muted">{t('refund.none')}</Text>
                    )}
                    {items.map((item) => {
                        const picked = picks[item.id] ?? '0';
                        const isDamaged = damaged.has(item.id);
                        const set = (quantity: string): void =>
                            setPicks((all) => ({
                                ...all,
                                [item.id]: quantity,
                            }));

                        return (
                            <View
                                key={item.id}
                                style={[styles.line, { borderColor: c.border }]}
                            >
                                <Text variant="label">{item.name}</Text>
                                <Text variant="muted">
                                    {t('refund.left', {
                                        left: item.left,
                                        sold: item.sold,
                                    })}
                                </Text>
                                {item.left !== '0' && (
                                    <View style={styles.stepper}>
                                        <IconButton
                                            label={t('refund.less')}
                                            onPress={() =>
                                                set(
                                                    nudge(
                                                        picked,
                                                        item.left,
                                                        -1,
                                                    ),
                                                )
                                            }
                                        >
                                            <Minus
                                                color={c.foreground}
                                                size={20}
                                            />
                                        </IconButton>
                                        <Text
                                            variant="heading"
                                            style={styles.count}
                                        >
                                            {picked}
                                        </Text>
                                        <IconButton
                                            label={t('refund.more')}
                                            onPress={() =>
                                                set(nudge(picked, item.left, 1))
                                            }
                                        >
                                            <Plus
                                                color={c.foreground}
                                                size={20}
                                            />
                                        </IconButton>
                                        <View style={styles.flex} />
                                        <Chip
                                            label={t('refund.damaged')}
                                            selected={isDamaged}
                                            onPress={() =>
                                                setDamaged((all) => {
                                                    const next = new Set(all);

                                                    if (isDamaged) {
                                                        next.delete(item.id);
                                                    } else {
                                                        next.add(item.id);
                                                    }

                                                    return next;
                                                })
                                            }
                                        />
                                    </View>
                                )}
                            </View>
                        );
                    })}
                    <Text variant="muted">{t('refund.damagedHint')}</Text>
                    {lines.some(
                        (l) =>
                            l.kind === 'surcharge' ||
                            l.kind === 'method_discount',
                    ) && <Text variant="muted">{t('refund.adjustments')}</Text>}
                </Card>
                <Card style={styles.gap}>
                    <View style={styles.amountRow}>
                        <Text variant="muted" style={styles.flex}>
                            {t('refund.total')}
                        </Text>
                        <Text variant="heading">
                            {plan === null ? '—' : format(plan.total)}
                        </Text>
                    </View>
                </Card>
                {exchanging && (
                    <Field
                        label={t('refund.reason')}
                        value={reason}
                        onChangeText={setReason}
                        maxLength={255}
                    />
                )}
                {exchanging && cart.lines.length > 0 && (
                    <Text variant="muted">{t('exchange.clearsCart')}</Text>
                )}
                <Button
                    label={
                        plan === null
                            ? t(
                                  exchanging
                                      ? 'receipt.exchange'
                                      : 'refund.payBack',
                              )
                            : t(exchanging ? 'exchange.next' : 'refund.next', {
                                  amount: format(plan.total),
                              })
                    }
                    disabled={plan === null}
                    onPress={toPay}
                />
            </ScrollView>
        </SafeAreaView>
    );
}

const styles = StyleSheet.create({
    flex: { flex: 1 },
    header: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: spacing.sm,
        paddingHorizontal: spacing.sm,
        minHeight: 56,
        borderBottomWidth: StyleSheet.hairlineWidth,
    },
    centred: {
        flex: 1,
        alignItems: 'center',
        justifyContent: 'center',
        padding: spacing.xl,
    },
    screen: {
        padding: spacing.md,
        gap: spacing.md,
        maxWidth: 560,
        width: '100%',
        alignSelf: 'center',
    },
    gap: { gap: spacing.sm },
    caps: { textTransform: 'uppercase' },
    line: {
        gap: 2,
        paddingVertical: spacing.sm,
        borderBottomWidth: StyleSheet.hairlineWidth,
    },
    stepper: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: spacing.xs,
        flexWrap: 'wrap',
    },
    count: { minWidth: 40, textAlign: 'center' },
    amountRow: {
        flexDirection: 'row',
        alignItems: 'baseline',
        gap: spacing.sm,
    },
    chips: { flexDirection: 'row', flexWrap: 'wrap', gap: spacing.xs },
});

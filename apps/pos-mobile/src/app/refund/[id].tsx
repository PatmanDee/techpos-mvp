import {
    format,
    RefundRefused,
    type ExchangeRates,
    type Money,
    type PayoutKind,
    type RefundTotals,
} from '@pos/core';
import { Redirect, router, useLocalSearchParams } from 'expo-router';
import { ArrowLeft, Minus, Plus } from 'lucide-react-native';
import { useMemo, useState } from 'react';
import { ScrollView, StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { parseAmount } from '../../amount';
import { useApp } from '../../app-state';
import { ApprovalStep } from '../../components/ApprovalStep';
import { Sheet } from '../../components/Sheet';
import { useRows } from '../../db/hooks';
import { t } from '../../i18n';
import { plainRate } from '../../receipt/receipt';
import {
    nudge,
    payBack,
    planRefund,
    refundable,
    refundRates,
    type PayBackStep,
    type PriorRefundLine,
    type RefundSaleLine,
} from '../../refund/refund';
import { saveRefund, type RefundSourceLine } from '../../refund/save';
import { REFUND_TO_WALLET } from '../../sync/connector';
import { spacing, useTheme } from '../../theme';
import {
    cleanReference,
    methodName,
    referenceLabel,
    referenceRequired,
    tillMethods,
    type PaymentMethodRow,
    type TillMethod,
} from '../../till/payments';
import { mayApproveRefund, needsRefundApproval } from '../../till/rights';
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
 */
type SaleRow = {
    id: string;
    receipt_number: string;
    currency: string;
    base_currency: string;
    rate: string;
};

type LineRow = RefundSaleLine & {
    pack_id: string | null;
    pack_factor: string | null;
};

/** A payout the cashier added: the kernel's step plus what is stored with it. */
type Given = PayBackStep & {
    paymentMethodId: string | null;
    reference: string;
    needsReference: boolean;
    label: string;
};

/** A way to pay back: cash, the customer's wallet or an electronic method. */
type Way = { id: string; kind: PayoutKind; method: TillMethod | null };

export default function RefundScreen() {
    const { db, session, cashier } = useApp();
    const { c } = useTheme();
    const { terms, currencies, rights, approvers } = useTill();
    const params = useLocalSearchParams<{ id?: string }>();
    const saleId = params.id ?? '';

    const [sale] = useRows<SaleRow>(
        db,
        'SELECT id, receipt_number, currency, base_currency, rate FROM sales WHERE id = ?',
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
    const voids = useRows<{ id: string }>(
        db,
        'SELECT id FROM sale_voids WHERE sale_id = ? LIMIT 1',
        [saleId],
    );
    const methodRows = useRows<PaymentMethodRow>(
        db,
        'SELECT id, key, name, enabled, currencies, needs_reference, position FROM payment_methods',
    );
    const walletRows = useRows<{ value: string | null }>(
        db,
        'SELECT value FROM device_settings WHERE id = ?',
        [REFUND_TO_WALLET],
    );
    const walletOn = walletRows[0]?.value === '1';

    const [picks, setPicks] = useState<Record<string, string>>({});
    const [damaged, setDamaged] = useState<ReadonlySet<string>>(new Set());
    const [stage, setStage] = useState<'pick' | 'approve' | 'pay'>('pick');
    const [approvedBy, setApprovedBy] = useState<string | null>(null);
    const [given, setGiven] = useState<Given[]>([]);
    const [currency, setCurrency] = useState<string | null>(null);
    const [wayId, setWayId] = useState<string>('cash');
    const [amountText, setAmountText] = useState('');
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
                {t('refund.title', { receipt: sale?.receipt_number ?? '' })}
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

    // Currencies to pay back in: the till's and every one the sale used.
    const payCurrencies = [
        ...new Set([
            sale.currency,
            ...parts.map((p) => p.currency),
            ...currencies,
        ]),
    ].filter((code) => rates.supports(code));
    const chosenCurrency =
        currency !== null && payCurrencies.includes(currency)
            ? currency
            : sale.currency;
    const methods = tillMethods(methodRows, payCurrencies).filter(
        (m) => m.kind === 'electronic',
    );
    const ways: Way[] = [
        ...(terms.cash[chosenCurrency] === undefined
            ? []
            : [{ id: 'cash', kind: 'cash' as const, method: null }]),
        ...methods
            .filter((m) => m.currencies.includes(chosenCurrency))
            .map((m) => ({ id: m.id, kind: 'electronic' as const, method: m })),
        ...(walletOn
            ? [{ id: 'wallet', kind: 'wallet' as const, method: null }]
            : []),
    ];
    const way = ways.find((w) => w.id === wayId) ?? ways[0] ?? null;
    const wayLabel = (w: Way): string =>
        w.kind === 'cash'
            ? t('refund.cash')
            : w.kind === 'wallet'
              ? t('refund.wallet')
              : methodName(w.method?.key ?? null, w.method?.name ?? null);

    const suggested =
        paying === null || way === null
            ? null
            : paying.suggestFor(way.kind, chosenCurrency);
    const typed =
        amountText.trim() === ''
            ? null
            : parseAmount(amountText, chosenCurrency);
    const amount: Money | null = typed ?? suggested;
    const missingReference = given.some(
        (g) => g.needsReference && cleanReference(g.reference) === null,
    );

    const give = (): void => {
        if (way === null || amount === null || amount.minor <= 0) {
            return;
        }

        setGiven((list) => [
            ...list,
            {
                kind: way.kind,
                method:
                    way.kind === 'cash'
                        ? 'cash'
                        : way.kind === 'wallet'
                          ? null
                          : (way.method?.key ?? 'custom'),
                amount,
                paymentMethodId: way.method?.id ?? null,
                reference: '',
                needsReference:
                    way.method !== null && referenceRequired(way.method),
                label: wayLabel(way),
            },
        ]);
        setAmountText('');
    };

    const toPay = (): void => {
        if (plan === null) {
            return;
        }

        setStage(
            needsRefundApproval(
                rights,
                plan.total,
                sale.rate,
                sale.base_currency,
            )
                ? 'approve'
                : 'pay',
        );
    };

    const complete = async (): Promise<void> => {
        if (
            plan === null ||
            paying === null ||
            paying.rounding === null ||
            missingReference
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
                        reason={t('refund.approval', {
                            amount: format(plan.total),
                        })}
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
                            setStage('pay');
                        }}
                        onCancel={() => setStage('pick')}
                    />
                </Sheet>
            </SafeAreaView>
        );
    }

    if (stage === 'pay' && plan !== null && paying !== null) {
        const rateNote =
            chosenCurrency === rates.base
                ? null
                : t(
                      parts.some((p) => p.currency === chosenCurrency) ||
                          chosenCurrency === sale.currency
                          ? 'refund.rate'
                          : 'refund.todayRate',
                      {
                          base: rates.base,
                          rate: plainRate(rates.rateText(chosenCurrency)),
                          currency: chosenCurrency,
                      },
                  );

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

                    {given.map((g, i) => (
                        <Card key={i} style={styles.gap}>
                            <View style={styles.amountRow}>
                                <Text variant="label" style={styles.flex}>
                                    {`${g.label} ${format(g.amount)}`}
                                </Text>
                                <Button
                                    kind="text"
                                    label={t('refund.remove')}
                                    onPress={() =>
                                        setGiven((list) =>
                                            list.filter((_, j) => j !== i),
                                        )
                                    }
                                />
                            </View>
                            {g.needsReference && (
                                <Field
                                    label={referenceLabel(
                                        g.method === 'custom' ? null : g.method,
                                    )}
                                    value={g.reference}
                                    onChangeText={(text) =>
                                        setGiven((list) =>
                                            list.map((item, j) =>
                                                j === i
                                                    ? {
                                                          ...item,
                                                          reference: text,
                                                      }
                                                    : item,
                                            ),
                                        )
                                    }
                                    maxLength={64}
                                />
                            )}
                        </Card>
                    ))}

                    {paying.rounding === null && (
                        <Card style={styles.gap}>
                            <Text variant="label">{t('refund.payBack')}</Text>
                            <View style={styles.chips}>
                                {payCurrencies.map((code) => (
                                    <Chip
                                        key={code}
                                        label={code}
                                        selected={code === chosenCurrency}
                                        onPress={() => {
                                            setCurrency(code);
                                            setAmountText('');
                                        }}
                                    />
                                ))}
                            </View>
                            {rateNote !== null && (
                                <Text variant="muted">{rateNote}</Text>
                            )}
                            <View style={styles.chips}>
                                {ways.map((w) => (
                                    <Chip
                                        key={w.id}
                                        label={wayLabel(w)}
                                        selected={w.id === way?.id}
                                        onPress={() => {
                                            setWayId(w.id);
                                            setAmountText('');
                                        }}
                                    />
                                ))}
                            </View>
                            <Field
                                label={chosenCurrency}
                                value={amountText}
                                onChangeText={setAmountText}
                                placeholder={
                                    suggested === null
                                        ? undefined
                                        : format(suggested)
                                }
                                keyboardType="decimal-pad"
                            />
                            <Button
                                label={t('refund.give', {
                                    amount:
                                        amount === null ? '' : format(amount),
                                })}
                                disabled={
                                    way === null ||
                                    amount === null ||
                                    amount.minor <= 0
                                }
                                onPress={give}
                            />
                            <ErrorText message={paying.problem} />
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
                            missingReference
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
                        {t('refund.pick')}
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
                <Button
                    label={
                        plan === null
                            ? t('refund.payBack')
                            : t('refund.next', { amount: format(plan.total) })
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

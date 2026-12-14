import {
    format,
    type ExchangeRates,
    type Money,
    type PayoutKind,
} from '@pos/core';
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { parseAmount } from '../amount';
import { useApp } from '../app-state';
import { useRows } from '../db/hooks';
import { t } from '../i18n';
import { plainRate } from '../receipt/receipt';
import type { PayBackState, PayBackStep } from '../refund/refund';
import { REFUND_TO_WALLET } from '../sync/connector';
import { spacing } from '../theme';
import {
    cleanReference,
    methodName,
    referenceLabel,
    referenceRequired,
    tillMethods,
    type PaymentMethodRow,
    type TillMethod,
} from '../till/payments';
import { useTill } from '../till/TillProvider';
import { Button, Card, Chip, ErrorText, Field, Text } from '../ui';

/**
 * RET-02, RET-03 (ADR 0026): paying money back to a customer at a sale's
 * stored rates, for a refund (the refund screen) or the rest of an exchange
 * (Pay, RET-04). The payouts the cashier adds are listed with Remove and,
 * where the method asks for one, their reference; then currency and way
 * chips, an amount pre-filled with the kernel's suggestion, and Give. The
 * parent replays them through payBack and passes the state back in.
 */

/** A payout the cashier added: the kernel's step plus what is stored with it. */
export type Given = PayBackStep & {
    paymentMethodId: string | null;
    reference: string;
    needsReference: boolean;
    label: string;
};

/** A way to pay back: cash, the customer's wallet or an electronic method. */
type Way = { id: string; kind: PayoutKind; method: TillMethod | null };

/** Whether every payout that needs a reference has one. */
export function referencesMissing(given: readonly Given[]): boolean {
    return given.some(
        (g) => g.needsReference && cleanReference(g.reference) === null,
    );
}

export function PayBackCard({
    saleCurrency,
    rates,
    usedCurrencies,
    paying,
    given,
    onChange,
}: {
    saleCurrency: string;
    /** The sale's stored rates, today's only for a currency it did not use. */
    rates: ExchangeRates;
    /** Currencies the sale itself used: their rate is the stored one. */
    usedCurrencies: readonly string[];
    paying: PayBackState;
    given: readonly Given[];
    onChange: (given: Given[]) => void;
}) {
    const { db } = useApp();
    const { terms, currencies } = useTill();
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

    const [currency, setCurrency] = useState<string | null>(null);
    const [wayId, setWayId] = useState<string>('cash');
    const [amountText, setAmountText] = useState('');

    // Currencies to pay back in: the till's and every one the sale used.
    const payCurrencies = [
        ...new Set([saleCurrency, ...usedCurrencies, ...currencies]),
    ].filter((code) => rates.supports(code));
    const chosenCurrency =
        currency !== null && payCurrencies.includes(currency)
            ? currency
            : saleCurrency;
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
        way === null ? null : paying.suggestFor(way.kind, chosenCurrency);
    const typed =
        amountText.trim() === ''
            ? null
            : parseAmount(amountText, chosenCurrency);
    const amount: Money | null = typed ?? suggested;
    const rateNote =
        chosenCurrency === rates.base
            ? null
            : t(
                  usedCurrencies.includes(chosenCurrency) ||
                      chosenCurrency === saleCurrency
                      ? 'refund.rate'
                      : 'refund.todayRate',
                  {
                      base: rates.base,
                      rate: plainRate(rates.rateText(chosenCurrency)),
                      currency: chosenCurrency,
                  },
              );

    const give = (): void => {
        if (way === null || amount === null || amount.minor <= 0) {
            return;
        }

        onChange([
            ...given,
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

    return (
        <>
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
                                onChange(given.filter((_, j) => j !== i))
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
                                onChange(
                                    given.map((item, j) =>
                                        j === i
                                            ? { ...item, reference: text }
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
                            suggested === null ? undefined : format(suggested)
                        }
                        keyboardType="decimal-pad"
                    />
                    <Button
                        label={t('refund.give', {
                            amount: amount === null ? '' : format(amount),
                        })}
                        disabled={
                            way === null || amount === null || amount.minor <= 0
                        }
                        onPress={give}
                    />
                    <ErrorText message={paying.problem} />
                </Card>
            )}
        </>
    );
}

const styles = StyleSheet.create({
    gap: { gap: spacing.sm },
    amountRow: {
        flexDirection: 'row',
        alignItems: 'baseline',
        gap: spacing.sm,
    },
    chips: { flexDirection: 'row', flexWrap: 'wrap', gap: spacing.xs },
    flex: { flex: 1 },
});

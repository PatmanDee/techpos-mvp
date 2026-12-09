import { format, type CompletedSettlement, type Money } from '@pos/core';
import { Redirect, router } from 'expo-router';
import { CircleCheck } from 'lucide-react-native';
import { useMemo, useState } from 'react';
import { ScrollView, StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { parseAmount } from '../amount';
import { useApp } from '../app-state';
import { useCart } from '../cart/CartProvider';
import { recordMetric } from '../db/database';
import { t } from '../i18n';
import { newSettlement, saveSale } from '../sale';
import { spacing, useTheme } from '../theme';
import { useTill } from '../till/TillProvider';
import { Button, Card, Chip, ErrorText, Field, Row, Text } from '../ui';

/**
 * Still the spike's cash payment (ADR 0013) until slice 2 brings quick
 * cash, methods and split change (ADR 0025 section 6). It now charges the
 * real cart, with the synced rates, cash rules and tax. One local write
 * transaction per sale, uploaded as one batch.
 */
export default function Pay() {
    const { db, session, cashier } = useApp();
    const { c } = useTheme();
    const { terms, currencies } = useTill();
    const cart = useCart();
    const [tenders, setTenders] = useState<Money[]>([]);
    const [tenderText, setTenderText] = useState('');
    const [tenderCurrency, setTenderCurrency] = useState(terms.currency);
    const [changeCurrency, setChangeCurrency] = useState(terms.currency);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [done, setDone] = useState<{
        receipt: string;
        change: Money | null;
    } | null>(null);

    const total = cart.totals?.total ?? null;

    /** Replays the tenders into a settlement: what is left, and the change. */
    const state = useMemo(() => {
        if (total === null) {
            return null;
        }

        try {
            const settlement = newSettlement(total, terms);

            for (const tender of tenders) {
                settlement.pay('cash', 'cash', tender);
            }

            const remaining = settlement.remaining();
            const changeDue = settlement.changeDue();
            let completed: CompletedSettlement | null = null;
            let change: Money | null = null;

            if (remaining.minor === 0) {
                if (changeDue.minor > 0) {
                    change = settlement.suggestChange(changeCurrency);
                    settlement.giveChange('cash', change);
                }

                completed = settlement.complete();
            }

            return {
                remaining,
                changeDue,
                change,
                completed,
                problem: null as string | null,
            };
        } catch (e) {
            return {
                remaining: null,
                changeDue: null,
                change: null,
                completed: null,
                problem: e instanceof Error ? e.message : String(e),
            };
        }
    }, [total, terms, tenders, changeCurrency]);

    if (session === null || cashier === null) {
        return <Redirect href="/unlock" />;
    }

    if (done !== null) {
        return (
            <SafeAreaView style={styles.safe}>
                <View style={styles.done}>
                    <CircleCheck color={c.success} size={72} />
                    <Text variant="title">{t('pay.done')}</Text>
                    <Text variant="muted">
                        {t('pay.receipt', { receipt: done.receipt })}
                    </Text>
                    {done.change !== null && (
                        <>
                            <Text variant="label">{t('pay.change')}</Text>
                            <Text variant="display">{format(done.change)}</Text>
                        </>
                    )}
                    <Button
                        label={t('pay.newSale')}
                        style={styles.wide}
                        onPress={() => router.replace('/sell')}
                    />
                </View>
            </SafeAreaView>
        );
    }

    if (total === null) {
        return <Redirect href="/sell" />;
    }

    const addTender = (): void => {
        const amount = parseAmount(tenderText, tenderCurrency);

        if (amount === null || amount.minor <= 0) {
            return;
        }

        setTenders([...tenders, amount]);
        setTenderText('');
    };

    const complete = async (): Promise<void> => {
        if (state?.completed == null) {
            return;
        }

        setSaving(true);
        setError(null);

        try {
            const { receiptNumber, ms } = await saveSale(
                db,
                session,
                cashier.membershipId,
                cart.lines.map((line) => ({
                    itemId: line.variantId,
                    name: line.name,
                    unitPrice: line.unitPrice,
                    quantity: line.quantity,
                    taxCategory: line.taxCategory,
                })),
                state.completed,
                terms,
            );
            await recordMetric(db, 'sale_write_ms', ms, {
                receiptNumber,
                lines: cart.lines.length,
                tenders: tenders.length,
            });
            cart.clear();
            setDone({ receipt: receiptNumber, change: state.change });
        } catch (e) {
            setError(
                t('common.error', {
                    message: e instanceof Error ? e.message : String(e),
                }),
            );
        } finally {
            setSaving(false);
        }
    };

    return (
        <SafeAreaView style={styles.safe}>
            <ScrollView
                contentContainerStyle={styles.screen}
                keyboardShouldPersistTaps="handled"
            >
                <Card>
                    <Text variant="muted">{t('pay.due')}</Text>
                    <Text variant="display">{format(total)}</Text>
                </Card>

                <Card>
                    <Row>
                        {currencies.map((code) => (
                            <Chip
                                key={code}
                                label={code}
                                selected={code === tenderCurrency}
                                onPress={() => setTenderCurrency(code)}
                            />
                        ))}
                    </Row>
                    <Field
                        label={`${t('pay.tender')} (${tenderCurrency})`}
                        value={tenderText}
                        onChangeText={setTenderText}
                        keyboardType="decimal-pad"
                    />
                    <Button
                        kind="outline"
                        label={t('pay.addTender')}
                        onPress={addTender}
                        disabled={state?.remaining?.minor === 0}
                    />
                    {tenders.map((tender, i) => (
                        <Text key={i}>
                            {tender.currency === terms.currency
                                ? format(tender)
                                : `${format(tender)} = ${format(terms.rates.convert(tender, terms.currency))}`}
                        </Text>
                    ))}
                    {state?.remaining != null && state.remaining.minor > 0 && (
                        <Text variant="heading">{`${t('pay.remaining')}: ${format(state.remaining)}`}</Text>
                    )}
                </Card>

                {state?.changeDue != null && state.changeDue.minor > 0 && (
                    <Card>
                        <Text variant="heading">{`${t('pay.changeDue')}: ${format(state.changeDue)}`}</Text>
                        <Text variant="muted">{t('pay.changeIn')}</Text>
                        <Row>
                            {currencies.map((code) => (
                                <Chip
                                    key={code}
                                    label={code}
                                    selected={code === changeCurrency}
                                    onPress={() => setChangeCurrency(code)}
                                />
                            ))}
                        </Row>
                        {state.change !== null && (
                            <Text variant="display">
                                {format(state.change)}
                            </Text>
                        )}
                    </Card>
                )}

                <ErrorText message={state?.problem ?? error} />
                <Button
                    label={t('pay.complete')}
                    onPress={() => void complete()}
                    disabled={saving || state?.completed == null}
                />
                <Button
                    kind="text"
                    label={t('common.back')}
                    onPress={() => router.back()}
                />
            </ScrollView>
        </SafeAreaView>
    );
}

const styles = StyleSheet.create({
    safe: { flex: 1 },
    screen: {
        padding: spacing.lg,
        gap: spacing.md,
        maxWidth: 640,
        width: '100%',
        alignSelf: 'center',
    },
    done: {
        flex: 1,
        alignItems: 'center',
        justifyContent: 'center',
        gap: spacing.md,
        padding: spacing.xl,
    },
    wide: { alignSelf: 'stretch', maxWidth: 420, width: '100%' },
});

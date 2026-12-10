import { format, money } from '@pos/core';
import { Redirect, router, useLocalSearchParams } from 'expo-router';
import { CircleCheck } from 'lucide-react-native';
import { ScrollView, StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useApp } from '../app-state';
import { MethodIcon } from '../components/MethodIcon';
import { useRows } from '../db/hooks';
import { t } from '../i18n';
import { spacing, useTheme } from '../theme';
import { methodName } from '../till/payments';
import { Button, Card, Text } from '../ui';

/**
 * Done (RCP-04, ADR 0025 section 6): a large tick, the receipt number, the
 * change to give in large type, and what was tendered with its rate. Read
 * back from the local database, so it shows exactly what was saved.
 * Print (RCP-01) and Send (RCP-02) come with their stages.
 */
type SaleRow = {
    receipt_number: string;
    currency: string;
    base_currency: string;
    total_minor: number;
};

type TenderRow = {
    method: string;
    payment_method_id: string | null;
    method_name: string | null;
    currency: string;
    amount_minor: number;
    rate: string;
};

type ChangeRow = { currency: string; amount_minor: number };

export default function Done() {
    const { db, session } = useApp();
    const { c } = useTheme();
    const params = useLocalSearchParams<{ saleId?: string }>();
    const saleId = params.saleId ?? '';

    const [sale] = useRows<SaleRow>(
        db,
        'SELECT receipt_number, currency, base_currency, total_minor FROM sales WHERE id = ?',
        [saleId],
    );
    const tenders = useRows<TenderRow>(
        db,
        `SELECT t.method, t.payment_method_id, m.name AS method_name, t.currency, t.amount_minor, t.rate
         FROM sale_tenders t LEFT JOIN payment_methods m ON m.id = t.payment_method_id
         WHERE t.sale_id = ? ORDER BY t.position`,
        [saleId],
    );
    const change = useRows<ChangeRow>(
        db,
        'SELECT currency, amount_minor FROM sale_change_parts WHERE sale_id = ? ORDER BY position',
        [saleId],
    );

    if (session === null) {
        return <Redirect href="/unlock" />;
    }

    const newSale = (): void => router.replace('/sell');

    return (
        <SafeAreaView style={styles.safe}>
            <ScrollView contentContainerStyle={styles.screen}>
                {sale !== undefined && (
                    <>
                        <View style={styles.top}>
                            <CircleCheck color={c.success} size={80} />
                            <Text variant="title">{t('done.title')}</Text>
                            <Text variant="muted">
                                {t('done.receipt', {
                                    receipt: sale.receipt_number,
                                })}
                            </Text>
                        </View>

                        <Card style={styles.centre}>
                            <Text variant="muted">{t('done.change')}</Text>
                            {change.length === 0 ? (
                                <Text variant="display">
                                    {t('done.noChange')}
                                </Text>
                            ) : (
                                change.map((part, i) => (
                                    <Text key={i} variant="display">
                                        {format(
                                            money(
                                                part.currency,
                                                part.amount_minor,
                                            ),
                                        )}
                                    </Text>
                                ))
                            )}
                        </Card>

                        <Card>
                            <Text variant="muted">{t('done.paidWith')}</Text>
                            {tenders.map((tender, i) => (
                                <View key={i} style={styles.line}>
                                    <MethodIcon
                                        methodKey={tender.method}
                                        color={c.mutedForeground}
                                    />
                                    <View style={styles.flex}>
                                        <Text variant="label">
                                            {`${methodName(
                                                tender.method === 'custom'
                                                    ? null
                                                    : tender.method,
                                                tender.method_name,
                                            )} · ${format(money(tender.currency, tender.amount_minor))}`}
                                        </Text>
                                        {tender.currency !==
                                            sale.base_currency && (
                                            <Text variant="muted">
                                                {t('done.rate', {
                                                    base: sale.base_currency,
                                                    rate: plainRate(
                                                        tender.rate,
                                                    ),
                                                    currency: tender.currency,
                                                })}
                                            </Text>
                                        )}
                                    </View>
                                </View>
                            ))}
                        </Card>
                    </>
                )}

                <Button label={t('done.newSale')} onPress={newSale} />
                <View style={styles.later}>
                    <Button
                        kind="outline"
                        label={t('done.print')}
                        disabled
                        onPress={() => undefined}
                        style={styles.flex}
                    />
                    <Button
                        kind="outline"
                        label={t('done.send')}
                        disabled
                        onPress={() => undefined}
                        style={styles.flex}
                    />
                </View>
                <Text variant="muted" style={styles.centreText}>
                    {t('done.comingSoon')}
                </Text>
            </ScrollView>
        </SafeAreaView>
    );
}

/** "26.500000" -> "26.5": a stored rate as people read it. */
function plainRate(rate: string): string {
    return rate.includes('.') ? rate.replace(/\.?0+$/, '') : rate;
}

const styles = StyleSheet.create({
    safe: { flex: 1 },
    screen: {
        padding: spacing.lg,
        gap: spacing.md,
        maxWidth: 560,
        width: '100%',
        alignSelf: 'center',
        flexGrow: 1,
        justifyContent: 'center',
    },
    top: { alignItems: 'center', gap: spacing.sm },
    centre: { alignItems: 'center' },
    centreText: { textAlign: 'center' },
    line: { flexDirection: 'row', alignItems: 'center', gap: spacing.md },
    flex: { flex: 1 },
    later: { flexDirection: 'row', gap: spacing.sm },
});

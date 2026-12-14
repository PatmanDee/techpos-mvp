import { useState } from 'react';
import { Pressable, StyleSheet, View } from 'react-native';
import type { CustomerRow } from '../customers/customers';
import { t } from '../i18n';
import { spacing, useTheme } from '../theme';
import { Button, Card, Field, Text } from '../ui';
import { walletCustomerChoices } from '../wallet/picker';

/**
 * WAL-03 (ADR 0032 part 3, ADR 0025 slice 15): "Whose store credit?" on a
 * refund to the wallet when the sale had no customer. Search, choose one,
 * or change the choice. The search is walletCustomerChoices.
 */
export function WalletCustomerPicker({
    rows,
    chosen,
    onChoose,
}: {
    rows: readonly CustomerRow[];
    /** The chosen customer, or undefined while none is. */
    chosen: CustomerRow | undefined;
    onChoose: (customerId: string | null) => void;
}) {
    const { c } = useTheme();
    const [query, setQuery] = useState('');

    return (
        <Card style={styles.gap}>
            <Text variant="label">{t('refund.walletCustomer')}</Text>
            {chosen === undefined ? (
                <>
                    <Field
                        label={t('customers.search')}
                        value={query}
                        onChangeText={setQuery}
                    />
                    {walletCustomerChoices(rows, query).map((choice) => (
                        <Pressable
                            key={choice.id}
                            accessibilityRole="button"
                            onPress={() => onChoose(choice.id)}
                            style={[styles.line, { borderColor: c.border }]}
                        >
                            <Text>{choice.name}</Text>
                            <Text variant="muted">{choice.phone}</Text>
                        </Pressable>
                    ))}
                </>
            ) : (
                <View style={styles.row}>
                    <Text style={styles.flex}>{chosen.name}</Text>
                    <Button
                        kind="text"
                        label={t('refund.walletCustomerChange')}
                        onPress={() => onChoose(null)}
                    />
                </View>
            )}
        </Card>
    );
}

const styles = StyleSheet.create({
    gap: { gap: spacing.sm },
    flex: { flex: 1 },
    line: {
        gap: 2,
        paddingVertical: spacing.sm,
        borderBottomWidth: StyleSheet.hairlineWidth,
    },
    row: {
        flexDirection: 'row',
        alignItems: 'baseline',
        gap: spacing.sm,
    },
});

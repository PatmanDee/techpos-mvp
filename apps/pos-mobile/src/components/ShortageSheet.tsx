import { StyleSheet, View } from 'react-native';
import { t } from '../i18n';
import { quantityText } from '../stock/levels';
import type { Shortage } from '../stock/shortages';
import { useStock } from '../stock/StockProvider';
import { spacing } from '../theme';
import { Button, Text } from '../ui';
import { Sheet } from './Sheet';

/**
 * POS-09, ADR 0027 part 8: before Charge, the items this sale would take
 * below zero, going by the stock the till last synced. In warn mode the
 * cashier may sell anyway; in block mode only go back. The server never
 * refuses the sale either way. During a blind count, the level of an
 * item being counted is left out for people who may not adjust stock
 * (CNT-04, ADR 0029 part 4b).
 */
export function ShortageSheet({
    short,
    blocked,
    onSellAnyway,
    onClose,
}: {
    short: readonly Shortage[];
    blocked: boolean;
    onSellAnyway: () => void;
    onClose: () => void;
}) {
    const { hidden } = useStock();

    return (
        <Sheet
            visible
            title={t('charge.short.title')}
            onClose={onClose}
            footer={
                <View style={styles.footer}>
                    <Button
                        kind={blocked ? 'primary' : 'outline'}
                        label={t('charge.short.goBack')}
                        onPress={onClose}
                        style={styles.flex}
                    />
                    {!blocked && (
                        <Button
                            label={t('charge.short.sellAnyway')}
                            onPress={onSellAnyway}
                            style={styles.flex}
                        />
                    )}
                </View>
            }
        >
            <View style={styles.list}>
                {short.map((item) => (
                    <Text key={item.variantId} variant="label">
                        {hidden.has(item.variantId)
                            ? t('charge.short.lineHidden', {
                                  name: item.name,
                                  needed: quantityText(item.needed),
                              })
                            : t('charge.short.line', {
                                  name: item.name,
                                  needed: quantityText(item.needed),
                                  inStock: quantityText(item.inStock),
                              })}
                    </Text>
                ))}
            </View>
            <Text variant="muted">{t('charge.short.asOf')}</Text>
            {blocked && <Text>{t('charge.short.blocked')}</Text>}
        </Sheet>
    );
}

const styles = StyleSheet.create({
    flex: { flex: 1 },
    footer: { flexDirection: 'row', gap: spacing.sm, flex: 1 },
    list: { gap: spacing.xs, paddingVertical: spacing.sm },
});

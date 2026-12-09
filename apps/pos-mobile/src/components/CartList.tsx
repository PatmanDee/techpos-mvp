import { format } from '@pos/core';
import { Minus, Plus, X } from 'lucide-react-native';
import { FlatList, StyleSheet, View } from 'react-native';
import { useCart } from '../cart/CartProvider';
import { plural, t } from '../i18n';
import { spacing, useTheme } from '../theme';
import { useTill } from '../till/TillProvider';
import { Button, IconButton, Text } from '../ui';

/**
 * POS-04: the cart lines with − / + steppers, the total in the sale
 * currency and in the other accepted currencies underneath (CUR-06), and
 * the one filled button, Charge.
 */
export function CartList({ onCharge }: { onCharge: () => void }) {
    const { c } = useTheme();
    const cart = useCart();
    const { terms, currencies } = useTill();
    const total = cart.totals?.total ?? null;

    return (
        <View style={styles.cart}>
            <View style={styles.heading}>
                <Text variant="heading">
                    {cart.lines.length === 0
                        ? t('cart.title')
                        : t('cart.titleCount', { count: cart.count })}
                </Text>
                {cart.lines.length > 0 && (
                    <Button
                        kind="text"
                        label={t('cart.clear')}
                        onPress={cart.clear}
                    />
                )}
            </View>
            <FlatList
                data={cart.lines}
                keyExtractor={(line, i) => `${line.key}:${i}`}
                style={styles.list}
                ListEmptyComponent={
                    <Text variant="muted">{t('cart.empty')}</Text>
                }
                ItemSeparatorComponent={() => (
                    <View
                        style={[
                            styles.separator,
                            { backgroundColor: c.border },
                        ]}
                    />
                )}
                renderItem={({ item: line, index }) => {
                    const lineTotal = cart.totals?.lines[index]?.total;

                    return (
                        <View style={styles.line}>
                            <View style={styles.lineTop}>
                                <Text
                                    variant="label"
                                    style={styles.lineName}
                                    numberOfLines={2}
                                >
                                    {line.name}
                                </Text>
                                <Text variant="label">
                                    {lineTotal === undefined
                                        ? ''
                                        : format(lineTotal)}
                                </Text>
                            </View>
                            <View style={styles.lineBottom}>
                                <Text variant="muted" style={styles.lineName}>
                                    {t('cart.perUnit', {
                                        price: format(line.unitPrice),
                                    })}
                                </Text>
                                <IconButton
                                    label={t('cart.decrease', {
                                        name: line.name,
                                    })}
                                    onPress={() => cart.change(index, -1)}
                                >
                                    <Minus color={c.primary} size={20} />
                                </IconButton>
                                <Text variant="heading" style={styles.quantity}>
                                    {line.quantity}
                                </Text>
                                <IconButton
                                    label={t('cart.increase', {
                                        name: line.name,
                                    })}
                                    onPress={() => cart.change(index, 1)}
                                >
                                    <Plus color={c.primary} size={20} />
                                </IconButton>
                                <IconButton
                                    label={t('cart.remove', {
                                        name: line.name,
                                    })}
                                    onPress={() => cart.remove(index)}
                                >
                                    <X color={c.mutedForeground} size={18} />
                                </IconButton>
                            </View>
                        </View>
                    );
                }}
            />
            <View style={[styles.footer, { borderColor: c.border }]}>
                <View style={styles.lineTop}>
                    <Text variant="heading">{t('cart.total')}</Text>
                    <Text variant="title">
                        {total === null ? '' : format(total)}
                    </Text>
                </View>
                {total !== null &&
                    currencies
                        .filter((code) => code !== terms.currency)
                        .map((code) => (
                            <Text
                                key={code}
                                variant="muted"
                                style={styles.other}
                            >
                                {format(terms.rates.convert(total, code))}
                            </Text>
                        ))}
                <Button
                    label={t('cart.charge')}
                    onPress={onCharge}
                    disabled={total === null}
                />
            </View>
        </View>
    );
}

/** On phones: "3 items · USD 7.30 [Charge]" above the tab bar. */
export function CartBar({
    onOpen,
    onCharge,
}: {
    onOpen: () => void;
    onCharge: () => void;
}) {
    const { c, shadow } = useTheme();
    const cart = useCart();

    if (cart.lines.length === 0 || cart.totals === null) {
        return null;
    }

    const count = Number.isInteger(Number(cart.count))
        ? Number(cart.count)
        : cart.lines.length;

    return (
        <View
            style={[
                styles.bar,
                {
                    backgroundColor: c.card,
                    borderColor: c.border,
                    boxShadow: shadow.popover,
                },
            ]}
        >
            <Button
                kind="text"
                style={styles.barSummary}
                onPress={onOpen}
                label={`${plural('cart.itemsOne', 'cart.items', count)} · ${format(cart.totals.total)}`}
            />
            <Button
                label={t('cart.charge')}
                onPress={onCharge}
                style={styles.barCharge}
            />
        </View>
    );
}

const styles = StyleSheet.create({
    cart: { flex: 1, padding: spacing.lg, gap: spacing.sm },
    heading: {
        flexDirection: 'row',
        alignItems: 'center',
        justifyContent: 'space-between',
        minHeight: 48,
    },
    list: { flex: 1 },
    separator: { height: StyleSheet.hairlineWidth },
    line: { paddingVertical: spacing.sm },
    lineTop: { flexDirection: 'row', alignItems: 'center', gap: spacing.sm },
    lineBottom: { flexDirection: 'row', alignItems: 'center' },
    lineName: { flex: 1 },
    quantity: { minWidth: 36, textAlign: 'center' },
    footer: {
        borderTopWidth: StyleSheet.hairlineWidth,
        paddingTop: spacing.md,
        gap: spacing.sm,
    },
    other: { textAlign: 'right' },
    bar: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: spacing.sm,
        padding: spacing.sm,
        borderTopWidth: StyleSheet.hairlineWidth,
    },
    barSummary: { flex: 1, justifyContent: 'flex-start' },
    barCharge: { minWidth: 120 },
});

import { format, sum, type Discount } from '@pos/core';
import { Minus, Plus, UserRound, X } from 'lucide-react-native';
import {
    FlatList,
    Pressable,
    ScrollView,
    StyleSheet,
    View,
} from 'react-native';
import { useCart } from '../cart/CartProvider';
import { useCustomers } from '../customers/useCustomers';
import { plural, t } from '../i18n';
import { spacing, useTheme } from '../theme';
import { quantityText } from '../stock/levels';
import { useStock } from '../stock/StockProvider';
import { ticketTitle } from '../tickets/tickets';
import { useShortages } from '../stock/useShortages';
import { useTill } from '../till/TillProvider';
import { Button, Chip, IconButton, Text } from '../ui';

/**
 * POS-04, POS-05, POS-12 (ADR 0025 section 6): the cart lines with − / +
 * steppers (tap a line for the line sheet), the price level chips, the
 * cart discount, the total in the sale currency and in the other accepted
 * currencies underneath (CUR-06), and the one filled button, Charge. With
 * open tickets on (ADR 0030), Save ticket sits above it and the heading names
 * the ticket the cart came from, and any tickets added to it. With merging
 * on (TKT-02, ADR 0030 part 6b), Split sits beside Save ticket. With
 * customers on (ADR 0031), a chip names the customer and their level.
 */
export function CartList({
    onCharge,
    onOpenLine,
    onCartDiscount,
    onLevel,
    onSaveTicket,
    onSplit,
    onCustomer,
}: {
    onCharge: () => void;
    onOpenLine: (index: number) => void;
    onCartDiscount: () => void;
    onLevel: (level: string) => void;
    /** TKT-01: absent while tickets are off or an exchange is open. */
    onSaveTicket?: () => void;
    /** TKT-02: absent while merging is off or an exchange is open. */
    onSplit?: () => void;
    /** ADR 0031: absent while customers are off. */
    onCustomer?: () => void;
}) {
    const { c } = useTheme();
    const cart = useCart();
    const { terms, currencies, levels } = useTill();
    const { byId } = useCustomers();
    const customer =
        cart.customerId === null ? undefined : byId.get(cart.customerId);
    // POS-09: what the till holds of items the cart would take below zero.
    const shortages = useShortages();
    const { hidden } = useStock();
    // CNT-04: no level for an item in a blind count (ADR 0029 part 4b).
    const short = new Map(
        shortages
            .filter((s) => !hidden.has(s.variantId))
            .map((s) => [s.variantId, s.inStock]),
    );
    const total = cart.totals?.total ?? null;
    const cartDiscount =
        cart.totals === null
            ? null
            : sum(
                  terms.currency,
                  cart.totals.lines.map((l) => l.cartDiscount),
              );

    return (
        <View style={styles.cart}>
            <View style={styles.heading}>
                <View style={styles.lineName}>
                    <Text variant="heading">
                        {cart.lines.length === 0
                            ? t('cart.title')
                            : t('cart.titleCount', { count: cart.count })}
                    </Text>
                    {cart.ticket !== null && (
                        <Text variant="muted" numberOfLines={1}>
                            {cart.merged.length === 0
                                ? t('tickets.inCart', {
                                      ticket: ticketTitle(cart.ticket),
                                  })
                                : t('tickets.inCartWith', {
                                      ticket: ticketTitle(cart.ticket),
                                      others: cart.merged
                                          .map((m) => ticketTitle(m))
                                          .join(', '),
                                  })}
                        </Text>
                    )}
                </View>
                {cart.lines.length > 0 && (
                    <Button
                        kind="text"
                        label={t('cart.clear')}
                        onPress={cart.clear}
                    />
                )}
            </View>
            {onCustomer !== undefined && (
                <View style={styles.customerRow}>
                    <Chip
                        label={
                            cart.customerId === null
                                ? t('customers.add')
                                : t('customers.chip', {
                                      name: customer?.name ?? '…',
                                      level:
                                          levels.find(
                                              (l) => l.key === cart.level,
                                          )?.name ?? cart.level,
                                  })
                        }
                        selected={cart.customerId !== null}
                        onPress={onCustomer}
                        icon={(color) => <UserRound color={color} size={18} />}
                    />
                </View>
            )}
            {levels.length > 1 && (
                <ScrollView
                    horizontal
                    showsHorizontalScrollIndicator={false}
                    style={styles.levelRow}
                    contentContainerStyle={styles.levels}
                >
                    <Text variant="muted">{t('cart.prices')}</Text>
                    {levels.map((level) => (
                        <Chip
                            key={level.id}
                            label={level.name}
                            selected={cart.level === level.key}
                            onPress={() => {
                                if (cart.level !== level.key) {
                                    onLevel(level.key);
                                }
                            }}
                        />
                    ))}
                </ScrollView>
            )}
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

                    const details = [
                        line.discount === undefined
                            ? null
                            : t('cart.lineDiscount', {
                                  what: discountText(line.discount),
                              }),
                        line.listPrice === undefined
                            ? null
                            : t('cart.wasPrice', {
                                  amount: format(line.listPrice),
                              }),
                        line.note ?? null,
                    ].filter((d): d is string => d !== null && d !== '');

                    return (
                        <View style={styles.line}>
                            <Pressable
                                accessibilityRole="button"
                                accessibilityLabel={t('cart.edit', {
                                    name: line.name,
                                })}
                                onPress={() => onOpenLine(index)}
                                style={styles.lineTop}
                            >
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
                            </Pressable>
                            {details.length > 0 && (
                                <Text
                                    variant="muted"
                                    numberOfLines={2}
                                    color={c.primary}
                                >
                                    {details.join(' · ')}
                                </Text>
                            )}
                            {line.variantId !== null &&
                                short.has(line.variantId) && (
                                    <Text variant="muted" color={c.warning}>
                                        {t('cart.inStock', {
                                            quantity: quantityText(
                                                short.get(line.variantId) ?? 0n,
                                            ),
                                        })}
                                    </Text>
                                )}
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
                {cart.lines.length > 0 && (
                    <View style={styles.lineTop}>
                        <Button
                            kind="text"
                            style={styles.discountButton}
                            label={
                                cart.cartDiscount === null
                                    ? t('cart.addDiscount')
                                    : t('cart.cartDiscount', {
                                          what: discountText(
                                              cart.cartDiscount.discount,
                                          ),
                                      })
                            }
                            onPress={onCartDiscount}
                        />
                        {cartDiscount !== null && cartDiscount.minor > 0 && (
                            <Text variant="label" color={c.primary}>
                                {t('line.discountOff', {
                                    amount: format(cartDiscount),
                                })}
                            </Text>
                        )}
                    </View>
                )}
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
                {onSaveTicket !== undefined && (
                    <View style={styles.ticketButtons}>
                        {onSplit !== undefined && (
                            <Button
                                kind="outline"
                                label={t('tickets.split')}
                                onPress={onSplit}
                                disabled={total === null}
                            />
                        )}
                        <Button
                            kind="outline"
                            label={t('tickets.save')}
                            onPress={onSaveTicket}
                            disabled={total === null}
                            style={styles.flex}
                        />
                    </View>
                )}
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

/** "10%" or "USD 1.00". */
function discountText(discount: Discount): string {
    return 'percent' in discount
        ? `${discount.percent}%`
        : format(discount.fixed);
}

const styles = StyleSheet.create({
    flex: { flex: 1 },
    ticketButtons: { flexDirection: 'row', gap: spacing.sm },
    levelRow: { flexGrow: 0 },
    customerRow: { flexDirection: 'row' },
    levels: { gap: spacing.sm, alignItems: 'center' },
    discountButton: { flex: 1, justifyContent: 'flex-start' },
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

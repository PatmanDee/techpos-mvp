import { discountOf, format, type Discount } from '@pos/core';
import { useMemo, useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { keypadText, parseAmount, typeKey } from '../amount';
import type { CartDiscount } from '../cart/CartProvider';
import { useCart } from '../cart/CartProvider';
import { cartDiscountBase } from '../cart/totals';
import { t } from '../i18n';
import { typePercent } from '../quantity';
import { fonts, radius, sizes, spacing, useTheme } from '../theme';
import { mayApprove, needsApproval, type Change } from '../till/rights';
import { useTill } from '../till/TillProvider';
import { Button, Chip, Text } from '../ui';
import { AmountPad } from './AmountPad';
import { ApprovalStep } from './ApprovalStep';
import { Sheet } from './Sheet';

/**
 * The cart discount (POS-05, ADR 0025): a percentage or an amount off the
 * whole sale, shared across the item lines by @pos/core (method surcharge
 * and discount lines take none). The same role limit as a line discount;
 * above it, a manager approves with their PIN.
 */
export function CartDiscountSheet({ onClose }: { onClose: () => void }) {
    const { c } = useTheme();
    const cart = useCart();
    const { terms, rights, approvers } = useTill();
    const current = cart.cartDiscount?.discount;
    const [percent, setPercent] = useState(
        current === undefined || 'percent' in current,
    );
    const [text, setText] = useState(
        current === undefined
            ? ''
            : 'percent' in current
              ? current.percent
              : keypadText(current.fixed),
    );
    const [approving, setApproving] = useState<{
        discount: Discount;
        change: Change;
    } | null>(null);

    const base = useMemo(
        () => cartDiscountBase(cart.lines, terms),
        [cart.lines, terms],
    );
    const discount: Discount | null = useMemo(() => {
        if (percent) {
            const value = text.replace(/\.$/, '');

            return value === '' || /^0*(\.0*)?$/.test(value)
                ? null
                : { percent: value };
        }

        const fixed = parseAmount(text, terms.currency);

        return fixed === null || fixed.minor === 0 ? null : { fixed };
    }, [percent, text, terms.currency]);
    const amount = discount === null ? null : discountOf(discount, base);

    const apply = (): void => {
        if (discount === null || amount === null) {
            return;
        }

        const change: Change = { discount: { amount, base } };

        if (needsApproval(rights, change)) {
            setApproving({ discount, change });
        } else {
            done({ discount, approvedBy: null });
        }
    };

    const done = (next: CartDiscount | null): void => {
        cart.setCartDiscount(next);
        onClose();
    };

    if (approving !== null) {
        return (
            <Sheet visible title={t('approve.title')} onClose={onClose}>
                <ApprovalStep
                    reason={t('approve.discount', {
                        percent: rights.maxDiscountPercent,
                    })}
                    approvers={approvers.filter((a) =>
                        mayApprove(a.rights, approving.change),
                    )}
                    onApproved={(id) =>
                        done({ discount: approving.discount, approvedBy: id })
                    }
                    onCancel={() => setApproving(null)}
                />
            </Sheet>
        );
    }

    return (
        <Sheet
            visible
            title={t('cart.discountTitle')}
            onClose={onClose}
            footer={
                <>
                    <Button
                        label={
                            amount === null
                                ? t('cart.apply')
                                : `${t('cart.apply')} · ${t('line.discountOff', { amount: format(amount) })}`
                        }
                        disabled={discount === null}
                        onPress={apply}
                    />
                    {cart.cartDiscount !== null && (
                        <Button
                            kind="text"
                            label={t('cart.removeDiscount')}
                            onPress={() => done(null)}
                        />
                    )}
                </>
            }
        >
            <View style={styles.chips}>
                <Chip
                    label={t('line.percent')}
                    selected={percent}
                    onPress={() => {
                        setPercent(true);
                        setText('');
                    }}
                />
                <Chip
                    label={terms.currency}
                    selected={!percent}
                    onPress={() => {
                        setPercent(false);
                        setText('');
                    }}
                />
            </View>
            <View
                style={[
                    styles.display,
                    { borderColor: c.primary, backgroundColor: c.card },
                ]}
            >
                <Text variant="muted">
                    {percent ? t('line.percent') : terms.currency}
                </Text>
                <Text style={styles.amount}>{text === '' ? '0' : text}</Text>
            </View>
            <AmountPad
                onKey={(key) =>
                    setText((x) =>
                        percent
                            ? typePercent(x, key)
                            : typeKey(x, key, terms.currency),
                    )
                }
            />
        </Sheet>
    );
}

const styles = StyleSheet.create({
    chips: { flexDirection: 'row', gap: spacing.sm },
    display: {
        flexDirection: 'row',
        alignItems: 'center',
        justifyContent: 'space-between',
        borderWidth: 1,
        borderRadius: radius.md,
        minHeight: sizes.button,
        paddingHorizontal: spacing.md,
    },
    amount: { fontFamily: fonts.semibold, fontSize: 28 },
});

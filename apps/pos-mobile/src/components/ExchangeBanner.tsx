import { format } from '@pos/core';
import { ArrowLeftRight } from 'lucide-react-native';
import { StyleSheet, View } from 'react-native';
import { useExchange } from '../exchange/ExchangeProvider';
import { t } from '../i18n';
import { radius, spacing, useTheme } from '../theme';
import { Button, Text } from '../ui';

/**
 * RET-04 (ADR 0025 slice 11): while an exchange is open, Sell says how much
 * credit the returned goods bring and from which receipt. Cancel drops the
 * exchange and keeps the cart as an ordinary sale.
 */
export function ExchangeBanner() {
    const { exchange, clear } = useExchange();
    const { tint } = useTheme();

    if (exchange === null) {
        return null;
    }

    return (
        <View
            style={[styles.banner, { backgroundColor: tint.info.background }]}
            accessibilityRole="summary"
        >
            <ArrowLeftRight color={tint.info.foreground} size={20} />
            <Text
                variant="label"
                color={tint.info.foreground}
                style={styles.flex}
            >
                {t('exchange.banner', {
                    amount: format(exchange.plan.total),
                    receipt: exchange.sale.receipt_number,
                })}
            </Text>
            <Button kind="text" label={t('exchange.cancel')} onPress={clear} />
        </View>
    );
}

const styles = StyleSheet.create({
    banner: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: spacing.sm,
        marginHorizontal: spacing.md,
        marginTop: spacing.sm,
        paddingHorizontal: spacing.md,
        paddingVertical: spacing.xs,
        borderRadius: radius.md,
    },
    flex: { flex: 1 },
});

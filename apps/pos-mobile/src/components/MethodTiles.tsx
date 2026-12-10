import { useState } from 'react';
import { Pressable, StyleSheet, View } from 'react-native';
import { t } from '../i18n';
import { methodColumns } from '../layout';
import { radius, spacing, useTheme } from '../theme';
import { methodName, type TillMethod } from '../till/payments';
import { Text } from '../ui';
import { MethodIcon } from './MethodIcon';

/**
 * Payment method tiles on Pay (ADR 0025 slice 4, PAY-01, PAY-05 to PAY-08):
 * a grid that wraps, 2 columns on a phone and 4 where there is room, never
 * scrolling sideways. Each tile shows the method's logo or icon above its
 * name and its price change (CUR-09) small underneath. A method that does
 * not take the chosen currency is disabled.
 */
export function MethodTiles({
    methods,
    currency,
    selectedId,
    onSelect,
    priceText,
}: {
    methods: readonly TillMethod[];
    currency: string;
    selectedId: string | null;
    onSelect: (id: string) => void;
    priceText: (method: TillMethod) => string | null;
}) {
    const { c, tint } = useTheme();
    // Phones until measured: the first frame never needs four columns.
    const [width, setWidth] = useState(0);
    const columns = methodColumns(width);
    const gaps = spacing.sm * (columns - 1);
    const tileWidth =
        width === 0 ? undefined : Math.floor((width - gaps) / columns);

    return (
        <View
            style={styles.grid}
            onLayout={(e) => setWidth(e.nativeEvent.layout.width)}
        >
            {methods.map((m) => {
                const name = methodName(m.key, m.name);
                const takes = m.currencies.includes(currency);
                const selected = takes && m.id === selectedId;
                const price = priceText(m);

                return (
                    <Pressable
                        key={m.id}
                        accessibilityRole="button"
                        accessibilityLabel={
                            takes
                                ? [name, price].filter(Boolean).join(', ')
                                : t('pay.methodTakes', {
                                      method: name,
                                      currencies: m.currencies.join(', '),
                                  })
                        }
                        accessibilityState={{ selected, disabled: !takes }}
                        disabled={!takes}
                        onPress={() => onSelect(m.id)}
                        style={[
                            styles.tile,
                            tileWidth === undefined
                                ? styles.half
                                : { width: tileWidth },
                            selected
                                ? {
                                      borderColor: c.primary,
                                      backgroundColor: tint.primary.background,
                                  }
                                : {
                                      borderColor: c.border,
                                      backgroundColor: c.card,
                                  },
                            !takes && styles.disabled,
                        ]}
                    >
                        <View style={styles.logo}>
                            <MethodIcon
                                methodKey={m.key}
                                color={selected ? c.primary : c.foreground}
                                size={22}
                            />
                        </View>
                        <Text
                            variant="label"
                            numberOfLines={2}
                            style={styles.center}
                            color={selected ? c.primary : c.foreground}
                        >
                            {name}
                        </Text>
                        {price !== null && (
                            <Text
                                variant="small"
                                numberOfLines={1}
                                style={styles.center}
                            >
                                {price}
                            </Text>
                        )}
                    </Pressable>
                );
            })}
        </View>
    );
}

const styles = StyleSheet.create({
    grid: { flexDirection: 'row', flexWrap: 'wrap', gap: spacing.sm },
    tile: {
        minHeight: 72,
        borderWidth: 1,
        borderRadius: radius.md,
        paddingHorizontal: spacing.xs,
        paddingVertical: spacing.sm,
        alignItems: 'center',
        justifyContent: 'center',
        gap: spacing.xxs,
    },
    // Before the grid is measured: two columns, as on a phone.
    half: { flexBasis: '47%', flexGrow: 1 },
    logo: { height: 30, justifyContent: 'center', alignItems: 'center' },
    center: { textAlign: 'center' },
    disabled: { opacity: 0.45 },
});

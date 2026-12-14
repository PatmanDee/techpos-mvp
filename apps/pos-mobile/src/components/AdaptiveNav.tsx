import type { BottomTabBarProps } from 'expo-router/tabs';
import {
    Boxes,
    ClipboardList,
    Ellipsis,
    Receipt,
    ShoppingCart,
} from 'lucide-react-native';
import { Pressable, StyleSheet, View, useWindowDimensions } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { t, type MessageKey } from '../i18n';
import { widthClass } from '../layout';
import { useStock } from '../stock/StockProvider';
import { radius, sizes, spacing, useTheme } from '../theme';
import { Text } from '../ui';

/**
 * ADR 0025 section 4: Sell · Sales · (Stock) · (Count) · More as bottom tabs
 * on phones and small tablets, and as a navigation rail on the left from
 * 840 dp. Count shows only while the shop has a count open (ADR 0029 part 4b).
 */
const ITEMS: Record<string, { label: MessageKey; Icon: typeof ShoppingCart }> =
    {
        sell: { label: 'tabs.sell', Icon: ShoppingCart },
        sales: { label: 'tabs.sales', Icon: Receipt },
        stock: { label: 'tabs.stock', Icon: Boxes },
        count: { label: 'tabs.count', Icon: ClipboardList },
        more: { label: 'tabs.more', Icon: Ellipsis },
    };

export function AdaptiveNav({ state, navigateToTab }: BottomTabBarProps) {
    const { c, tint } = useTheme();
    const { width } = useWindowDimensions();
    const insets = useSafeAreaInsets();
    const rail = widthClass(width) === 'expanded';
    // ADR 0027 part 8: the Stock tab only while its flag is on.
    const { tabOn, countOn } = useStock();

    return (
        <View
            style={[
                rail ? styles.rail : styles.bar,
                {
                    backgroundColor: c.card,
                    borderColor: c.border,
                    paddingBottom: rail ? 0 : insets.bottom,
                    paddingTop: rail ? spacing.lg : 0,
                },
            ]}
        >
            {state.routes.map((route, index) => {
                const item = ITEMS[route.name];

                if (
                    item === undefined ||
                    (route.name === 'stock' && !tabOn) ||
                    (route.name === 'count' && !countOn)
                ) {
                    return null;
                }

                const focused = state.index === index;
                const colour = focused ? c.primary : c.mutedForeground;

                return (
                    <Pressable
                        key={route.key}
                        accessibilityRole="tab"
                        accessibilityState={{ selected: focused }}
                        onPress={() => {
                            if (!focused) {
                                navigateToTab(route.key);
                            }
                        }}
                        style={rail ? styles.railItem : styles.barItem}
                    >
                        <View
                            style={[
                                styles.indicator,
                                focused && {
                                    backgroundColor: tint.primary.background,
                                },
                            ]}
                        >
                            <item.Icon color={colour} size={22} />
                        </View>
                        <Text variant="small" color={colour}>
                            {t(item.label)}
                        </Text>
                    </Pressable>
                );
            })}
        </View>
    );
}

const styles = StyleSheet.create({
    bar: {
        flexDirection: 'row',
        borderTopWidth: StyleSheet.hairlineWidth,
        minHeight: sizes.tabBar,
    },
    barItem: {
        flex: 1,
        alignItems: 'center',
        justifyContent: 'center',
        paddingVertical: spacing.xs,
        gap: 2,
        minHeight: sizes.tabBar,
    },
    rail: {
        width: sizes.rail,
        borderRightWidth: StyleSheet.hairlineWidth,
        alignItems: 'center',
        gap: spacing.md,
    },
    railItem: {
        alignItems: 'center',
        gap: 4,
        minHeight: 56,
        width: sizes.rail,
    },
    indicator: {
        width: 56,
        height: 32,
        borderRadius: radius.pill,
        alignItems: 'center',
        justifyContent: 'center',
    },
});

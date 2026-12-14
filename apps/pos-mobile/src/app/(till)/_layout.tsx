import { Redirect, Tabs } from 'expo-router';
import { StyleSheet, View, useWindowDimensions } from 'react-native';
import { useApp } from '../../app-state';
import { AdaptiveNav } from '../../components/AdaptiveNav';
import { TillHeader } from '../../components/TillHeader';
import { widthClass } from '../../layout';
import { useTheme } from '../../theme';

/**
 * ADR 0025 section 4: Sell · Sales · More, and Stock behind the Pennant
 * flag TillStock (ADR 0027 part 8), and Count while a count is open in the
 * shop, behind TillStockCount (ADR 0029 part 4b). Bottom tabs under 840 dp, a rail
 * on the left from 840 dp. Locked tills go back to the PIN screen.
 */
export default function TillLayout() {
    const { session, cashier } = useApp();
    const { c } = useTheme();
    const { width } = useWindowDimensions();

    if (session === null) {
        return <Redirect href="/register" />;
    }

    if (cashier === null) {
        return <Redirect href="/unlock" />;
    }

    return (
        <View style={styles.till}>
            <TillHeader />
            <Tabs
                tabBar={(props) => <AdaptiveNav {...props} />}
                screenOptions={{
                    headerShown: false,
                    tabBarPosition:
                        widthClass(width) === 'expanded' ? 'left' : 'bottom',
                    sceneStyle: { backgroundColor: c.background },
                }}
            >
                <Tabs.Screen name="sell" />
                <Tabs.Screen name="sales" />
                <Tabs.Screen name="stock" />
                <Tabs.Screen name="count" />
                <Tabs.Screen name="more" />
            </Tabs>
        </View>
    );
}

const styles = StyleSheet.create({ till: { flex: 1 } });

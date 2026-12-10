import { Redirect, router, useLocalSearchParams } from 'expo-router';
import { ArrowLeft } from 'lucide-react-native';
import { StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useApp } from '../../app-state';
import { ReceiptView } from '../../components/ReceiptView';
import { t } from '../../i18n';
import { spacing, useTheme } from '../../theme';
import { IconButton, Text } from '../../ui';

/**
 * RCP-05 on phones and small tablets: the receipt of a sale from Sales,
 * full screen with a way back. From 840 dp it shows beside the list
 * instead (ADR 0025 slice 7).
 */
export default function ReceiptScreen() {
    const { session, cashier } = useApp();
    const { c } = useTheme();
    const params = useLocalSearchParams<{ id?: string }>();

    if (session === null || cashier === null) {
        return <Redirect href="/unlock" />;
    }

    const back = (): void => {
        if (router.canGoBack()) {
            router.back();
        } else {
            router.replace('/sales');
        }
    };

    return (
        <SafeAreaView style={styles.safe}>
            <View
                style={[
                    styles.header,
                    { backgroundColor: c.card, borderColor: c.border },
                ]}
            >
                <IconButton label={t('receipt.back')} onPress={back}>
                    <ArrowLeft color={c.foreground} size={22} />
                </IconButton>
                <Text variant="heading" style={styles.flex}>
                    {t('sales.title')}
                </Text>
            </View>
            <ReceiptView saleId={params.id ?? ''} />
        </SafeAreaView>
    );
}

const styles = StyleSheet.create({
    safe: { flex: 1 },
    header: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: spacing.sm,
        paddingHorizontal: spacing.sm,
        minHeight: 56,
        borderBottomWidth: StyleSheet.hairlineWidth,
    },
    flex: { flex: 1 },
});

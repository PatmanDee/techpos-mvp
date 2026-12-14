import {
    ArrowLeftRight,
    Banknote,
    BookUser,
    CircleDollarSign,
    CreditCard,
    Landmark,
    Smartphone,
    Wallet,
} from 'lucide-react-native';
import { Image, StyleSheet, View } from 'react-native';
import { useTheme } from '../theme';
import {
    METHOD_IMAGES,
    methodLogo,
    type MethodIconName,
    type MethodImage,
} from '../till/method-logos';
import { methodImageRatio, methodImages } from './method-images';

const ICONS: Readonly<Record<MethodIconName, typeof Banknote>> = {
    banknote: Banknote,
    'credit-card': CreditCard,
    landmark: Landmark,
    smartphone: Smartphone,
    'book-user': BookUser,
    wallet: Wallet,
    'arrow-left-right': ArrowLeftRight,
    'circle-dollar-sign': CircleDollarSign,
};

function isShipped(name: string): name is MethodImage {
    return (METHOD_IMAGES as readonly string[]).includes(name);
}

/**
 * A payment method's logo or icon (ADR 0025 slice 4), from the one map in
 * `till/method-logos.ts`: on Pay tiles, tender lines and Sales rows. A logo
 * is `size` tall, never stretched (resizeMode "contain"), and sits on a
 * small white plate in dark mode so its colours stay readable.
 */
export function MethodIcon({
    methodKey,
    color,
    size = 18,
}: {
    methodKey: string | null;
    color: string;
    size?: number;
}) {
    const { scheme } = useTheme();
    const logo = methodLogo(methodKey);

    if ('image' in logo && isShipped(logo.image)) {
        const width = Math.round(size * methodImageRatio[logo.image]);

        return (
            <View style={[styles.plate, scheme === 'dark' && styles.darkPlate]}>
                <Image
                    source={methodImages[logo.image]}
                    resizeMode="contain"
                    style={{ width, height: size }}
                    accessibilityIgnoresInvertColors
                />
            </View>
        );
    }

    const Icon = ICONS['icon' in logo ? logo.icon : 'circle-dollar-sign'];

    return <Icon color={color} size={size} />;
}

const styles = StyleSheet.create({
    plate: { borderRadius: 4 },
    darkPlate: {
        backgroundColor: '#ffffff',
        paddingHorizontal: 4,
        paddingVertical: 2,
    },
});

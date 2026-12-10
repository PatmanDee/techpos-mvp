import {
    Banknote,
    CreditCard,
    Landmark,
    Smartphone,
} from 'lucide-react-native';
import { methodIcon } from '../till/payments';

/** A payment method's icon on chips, tender lines and sale rows. */
export function MethodIcon({
    methodKey,
    color,
    size = 18,
}: {
    methodKey: string | null;
    color: string;
    size?: number;
}) {
    switch (methodIcon(methodKey)) {
        case 'cash':
            return <Banknote color={color} size={size} />;
        case 'phone':
            return <Smartphone color={color} size={size} />;
        case 'bank':
            return <Landmark color={color} size={size} />;
        default:
            return <CreditCard color={color} size={size} />;
    }
}

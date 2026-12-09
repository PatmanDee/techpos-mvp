import { Redirect } from 'expo-router';
import { useApp } from '../app-state';

/** Register once, then unlock with a PIN, then sell. */
export default function Index() {
    const { session, cashier } = useApp();

    if (session === null) {
        return <Redirect href="/register" />;
    }

    return <Redirect href={cashier === null ? '/unlock' : '/sell'} />;
}

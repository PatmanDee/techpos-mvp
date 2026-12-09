import { Redirect, router } from 'expo-router';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useApp } from '../app-state';
import { RegisterScreen } from '../screens/RegisterScreen';

/** DEV-01: an owner or manager registers the till once (ADR 0013). */
export default function Register() {
    const { session, setSession } = useApp();

    if (session !== null) {
        return <Redirect href="/unlock" />;
    }

    return (
        <SafeAreaView style={{ flex: 1 }}>
            <RegisterScreen
                onRegistered={(next) => {
                    setSession(next);
                    router.replace('/unlock');
                }}
            />
        </SafeAreaView>
    );
}

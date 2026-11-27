import { useEffect, useState } from 'react';
import { ScrollView } from 'react-native';
import { api } from '../api';
import { APP_PLATFORM, APP_VERSION } from '../config';
import { t } from '../i18n';
import { lastApiUrl, saveSession, type Session } from '../session';
import {
    Body,
    Button,
    Choice,
    ErrorText,
    Field,
    Row,
    styles,
    Title,
} from '../ui';

/**
 * DEV-01, ADR 0005: the one time this phone sees an account password.
 * Phone and password list the businesses and shops; then a second factor
 * registers the phone and returns its own token.
 */
type Options = {
    second_factor: 'authenticator' | 'phone_code';
    businesses: {
        id: string;
        name: string;
        stores: {
            id: string;
            name: string;
            code: string;
            counters: { id: string; name: string }[];
        }[];
    }[];
};

type Registered = {
    token: string;
    business: { id: string; name: string };
    device: {
        id: string;
        code: string;
        name: string;
        receipt_prefix: string;
        store_id: string;
    };
};

export function RegisterScreen({
    onRegistered,
}: {
    onRegistered: (session: Session) => void;
}) {
    const [apiUrl, setApiUrl] = useState('');
    const [phone, setPhone] = useState('');
    const [password, setPassword] = useState('');
    const [options, setOptions] = useState<Options | null>(null);
    const [businessId, setBusinessId] = useState<string | null>(null);
    const [storeId, setStoreId] = useState<string | null>(null);
    const [deviceName, setDeviceName] = useState('Till phone');
    const [code, setCode] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        void lastApiUrl().then((saved) =>
            setApiUrl(saved ?? 'http://192.168.1.10:8000'),
        );
    }, []);

    const run = async (work: () => Promise<void>): Promise<void> => {
        setBusy(true);
        setError(null);

        try {
            await work();
        } catch (e) {
            setError(
                t('common.error', {
                    message: e instanceof Error ? e.message : String(e),
                }),
            );
        } finally {
            setBusy(false);
        }
    };

    const loadOptions = () =>
        run(async () => {
            const found = await api<Options>(
                apiUrl,
                '/api/v1/devices/register/options',
                {
                    method: 'POST',
                    body: { phone, password },
                },
            );
            setOptions(found);

            const only =
                found.businesses.length === 1 ? found.businesses[0] : undefined;
            setBusinessId(only?.id ?? null);
            setStoreId(
                only?.stores.length === 1 ? (only.stores[0]?.id ?? null) : null,
            );
        });

    const sendCode = () =>
        run(async () => {
            await api(apiUrl, '/api/v1/devices/register/code', {
                method: 'POST',
                body: { phone },
            });
        });

    const register = () =>
        run(async () => {
            const registered = await api<Registered>(
                apiUrl,
                '/api/v1/devices/register',
                {
                    method: 'POST',
                    body: {
                        phone,
                        password,
                        code,
                        business_id: businessId,
                        store_id: storeId,
                        name: deviceName,
                        platform: APP_PLATFORM,
                        app_version: APP_VERSION,
                    },
                },
            );

            const session: Session = {
                apiUrl,
                token: registered.token,
                device: {
                    id: registered.device.id,
                    code: registered.device.code,
                    name: registered.device.name,
                    receipt_prefix: registered.device.receipt_prefix,
                    store_id: registered.device.store_id,
                    business_id: registered.business.id,
                    business_name: registered.business.name,
                },
            };

            await saveSession(session);
            setPassword('');
            onRegistered(session);
        });

    const business = options?.businesses.find((b) => b.id === businessId);

    return (
        <ScrollView
            contentContainerStyle={styles.screen}
            keyboardShouldPersistTaps="handled"
        >
            <Title>{t('register.title')}</Title>
            <Body>{t('register.intro')}</Body>

            <Field
                label={t('register.server')}
                value={apiUrl}
                onChangeText={setApiUrl}
                autoCapitalize="none"
                keyboardType="url"
            />
            <Field
                label={t('register.phone')}
                value={phone}
                onChangeText={setPhone}
                keyboardType="phone-pad"
                autoComplete="tel"
            />
            <Field
                label={t('register.password')}
                value={password}
                onChangeText={setPassword}
                secureTextEntry
                autoComplete="current-password"
            />

            {options === null && (
                <Button
                    label={t('register.continue')}
                    onPress={() => void loadOptions()}
                    disabled={busy || phone === '' || password === ''}
                />
            )}

            {options !== null && options.businesses.length === 0 && (
                <Body>{t('register.noBusiness')}</Body>
            )}

            {options !== null && options.businesses.length > 1 && (
                <>
                    <Body>{t('register.business')}</Body>
                    <Row>
                        {options.businesses.map((b) => (
                            <Choice
                                key={b.id}
                                label={b.name}
                                selected={b.id === businessId}
                                onPress={() => {
                                    setBusinessId(b.id);
                                    setStoreId(null);
                                }}
                            />
                        ))}
                    </Row>
                </>
            )}

            {business !== undefined && (
                <>
                    <Body>{t('register.store')}</Body>
                    <Row>
                        {business.stores.map((s) => (
                            <Choice
                                key={s.id}
                                label={`${s.name} (${s.code})`}
                                selected={s.id === storeId}
                                onPress={() => setStoreId(s.id)}
                            />
                        ))}
                    </Row>

                    <Field
                        label={t('register.deviceName')}
                        value={deviceName}
                        onChangeText={setDeviceName}
                    />
                    <Field
                        label={t(
                            options?.second_factor === 'phone_code'
                                ? 'register.code.phone'
                                : 'register.code.authenticator',
                        )}
                        value={code}
                        onChangeText={setCode}
                        keyboardType="number-pad"
                        autoComplete="one-time-code"
                    />

                    {options?.second_factor === 'phone_code' && (
                        <Button
                            label={t('register.sendCode')}
                            onPress={() => void sendCode()}
                            disabled={busy}
                            secondary
                        />
                    )}

                    <Button
                        label={t('register.submit')}
                        onPress={() => void register()}
                        disabled={
                            busy ||
                            storeId === null ||
                            code === '' ||
                            deviceName === ''
                        }
                    />
                </>
            )}

            <ErrorText message={error} />
        </ScrollView>
    );
}

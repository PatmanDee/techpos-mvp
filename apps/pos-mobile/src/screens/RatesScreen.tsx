import type { PowerSyncDatabase } from '@powersync/react-native';
import { useEffect, useState } from 'react';
import { ScrollView } from 'react-native';
import { t } from '../i18n';
import { saveShopRates, shopRates } from '../sale';
import { Button, ErrorText, Field, styles, Title } from '../ui';

/**
 * Spike only: shop rates kept on this phone until the server's dated rates
 * arrive with Stage 3 (CUR-02, ADR 0013).
 */
export function RatesScreen({ db }: { db: PowerSyncDatabase }) {
    const [zwg, setZwg] = useState('');
    const [zar, setZar] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [saved, setSaved] = useState(false);

    useEffect(() => {
        void shopRates(db).then((rates) => {
            setZwg(rates.rateText('ZWG'));
            setZar(rates.rateText('ZAR'));
        });
    }, [db]);

    const save = async (): Promise<void> => {
        try {
            await saveShopRates(db, { ZWG: zwg.trim(), ZAR: zar.trim() });
            setError(null);
            setSaved(true);
        } catch (e) {
            setSaved(false);
            setError(
                t('common.error', {
                    message: e instanceof Error ? e.message : String(e),
                }),
            );
        }
    };

    return (
        <ScrollView
            contentContainerStyle={styles.screen}
            keyboardShouldPersistTaps="handled"
        >
            <Title>{t('settings.title')}</Title>
            <Field
                label="ZWG"
                value={zwg}
                onChangeText={setZwg}
                keyboardType="decimal-pad"
            />
            <Field
                label="ZAR"
                value={zar}
                onChangeText={setZar}
                keyboardType="decimal-pad"
            />
            <Button
                label={saved ? t('settings.saved') : t('settings.save')}
                onPress={() => void save()}
            />
            <ErrorText message={error} />
        </ScrollView>
    );
}
